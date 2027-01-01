<?php

namespace App\Services;

use App\DataTransferObjects\PreviewManifest;
use App\DataTransferObjects\SandboxReference;
use App\DataTransferObjects\TemplateSnapshotRef;
use App\Enums\DeploymentStatus;
use App\Exceptions\DeploymentStartTimeoutException;
use App\Exceptions\PreviewCommandFailed;
use App\Exceptions\PreviewStartTooSlow;
use App\Exceptions\SandboxCommandFailed;
use App\Exceptions\SandboxServerUnreachable;
use App\Exceptions\TemplateUnavailable;
use App\Models\BranchDeployment;
use App\Models\DeploymentLog;
use App\Services\Datasets\DatasetClones;
use App\Services\Sandboxes\SandboxServers;
use App\Services\Threads\Repos\RepositoryTemplateDrift;
use App\Support\TerminalText;
use Closure;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use RuntimeException;

class DeploymentContainerManager
{
    /** Ceiling for `incus copy`, which clones a full repo template. */
    private const COPY_TIMEOUT = 600;

    /** How long to let a preview container shut down cleanly before killing it. */
    private const STOP_TIMEOUT = 60;

    /** Ceiling for `incus start` and for `incus delete`, which unwinds ZFS datasets. */
    private const LIFECYCLE_TIMEOUT = 300;

    /**
     * Longer than the work inside the lock: the lock wait and data step (360 s at most, one deadline), `incus start`
     * (300 s) and the settle step (60 s). A killed worker blocks starts of the preview until it expires.
     * The watchdog treats a preview that has been Starting longer than this as stuck.
     *
     * DeployBranchJob runs `createFromTemplate()` before `start()`: it takes up to 1020 s in `createFromTemplate()`
     * alone (copy 600 + quick steps 60 + data step 360), more with `start()`, and the queue allows 900 s. The watchdog
     * moves such a deployment on.
     */
    public const LOCK_SECONDS = 1500;

    /** Ceiling for cheap metadata reads and config pokes. */
    private const QUERY_TIMEOUT = 30;

    public function __construct(
        private IncusSandboxManager $sandbox,
        private PreviewManifestResolver $manifests,
        private DatasetClones $datasetClones,
        private SandboxServers $servers,
    ) {}

    /** @param  string|null  $source  a stopped sandbox that was made from the same template, in place of the template */
    public function createFromTemplate(BranchDeployment $deployment, ?string $source = null): void
    {
        $deployment->loadMissing('repository');
        $this->refuseTemplateBuiltWithPrivateAccess($deployment);
        $this->refuseMissingTemplate($deployment);
        $source ??= (new TemplateSnapshotRef($deployment->repository->slug, $deployment->template_version))->name();

        $result = Process::timeout(self::COPY_TIMEOUT)->run("incus copy {$source} {$deployment->container_name}");

        if ($result->exitCode() !== 0) {
            throw new RuntimeException("Failed to clone template snapshot: {$result->errorOutput()}");
        }

        // Defence in depth: `incus copy` carries instance-local devices and
        // config keys to the copy. IncusSandboxManager::promoteToTemplate()
        // strips both the shared claude credential mount and its raw.idmap
        // before templating, but a preview container must never carry a
        // live read/write mount of the host's ~/.claude, nor the idmap that
        // would let it, even if an earlier build of that fix poisoned a
        // template. Best-effort — never fail the deployment over this.
        Process::timeout(self::QUERY_TIMEOUT)->run("incus config device remove {$deployment->container_name} claude 2>/dev/null");
        Process::timeout(self::QUERY_TIMEOUT)->run("incus config unset {$deployment->container_name} raw.idmap 2>/dev/null");

        // The copy is new, so a failed removal destroys it; nothing that ran before is touched.
        try {
            $this->removePrivateAccessOfPublicRepo($deployment);
        } catch (\Throwable $exception) {
            try {
                $this->destroy($deployment);
            } catch (\Throwable $destroyFailure) {
                report($destroyFailure);
            }

            throw $exception;
        }

        if (! $deployment->repository->isPublicOnGitHub()) {
            $this->datasetClones->attach($deployment, $deployment->repository, $deployment->container_name);
        }
    }

    /**
     * Setup deletes the template before it builds the next one, so a preview started meanwhile has nothing to clone.
     * promoteToTemplate() rebuilds every preview that is not destroyed once the new template is ready.
     */
    private function refuseMissingTemplate(BranchDeployment $deployment): void
    {
        $repository = $deployment->repository->fresh();

        if ($repository === null || ! empty($repository->sandbox_snapshot)) {
            return;
        }

        if ($repository->setup_status === 'failed') {
            throw new TemplateUnavailable('The setup of this repo failed, so it has no sandbox to start a preview from. A person must run the setup again.');
        }

        throw new TemplateUnavailable('The sandbox of this repo is being set up again. The preview starts again when it is ready.');
    }

    /**
     * A preview of a repo that counts as public never starts from a template that was not built in a limited
     * sandbox: it holds what setup left on the disk with private access. The setup is queued once, unless the last one failed, and the preview
     * ends with a message; the person starts it again when setup is done.
     */
    private function refuseTemplateBuiltWithPrivateAccess(BranchDeployment $deployment): void
    {
        $repository = $deployment->repository->fresh();

        if ($repository === null || ! $repository->isPublicOnGitHub() || $repository->sandbox_built_limited === true) {
            return;
        }

        if ($repository->setup_status === 'failed') {
            throw new RuntimeException('The setup of this repo failed, so its sandbox cannot be used for a preview. A person must run the setup again.');
        }

        app(RepositoryTemplateDrift::class)->invalidateAndSetUp($repository, 'repo is public');

        throw new RuntimeException('The sandbox of this repo is being set up again. Start the preview again when it is ready.');
    }

    /**
     * Boot the container and wait until the preview answers its health probe.
     *
     * When a commit is given, the checkout refresh runs before the probe, so
     * the probe checks the stack for that commit and not the template's. The
     * two can serve on different ports when the branch changes its compose file.
     *
     * With a `$deadline` (a Unix time), no command and no probe runs past it. A container that `$isBuilt` holds the built
     * app of the commit already, so it needs no refresh unless it holds a dataset.
     *
     * @param  (Closure(): void)|null  $onCheckedOut  runs after the last command that uses the GitHub token in the sandbox
     */
    public function start(BranchDeployment $deployment, ?string $commitSha = null, ?int $deadline = null, ?Closure $onCheckedOut = null, bool $isBuilt = false): string
    {
        $deployment->loadMissing('repository');
        $manifest = $this->resolveManifest($deployment, $commitSha);

        $isSettled = $this->startContainer($deployment);

        if ($manifest->coldStart !== '') {
            $this->exec($deployment, 'cold_start', $manifest->coldStart, $manifest->coldStartTimeoutSeconds, deadline: $deadline);
        }

        // The data of a built container is its own and new, so the changes of the branch to the database are not in it yet.
        if ($commitSha !== null && $isBuilt && ! $this->datasetClones->hasLiveCopy($deployment)) {
            $deployment->update(['current_commit_sha' => $commitSha, 'dirty' => false]);
        } elseif ($commitSha !== null) {
            $this->applyCheckoutRefresh($deployment, $commitSha, $deadline);
        }

        if ($onCheckedOut !== null) {
            $onCheckedOut();
        }

        $ip = $this->resolveContainerIp($deployment->container_name);

        DeploymentLog::record($deployment, 'info', 'health_probe', "GET {$manifest->healthProbePath}");

        $this->waitForHealthProbe(
            $ip,
            $manifest->defaultPort(),
            $manifest->healthProbePath,
            $deadline === null ? $manifest->healthProbeTimeoutSeconds : max(0, min($manifest->healthProbeTimeoutSeconds, $deadline - now()->getTimestamp())),
        );

        if (! $isSettled) {
            $this->datasetClones->settleStarted($deployment, $deployment->container_name);
        }

        return $ip;
    }

    /**
     * Starts the container and not the app in it: without the private access and the data that it may not hold any more, and
     * with the current data. It answers whether the data is ready for use.
     */
    public function startContainer(BranchDeployment $deployment): bool
    {
        $this->removePrivateAccessOfPublicRepo($deployment);

        // The container lock covers every start of a preview, so the data swap and the start cannot interleave. A held
        // lock is a passing state: the start waits for it, status checks included, for at most the lock budget, and goes
        // on without it only when the container runs already. Then it fails with a sentence.
        $startedAt = now()->getTimestamp();
        $lock = Cache::lock($this->containerLockName($deployment), self::LOCK_SECONDS);
        $holdsLock = false;
        $result = null;
        $isRunning = false;
        $block = (int) config('yak.deployments.container_lock_wait_seconds', 15);
        $budget = (int) config('yak.deployments.container_lock_budget_seconds', 120);

        do {
            $holdsLock = $this->holds($lock);
            $isRunning = ! $holdsLock && $this->datasetClones->isRunning($deployment->container_name);
        } while (! $holdsLock && ! $isRunning && now()->getTimestamp() - $startedAt + $block + self::QUERY_TIMEOUT <= $budget);

        if (! $holdsLock && ! $isRunning) {
            throw new RuntimeException("The container {$deployment->container_name} is busy with another change; it did not become free within {$budget} seconds.");
        }

        try {
            if ($holdsLock) {
                // The lock wait and the data step share one deadline, so both stay inside the job's time.
                $this->datasetClones->refresh($deployment, $deployment->repository, $deployment->container_name, deadline: $startedAt + DatasetClones::DATA_STEP_SECONDS);
                $result = Process::timeout(self::LIFECYCLE_TIMEOUT)->run("incus start {$deployment->container_name}");
            }
        } finally {
            if ($holdsLock) {
                $lock->release();
            }
        }

        // Idempotent: DeployBranchJob and WakeHibernatedDeploymentJob can
        // race in pathological scenarios (e.g. a wake dispatched before the
        // first deploy finishes). Treat "already running" as success.
        if ($result !== null && $result->exitCode() !== 0
            && ! str_contains(strtolower($result->errorOutput()), 'already running')
        ) {
            throw new RuntimeException("Failed to start container: {$result->errorOutput()}");
        }

        // Right after the start; a container that is not ready for commands yet is tried again after the probe.
        return $this->datasetClones->settleStarted($deployment, $deployment->container_name);
    }

    private function holds(Lock $lock): bool
    {
        try {
            return (bool) $lock->block((int) config('yak.deployments.container_lock_wait_seconds', 15));
        } catch (LockTimeoutException) {
            return false;
        }
    }

    /**
     * The sweep gives up the old data copy of a sleeping preview, under the same lock as every start. False when
     * the lock is held, the preview is not asleep or there was nothing to release.
     */
    public function releaseStaleData(BranchDeployment $deployment): bool
    {
        $lock = Cache::lock($this->containerLockName($deployment), self::LOCK_SECONDS);

        if (! $lock->get()) {
            return false;
        }

        try {
            $deployment->refresh();

            return $deployment->status === DeploymentStatus::Hibernated && $this->datasetClones->releaseStale($deployment);
        } finally {
            $lock->release();
        }
    }

    private function containerLockName(BranchDeployment $deployment): string
    {
        return "deployment-container:{$deployment->id}";
    }

    /**
     * A preview of a public repo never holds the shared variables and files, whether it is new, woken or refreshed.
     * Each road runs this before it starts the container or runs a command in it.
     */
    private function removePrivateAccessOfPublicRepo(BranchDeployment $deployment): void
    {
        // Read now: the repository a job loaded earlier may have become public since.
        $deployment->load('repository');

        if ($deployment->repository->isPublicOnGitHub()) {
            $this->sandbox->removePrivateAccess($deployment->container_name);
        }
    }

    /**
     * Resolves the recipe for the commit being started or refreshed and keeps
     * it on the deployment, so request-time readers (the waker, the dashboard)
     * never resolve it themselves.
     */
    private function resolveManifest(BranchDeployment $deployment, ?string $commitSha): PreviewManifest
    {
        $manifest = $this->manifests->manifestFor($deployment, $commitSha);
        $deployment->forceFill(['preview_manifest' => $manifest])->saveQuietly();

        return PreviewManifest::fromArray($manifest);
    }

    /** Takes a plain container name or a joined "server:name". */
    public function resolveContainerIp(string $containerName): string
    {
        $reference = SandboxReference::parse($containerName);

        try {
            $this->servers->assertReachable($reference->server);
        } catch (SandboxServerUnreachable $unreachable) {
            throw new DeploymentStartTimeoutException('ip_resolution', $unreachable->getMessage());
        }

        $result = Process::timeout(self::QUERY_TIMEOUT)->run("incus list {$reference->listArguments()} -c n,4 -f csv");

        if ($result->exitCode() !== 0) {
            throw new DeploymentStartTimeoutException('ip_resolution', "Failed to list container {$containerName}");
        }

        $line = trim($result->output());

        // `incus list -c 4` returns one "ip (iface)" entry per line per
        // container NIC. We want the Incus-bridge-facing interface (eth0),
        // not any docker0 / br-<hash> the container might create when the
        // app spins up its own Docker daemon. Those inner-bridge IPs
        // (172.17.x.x, 172.18.x.x) happen to sort first in the CSV and
        // are unreachable from the Yak container's network.
        //
        // Incus lists every container whose name starts with the given one, so only the row of this container counts.
        if (preg_match('/^' . preg_quote($reference->container, '/') . ',("[^"]*"|.*)/m', $line, $row)
            && preg_match('/\b(\d{1,3}(?:\.\d{1,3}){3})\s*\(eth0\)/', $row[1], $m)) {
            try {
                return $this->servers->ownAddress($reference->server, $m[1]);
            } catch (SandboxCommandFailed $refused) {
                throw new DeploymentStartTimeoutException('ip_resolution', $refused->getMessage());
            }
        }

        throw new DeploymentStartTimeoutException('ip_resolution', "No eth0 IPv4 for container {$containerName}");
    }

    public function applyCheckoutRefresh(BranchDeployment $deployment, string $commitSha, ?int $deadline = null): void
    {
        $deployment->loadMissing('repository');
        $this->removePrivateAccessOfPublicRepo($deployment);
        $manifest = $this->resolveManifest($deployment, $commitSha);
        $workspace = IncusSandboxManager::workspacePath();

        // GitHub App installation tokens TTL out after ~1 hour, so the
        // helper baked into the template at setup time is stale by the
        // time we re-fetch. Re-inject a fresh token before each fetch.
        // Routed through IncusSandboxManager (not exec()) so the token
        // never lands in deployment_logs.
        $this->sandbox->injectGitCredentials($deployment->container_name, $deployment->repository, needsWrite: false);

        // cold_start typically runs `docker compose up`, whose inner
        // containers bind-mount /workspace and create directories
        // (Laravel's bootstrap/cache, storage/*) as their own user
        // (root or www-data). Yak then can't unlink files inside those
        // dirs during checkout. Reclaim ownership as root first.
        $this->exec($deployment, 'reclaim_workspace', self::reclaimWorkspaceCommand($workspace), $manifest->checkoutRefreshTimeoutSeconds, asRoot: true, deadline: $deadline);

        // After a force push no branch leads to an earlier commit any more, so it is asked for by its name.
        $this->exec($deployment, 'fetch', "cd {$workspace} && git fetch --all --prune && { git cat-file -e {$commitSha}^{commit} 2>/dev/null || git fetch origin {$commitSha}; }", $manifest->checkoutRefreshTimeoutSeconds, deadline: $deadline);
        $this->exec($deployment, 'checkout', "cd {$workspace} && git checkout --force {$commitSha}", $manifest->checkoutRefreshTimeoutSeconds, deadline: $deadline);

        $hasRepoHook = Process::timeout(self::QUERY_TIMEOUT)->run("incus exec {$deployment->container_name} -- test -f {$workspace}/.yak/preview.sh")
            ->exitCode() === 0;

        if ($hasRepoHook) {
            $this->exec($deployment, 'refresh', "{$workspace}/.yak/preview.sh {$commitSha}", $manifest->checkoutRefreshTimeoutSeconds, deadline: $deadline);
        } elseif ($manifest->checkoutRefresh !== '') {
            $this->exec($deployment, 'refresh', $manifest->checkoutRefresh, $manifest->checkoutRefreshTimeoutSeconds, deadline: $deadline);
        }

        $deployment->update([
            'current_commit_sha' => $commitSha,
            'dirty' => false,
        ]);
    }

    /**
     * Shell script that gives `yak` ownership of everything git touches
     * during fetch/checkout, and nothing else.
     *
     * A blanket `chown -R` also captures git-ignored paths, which is where
     * a compose stack keeps its bind-mounted state: ClickHouse's data dir,
     * Redis' dump, an app's node_modules. Those belong to the service's own
     * uid, and the services are already running by the time this executes,
     * so reassigning them pulls the filesystem out from under a live
     * process that will not recover until its container is recreated.
     *
     * Git only ever reads or rewrites tracked files, so pruning the ignored
     * set costs nothing and leaves service state intact. A workspace that
     * is not a git checkout keeps the blanket behaviour.
     */
    public static function reclaimWorkspaceCommand(string $workspace): string
    {
        return <<<SH
        cd {$workspace} || exit 1
        if [ -d .git ]; then
          ignored=()
          while IFS= read -r -d '' path; do
            ignored+=( -path "./\${path%/}" -prune -o )
          done < <(git -c safe.directory='*' ls-files --others --ignored --exclude-standard --directory -z)
          find . "\${ignored[@]}" -exec chown yak:yak {} +
        else
          chown -R yak:yak .
        fi
        SH;
    }

    public function stop(BranchDeployment $deployment): void
    {
        // `incus stop` defaults to `--timeout -1`, i.e. wait forever for a
        // clean shutdown. A preview container is by definition running an
        // app server that may not exit promptly, so bound the graceful
        // window and then kill it rather than hanging the hibernation.
        $container = $deployment->container_name;

        $result = Process::timeout(self::STOP_TIMEOUT + 30)
            ->run("incus stop {$container} --timeout " . self::STOP_TIMEOUT);

        if ($result->exitCode() === 0) {
            return;
        }

        $forced = Process::timeout(self::STOP_TIMEOUT)->run("incus stop {$container} --force");

        if ($forced->exitCode() !== 0) {
            throw new RuntimeException("Failed to stop container: {$forced->errorOutput()}");
        }
    }

    /**
     * Stops the container so that others can be cloned from it. It gives up its data copy: each clone gets one of its own,
     * and could not start with the disk of another.
     */
    public function stopForCloning(BranchDeployment $deployment): void
    {
        $this->stop($deployment);
        $this->datasetClones->destroyFor($deployment);
    }

    public function destroy(BranchDeployment $deployment): void
    {
        $result = Process::timeout(self::LIFECYCLE_TIMEOUT)->run("incus delete --force {$deployment->container_name}");

        if (! $result->successful() && ! str_contains(strtolower($result->errorOutput()), 'not found')) {
            throw new RuntimeException("Failed to destroy container: {$result->errorOutput()}");
        }

        $this->datasetClones->destroyFor($deployment);
    }

    private function exec(BranchDeployment $deployment, string $phase, string $command, int $timeoutSeconds, bool $asRoot = false, ?int $deadline = null): void
    {
        $secondsLeft = $deadline === null ? null : $deadline - now()->getTimestamp();

        if ($secondsLeft !== null && $secondsLeft <= 0) {
            throw new PreviewStartTooSlow($phase, 0, isWholeStart: true);
        }

        $isCutByDeadline = $secondsLeft !== null && $secondsLeft < $timeoutSeconds;
        $timeoutSeconds = $isCutByDeadline ? $secondsLeft : $timeoutSeconds;

        $container = $deployment->container_name;
        $startedAt = microtime(true);

        // Phase row carries the command and meta. Streaming output lands
        // in deployment_log_chunks (INSERT-only, longText) so a chatty
        // docker build doesn't get capped or hammer UPDATEs on a growing
        // row. The deployment page concatenates chunks for display, like
        // a CI log viewer.
        $log = DeploymentLog::create([
            'branch_deployment_id' => $deployment->id,
            'level' => 'info',
            'phase' => $phase,
            'message' => "\$ {$command}",
            'metadata' => null,
        ]);

        /** @var string $buffer mutated by reference from the output callback below */
        $buffer = '';
        $lastFlush = microtime(true);

        $flush = function () use (&$buffer, $log): void {
            if ($buffer === '') {
                return;
            }
            $log->chunks()->create([
                'chunk' => $buffer,
                'created_at' => now(),
            ]);
            $buffer = '';
        };

        try {
            $result = $this->sandbox->run(
                $container,
                $command,
                timeout: $timeoutSeconds,
                asRoot: $asRoot,
                output: function (string $type, string $chunk) use (&$buffer, &$lastFlush, $flush): void {
                    $buffer .= $chunk;
                    // Throttle: at most one chunk row per 500ms or when the
                    // buffer crosses 4 KiB. Keeps row count reasonable on
                    // very chatty builds without losing live-feel.
                    $now = microtime(true);
                    if ($now - $lastFlush > 0.5 || strlen($buffer) > 4096) {
                        $flush();
                        $lastFlush = $now;
                    }
                },
            );
        } catch (ProcessTimedOutException $exception) {
            $flush();
            // The row stays at `info`: the output of a slow command is progress, which would give each timeout its own repair fingerprint.
            $log->update(['metadata' => ['timed_out_after_seconds' => $timeoutSeconds]]);

            throw $deadline === null ? $exception : new PreviewStartTooSlow($phase, $timeoutSeconds, $isCutByDeadline);
        }

        $flush();

        // Fallback: when streaming produced no chunks (Process::fake
        // doesn't drive the callback, and very fast commands may also
        // exit before the first flush), insert the final captured
        // stdout/stderr as a single chunk so the UI still reflects it.
        if (! $log->chunks()->exists()) {
            $combined = trim($result->output() . "\n" . $result->errorOutput());
            if ($combined !== '') {
                $log->chunks()->create([
                    'chunk' => $combined,
                    'created_at' => now(),
                ]);
            }
        }

        $durationMs = (int) round((microtime(true) - $startedAt) * 1000);

        $log->update([
            'level' => $result->exitCode() === 0 ? 'info' : 'error',
            'metadata' => ['exit_code' => $result->exitCode(), 'duration_ms' => $durationMs],
        ]);

        if ($result->exitCode() !== 0) {
            $message = "Command failed in container {$container} (phase={$phase}): " . TerminalText::plain($result->errorOutput());

            throw in_array($phase, ['cold_start', 'refresh'], true)
                ? new PreviewCommandFailed($message)
                : new RuntimeException($message);
        }
    }

    private function waitForHealthProbe(string $ip, int $port, string $path, int $timeoutSeconds): void
    {
        $deadline = microtime(true) + $timeoutSeconds;
        $url = sprintf('http://%s:%d%s', $ip, $port, $path);

        while (microtime(true) < $deadline) {
            try {
                $response = Http::timeout(2)->get($url);

                if ($response->successful()) {
                    return;
                }
            } catch (ConnectionException) {
                // Connection refused / DNS failure while the in-sandbox
                // application stack is still booting (e.g. nginx/docker
                // proxy not yet bound). Keep polling until the deadline.
            }

            usleep(500_000); // 0.5s
        }

        throw new DeploymentStartTimeoutException('health_probe', "Health probe never returned 2xx at {$url}");
    }
}
