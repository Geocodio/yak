<?php

namespace App\Services\Threads;

use App\DataTransferObjects\SandboxReference;
use App\Enums\ThreadSandboxState;
use App\Exceptions\DeploymentStartTimeoutException;
use App\Exceptions\SandboxCommandFailed;
use App\Exceptions\SandboxFrozen;
use App\Exceptions\SandboxGone;
use App\Exceptions\SandboxNotCreated;
use App\Exceptions\SandboxNotReady;
use App\Exceptions\SandboxServerUnreachable;
use App\Models\Repository;
use App\Models\Thread;
use App\Services\DeploymentContainerManager;
use App\Services\IncusSandboxManager;
use App\Services\Sandboxes\SandboxServers;
use App\Services\Ssh\SandboxShellUser;
use App\Services\Threads\Contracts\SandboxManager;
use Closure;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Process\FakeProcessResult;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;
use RuntimeException;
use Throwable;

/**
 * Real thread sandboxes on Incus, one container per thread. The sandbox state
 * lives on the thread row; this class only performs the Incus operations.
 */
class IncusThreadSandboxManager implements SandboxManager
{
    private const COMMAND_TIMEOUT = 600;

    /** For each command that makes a sandbox on a runner, but the copy for a thread. Below the 120 seconds of WarmSandboxJob. */
    private const RUNNER_CREATION_TIMEOUT = 90;

    private const RUNNER_THREAD_COPY_TIMEOUT = 300;

    private const DELETE_TIMEOUT = 300;

    /** Incus on a paused server can hang. A delete that Incus took goes on after the time limit. */
    private const PAUSED_DELETE_TIMEOUT = 10;

    private const QUERY_TIMEOUT = 30;

    private const READY_POLL_MILLISECONDS = 200;

    private const ATTACH_ATTEMPTS = 3;

    private const ATTACH_RETRY_MILLISECONDS = 300;

    /** Incus says this when its helper ended before it reported a process in the container: the command has, but for a tiny window, not started. */
    private const ATTACH_FAILED = '/^Error: Failed to retrieve PID of executing child process/mi';

    /** Ends the error output of a failed command that ended by itself, see {@see OWN_END_SCRIPT}. */
    private const OWN_END = "\x1eyak-command-ended";

    /**
     * Runs a shell command on another server, where Incus writes a lost connection to the same error output as the command
     * and with the same exit code. The mark tells them apart, because a command that was cut writes none. The command still
     * stops when Incus stops the script around it.
     */
    private const OWN_END_SCRIPT = 'setpriv --pdeathsig KILL -- "$@"; code=$?; [ "$code" -eq 0 ] || printf "\036yak-command-ended" >&2; exit "$code"';

    private const SANDBOX_USER = '1001';

    private const POOL_CACHE_KEY = 'thread-sandbox:pool-used-percent';

    private const POOL_CACHE_SECONDS = 15;

    /** @var Closure(string): ?string */
    private Closure $reader;

    /**
     * @param  (Closure(string): ?string)|null  $reader  Returns a file's contents or null; replaced in tests.
     */
    public function __construct(private IncusSandboxManager $taskSandboxes, private SandboxServers $servers, ?Closure $reader = null)
    {
        $this->reader = $reader ?? static fn (string $path): ?string => is_readable($path)
            ? (file_get_contents($path) ?: null)
            : null;
    }

    public function containerName(Thread $thread): string
    {
        // A research child shares its parent's container.
        return (string) SandboxReference::of($thread);
    }

    /** The name Incus takes for the thread's sandbox, after the server is known to answer. */
    private function target(Thread $thread): string
    {
        $this->servers->assertReachable($thread->sandboxServer());

        return $this->containerName($thread);
    }

    /** The row names the container and its server before the copy, so a start that is cut off leaves nothing that nobody knows. */
    public function create(Thread $thread): void
    {
        $container = $this->target($thread);
        $reference = SandboxReference::of($thread);
        $repository = Repository::where('slug', $thread->repo)->firstOrFail();
        $isLeftover = $this->isUnusedLeftover($thread);
        $nameBefore = $thread->sandbox_container;

        if (! $reference->isLocal()) {
            // It was paused after this thread got its place there.
            if ($this->servers->isPaused($reference->server)) {
                throw SandboxServerUnreachable::named($reference->server);
            }

            $this->recordContainer($thread, $reference);
            $this->taskSandboxes->cloneTemplate($container, $repository, $thread->hasPublicRepoLimits(), function (string $source) use ($thread, $container, $reference, $isLeftover, $nameBefore): void {
                try {
                    $this->copyTemplate($thread, $source, $container, $isLeftover);
                } catch (SandboxNotCreated $exception) {
                    // A thread without a sandbox lets go of a container that is not its own.
                    $thread->update(['sandbox_container' => $thread->isWithoutSandbox() ? null : $nameBefore]);

                    throw $exception;
                } catch (Throwable $exception) {
                    // Whatever has the name can be the sandbox that the row says runs, so the clean-up must not delete it.
                    throw $thread->isWithoutSandbox() ? $exception : new SandboxNotCreated("The sandbox could not be copied on {$reference->server}.", isTimeout: $exception instanceof ProcessTimedOutException, previous: $exception);
                }

                $this->applyLimits($container);
            });
            $this->recordContainer($thread, $reference);

            return;
        }

        $source = $this->taskSandboxes->resolveSource($repository);

        // Last guard: the bare base image has an empty workspace, so a thread of a repository without a template waits for setup instead.
        if (! $repository->is_workspace && empty($repository->sandbox_snapshot) && $source === $this->taskSandboxes->resolveBaseSource()) {
            throw new RuntimeException("{$repository->slug} has no sandbox template yet. The thread waits for the repository's setup.");
        }

        $this->recordContainer($thread, $reference);

        try {
            $this->copyTemplate($thread, $source, $container, $isLeftover);
        } catch (SandboxCommandFailed $exception) {
            // Nothing was made, and a new name would keep the thread on this server.
            $thread->update(['sandbox_container' => $nameBefore]);

            throw $exception;
        }

        $this->applyLimits($container);
        $this->recordContainer($thread, $reference);
    }

    /** @throws SandboxCommandFailed as SandboxNotCreated when the name on a runner belongs to a container that may hold work */
    private function copyTemplate(Thread $thread, string $source, string $container, bool $isLeftover): void
    {
        $copy = ['incus', 'copy', $source, $container];
        $seconds = SandboxReference::parse($container)->isLocal() ? self::COMMAND_TIMEOUT : self::RUNNER_THREAD_COPY_TIMEOUT;
        $result = Process::timeout($seconds)->run($copy);

        if ($result->successful()) {
            return;
        }

        $failure = SandboxCommandFailed::for('create', $result);

        if (! str_contains(strtolower($result->errorOutput()), 'already exists')) {
            throw $failure;
        }

        if (! $isLeftover) {
            throw SandboxReference::parse($container)->isLocal() ? $failure : new SandboxNotCreated("{$container} is there already and can hold work.", isServerFault: false, isNameTaken: true);
        }

        Log::warning('Replacing the container that a start cut off half way left behind', ['thread' => $thread->id, 'container' => $container]);
        $this->destroy($thread);
        $this->mustRun('create', $copy, $seconds);
    }

    /**
     * A worker killed during the first start, as by a deploy, leaves its container behind while the thread still has no
     * sandbox. No turn ran in it, so it holds no work. In any other state it may, so it is never deleted then.
     */
    private function isUnusedLeftover(Thread $thread): bool
    {
        $reference = SandboxReference::of($thread);

        return ($thread->sandbox_state === ThreadSandboxState::None || $thread->hasUndeletedCopy())
            && ! Thread::query()->withoutGlobalScopes()->where('sandbox_container', $reference->container)->whereKeyNot($thread->id)
                // A sub-thread that used an earlier sandbox keeps the name, but only a sandbox on this server can be this one.
                ->when(! $reference->isLocal(), fn (Builder $query) => $query->where('sandbox_host', $reference->server))
                ->exists();
    }

    /** A runner that hangs must not hold a thread for long: another server can take it. */
    private static function creationSeconds(string $container): int
    {
        return SandboxReference::parse($container)->isLocal() ? self::COMMAND_TIMEOUT : self::RUNNER_CREATION_TIMEOUT;
    }

    private function applyLimits(string $container): void
    {
        $cpu = (int) config('yak.sandbox.cpu_limit', 4);
        $memory = (string) config('yak.sandbox.memory_limit', '8GB');
        $disk = (string) config('yak.sandbox.disk_limit', '30GB');
        $this->mustRun('create', ['incus', 'config', 'set', $container, "limits.cpu={$cpu}", "limits.memory={$memory}"], self::creationSeconds($container));
        $this->query(['incus', 'config', 'device', 'set', $container, 'root', "size={$disk}"]);
    }

    /**
     * A container that is already running gets the same setup: a deploy can restart it while the sweep records it as
     * stopped, and a start that was cut off leaves it running.
     */
    public function start(Thread $thread): void
    {
        $container = $this->target($thread);
        $isLimited = $thread->hasPublicRepoLimits();

        if ($isLimited) {
            $this->taskSandboxes->removePrivateAccess($container);
        }

        $result = Process::timeout(self::creationSeconds($container))->run(['incus', 'start', $container]);

        if ($result->failed() && ! str_contains(strtolower($result->errorOutput()), 'already running')) {
            throw SandboxCommandFailed::for('start', $result);
        }

        $timeout = (int) config('yak.sandbox.ready_timeout_seconds', 60);
        $deadline = now()->addSeconds($timeout);
        do {
            $probe = Process::timeout(10)->run(['incus', 'exec', $container, '--', 'true']);
            if ($probe->successful()) {
                $this->ensureOwnHostKey($container, SandboxReference::of($thread)->container);
                $this->recordAddress($thread);
                $this->taskSandboxes->pushYakBrowser($container);
                $this->taskSandboxes->pushPlugins($container);
                if (! $isLimited) {
                    $this->taskSandboxes->pushMcpConfig($container);
                }
                $this->writeThreadEnv($thread);
                $this->prepareEmptyWorkspace($thread);
                $this->prepareShellUser($thread);

                return;
            }
            Sleep::for(self::READY_POLL_MILLISECONDS)->milliseconds();
        } while (now()->lt($deadline));

        throw SandboxNotReady::in('start (not ready within ' . $timeout . 's)', $probe);
    }

    /** A shell setup that fails here is retried by the job; the shell and the person token refuse an unprepared sandbox. */
    private function prepareShellUser(Thread $thread): void
    {
        Cache::forget(SandboxShellUser::readyCacheKey($thread));

        try {
            SandboxShellUser::ensureReady($this, $thread);
        } catch (Throwable $exception) {
            Log::warning('Preparing the sandbox for shells failed', ['thread' => $thread->id, 'error' => $exception->getMessage()]);
        }
    }

    /**
     * A thread that starts without a repository works in an empty folder that is a local git
     * repository with no remote, so the agent's usual git commands and diffs keep working.
     */
    private function prepareEmptyWorkspace(Thread $thread): void
    {
        if (! $thread->isWorkspaceOnly()) {
            return;
        }

        $workspace = (string) config('yak.sandbox.workspace_path', '/workspace');
        $container = $this->containerName($thread);
        $this->mustRun('prepare workspace', ['incus', 'exec', $container, '--', 'sh', '-c', 'mkdir -p "$1" && chown ' . self::SANDBOX_USER . ' "$1"', 'sh', $workspace]);
        $this->mustRun('prepare workspace', ['incus', 'exec', $container, '--cwd', $workspace, '--env', 'HOME=/home/yak', '--', 'setpriv', '--reuid=' . self::SANDBOX_USER, '--regid=' . self::SANDBOX_USER, '--init-groups', '--', 'git', 'init', '--quiet']);
    }

    public function pause(Thread $thread): void
    {
        $this->mustRun('pause', ['incus', 'pause', $this->target($thread)]);
    }

    /** A container that is already running counts as resumed: the row can lag behind Incus. */
    public function resume(Thread $thread): void
    {
        $result = Process::timeout(self::COMMAND_TIMEOUT)->run(['incus', 'resume', $this->target($thread)]);

        if ($result->failed() && ! str_contains(strtolower($result->errorOutput()), 'already running')) {
            throw SandboxCommandFailed::for('resume', $result);
        }

        $this->recordAddress($thread);
        $this->writeThreadEnv($thread);
        $this->pushRecorder($thread);
    }

    public function pushRecorder(Thread $thread): void
    {
        $this->taskSandboxes->pushYakBrowser($this->target($thread));
    }

    public function stop(Thread $thread, int $timeoutSeconds): void
    {
        $container = $this->target($thread);
        $result = Process::timeout($timeoutSeconds + 30)->run(['incus', 'stop', $container, '--timeout', (string) $timeoutSeconds]);

        if ($result->failed()) {
            $this->mustRun('stop', ['incus', 'stop', $container, '--force']);
        }

        $thread->update(['sandbox_ip' => null]);
    }

    public function setMemoryLimit(Thread $thread, string $limit): void
    {
        $this->mustRun('memory limit', ['incus', 'config', 'set', $this->target($thread), "limits.memory={$limit}"]);
    }

    public function destroy(Thread $thread): void
    {
        $this->delete('destroy', $this->target($thread));

        $thread->update(['sandbox_ip' => null]);
    }

    /**
     * Returns non-zero exits to the caller; throws only when Incus itself could not run the command.
     *
     * @param  list<string>  $command
     * @param  array<string, string>  $env
     */
    public function exec(Thread $thread, array $command, #[\SensitiveParameter] ?string $stdin = null, array $env = [], ?int $timeout = null): ProcessResult
    {
        $argv = ['incus', 'exec', $this->target($thread), '--cwd', (string) config('yak.sandbox.workspace_path', '/workspace'), '--env', 'HOME=/home/yak'];
        foreach ($env as $name => $value) {
            array_push($argv, '--env', "{$name}={$value}");
        }

        // The scripts of a repository run in a shell, and any program in them can write what looks like an error of Incus.
        if (! SandboxReference::of($thread)->isLocal() && in_array($command[0] ?? null, ['bash', 'sh'], true)) {
            $command = ['sh', '-c', self::OWN_END_SCRIPT, 'sh', ...$command];
        }

        // setpriv gives the sandbox user its own group and supplementary groups (docker);
        // `incus exec --user` alone would leave the command in group root.
        array_push($argv, '--', 'setpriv', '--reuid=' . self::SANDBOX_USER, '--regid=' . self::SANDBOX_USER, '--init-groups', '--', ...$command);

        $process = Process::timeout($timeout ?? self::COMMAND_TIMEOUT);
        if ($stdin !== null) {
            $process = $process->input($stdin);
        }

        for ($attempt = 1; ; $attempt++) {
            $result = $process->run($argv);

            if ($result->failed() && str_ends_with(rtrim($result->errorOutput()), self::OWN_END)) {
                return new FakeProcessResult(exitCode: (int) $result->exitCode(), output: $result->output(), errorOutput: substr(rtrim($result->errorOutput()), 0, -strlen(self::OWN_END)));
            }

            $isAttachFailure = $result->failed() && preg_match(self::ATTACH_FAILED, $result->errorOutput()) === 1;

            if (! $isAttachFailure || $attempt === self::ATTACH_ATTEMPTS) {
                break;
            }

            Sleep::for(self::ATTACH_RETRY_MILLISECONDS)->milliseconds();
        }

        if ($result->failed() && preg_match('/^Error: .*frozen/mi', $result->errorOutput())) {
            throw SandboxFrozen::in('exec', $result);
        }

        if ($result->failed() && preg_match('/^Error: Failed to fetch instance .*Instance not found/mi', $result->errorOutput())) {
            throw SandboxGone::in('exec', $result);
        }

        if ($isAttachFailure
            || ($result->failed() && preg_match('/^Error: .*(not found|not running|connection|websocket)/mi', $result->errorOutput()))
            || ($result->failed() && ! SandboxReference::of($thread)->isLocal() && SandboxCommandFailed::isConnectionError($result->errorOutput()))) {
            throw SandboxCommandFailed::for('exec', $result);
        }

        return $result;
    }

    public function copyFrom(Thread $source, Thread $target): void
    {
        $target->sandbox_host = $source->sandboxServer();
        $this->servers->assertReachable($target->sandboxServer());
        $container = $this->containerName($target);
        $this->mustRun('copy', ['incus', 'copy', $this->containerName($source), $container, '--stateless']);
        $this->recordContainer($target, SandboxReference::of($target));
    }

    /** Containers warmed while a person types a new thread are named with this prefix. */
    public const WARM_PREFIX = 'yak-warm-';

    /**
     * Makes and starts a container for a thread that is not there yet, from the template of the repository on the
     * container's server: limits, the public repo removals and its own host key, as a thread's start gives them. Nothing
     * that belongs to a thread goes in: no MCP config, no thread values, no GitHub token. {@see adoptWarm()} adds those
     * when a thread takes the container.
     *
     * @param  string  $container  with its server, see {@see SandboxReference}
     * @return string the source it was copied from
     */
    public function warmRepository(Repository $repository, string $container, bool $isLimited): string
    {
        $server = SandboxReference::parse($container)->server;

        if ($server === SandboxReference::LOCAL) {
            $source = $this->taskSandboxes->resolveSource($repository);
            $this->warm($source, $container, $isLimited);

            return $source;
        }

        $this->servers->assertReachable($server);

        return $this->taskSandboxes->cloneTemplate(
            $container,
            $repository,
            $isLimited,
            fn (string $source) => $this->copyForWarm($source, $container, $isLimited),
            fn () => $this->startWarm($container),
        );
    }

    /** The same from a source on the main server, for a container that no thread takes. */
    public function warm(string $source, string $container, bool $isLimited): void
    {
        $this->copyForWarm($source, $container, $isLimited);
        $this->startWarm($container);
    }

    private function copyForWarm(string $source, string $container, bool $isLimited): void
    {
        $this->mustRun('warm', ['incus', 'copy', $source, $container], self::creationSeconds($container));
        $this->applyLimits($container);

        if ($isLimited) {
            $this->taskSandboxes->removePrivateAccess($container);
        }
    }

    private function startWarm(string $container): void
    {
        $this->mustRun('warm', ['incus', 'start', $container], self::creationSeconds($container));

        $deadline = now()->addSeconds((int) config('yak.sandbox.ready_timeout_seconds', 60));
        do {
            $probe = Process::timeout(10)->run(['incus', 'exec', $container, '--', 'true']);

            if ($probe->successful()) {
                $this->ensureOwnHostKey($container, SandboxReference::parse($container)->container);

                return;
            }

            Sleep::for(self::READY_POLL_MILLISECONDS)->milliseconds();
        } while (now()->lt($deadline));

        throw SandboxNotReady::in('warm (not ready in time)', $probe);
    }

    /**
     * Fetches the default branch into a warmed container. The token, when there is one, comes on stdin and lives only in
     * the environment of that one git process: no file, no command line, no credential helper that could store it.
     */
    public function fetchInWarm(string $container, string $branch, #[\SensitiveParameter] string $token): ProcessResult
    {
        $script = 'IFS= read -r YAK_FETCH_TOKEN; export YAK_FETCH_TOKEN; exec git -c credential.helper= -c credential.https://github.com.helper= '
            . '-c "credential.helper=!f() { echo username=x-access-token; echo \"password=\$YAK_FETCH_TOKEN\"; }; f" fetch --quiet origin "$1"';

        return Process::timeout(30)->input($token . "\n")->run([
            'incus', 'exec', $container, '--cwd', (string) config('yak.sandbox.workspace_path', '/workspace'), '--env', 'HOME=/home/yak',
            '--', 'setpriv', '--reuid=' . self::SANDBOX_USER, '--regid=' . self::SANDBOX_USER, '--init-groups', '--', 'sh', '-c', $script, 'sh', $branch,
        ]);
    }

    /** The thread takes a running warmed container: it gets what a thread's start gives after the container is ready. */
    public function adoptWarm(Thread $thread, string $container): void
    {
        $reference = SandboxReference::parse($container);
        $this->servers->assertReachable($reference->server);
        $this->recordContainer($thread, $reference);
        $this->recordAddress($thread);
        $this->taskSandboxes->pushYakBrowser($container);
        $this->taskSandboxes->pushPlugins($container);

        if (! $thread->hasPublicRepoLimits()) {
            $this->taskSandboxes->pushMcpConfig($container);
        }

        $this->writeThreadEnv($thread);
        $this->prepareEmptyWorkspace($thread);
    }

    /**
     * A container that is gone already counts as deleted.
     *
     * @param  string  $container  with its server, see {@see SandboxReference}
     */
    public function deleteContainer(string $container): void
    {
        $this->servers->assertReachable(SandboxReference::parse($container)->server);
        $this->delete('delete', $container);
    }

    private function delete(string $operation, string $container): void
    {
        $seconds = $this->servers->isPaused(SandboxReference::parse($container)->server) ? self::PAUSED_DELETE_TIMEOUT : self::DELETE_TIMEOUT;
        $result = Process::timeout($seconds)->run(['incus', 'delete', $container, '--force']);

        if ($result->failed() && ! str_contains(strtolower($result->errorOutput()), 'not found')) {
            throw SandboxCommandFailed::for($operation, $result);
        }
    }

    /**
     * The names of every warmed container on the server, whether a lease, a thread or nobody holds it.
     *
     * @return list<string>
     */
    public function warmContainers(string $server = SandboxReference::LOCAL): array
    {
        $this->servers->assertReachable($server);
        // A server and a name in one argument give an empty list.
        $where = $server === SandboxReference::LOCAL ? [] : ["{$server}:"];
        $result = Process::timeout(self::QUERY_TIMEOUT)->run(['incus', 'list', ...$where, self::WARM_PREFIX, '--format', 'csv', '--columns', 'n']);

        if ($result->failed()) {
            throw SandboxCommandFailed::for('list', $result);
        }

        // A runner writes this list itself, and its names go into commands.
        return array_values(array_filter(array_map('trim', explode("\n", $result->output())), fn (string $name): bool => preg_match('/^' . self::WARM_PREFIX . '[a-z0-9-]+$/D', $name) === 1));
    }

    public function state(Thread $thread): ThreadSandboxState
    {
        return $thread->sandbox_state;
    }

    /** One `incus info`, for the sweep to catch a container changed behind our back. */
    public function reconcile(Thread $thread): ThreadSandboxState
    {
        if (! $this->servers->isReachable($thread->sandboxServer())) {
            return $thread->sandbox_state;
        }

        $result = Process::timeout(self::QUERY_TIMEOUT)->run(['incus', 'info', $this->containerName($thread)]);

        if ($result->failed()) {
            // Any other failure, as of an Incus that does not answer, says nothing about the sandbox.
            return str_contains($result->errorOutput(), 'Instance not found') ? ThreadSandboxState::Destroyed : $thread->sandbox_state;
        }

        preg_match('/^Status:\s*(\w+)/mi', $result->output(), $match);

        return match (strtoupper($match[1] ?? '')) {
            'RUNNING' => ThreadSandboxState::Running,
            'FROZEN' => ThreadSandboxState::Paused,
            default => ThreadSandboxState::Stopped,
        };
    }

    /** MemAvailable plus the ZFS ARC above its minimum, which the kernel gives back under pressure. */
    public function availableMemoryBytes(): int
    {
        $available = 0;
        if (preg_match('/^MemAvailable:\s+(\d+)\s+kB/m', ($this->reader)('/proc/meminfo') ?? '', $match)) {
            $available = (int) $match[1] * 1024;
        }

        $arc = ($this->reader)('/proc/spl/kstat/zfs/arcstats');
        if ($arc !== null
            && preg_match('/^size\s+\d+\s+(\d+)/m', $arc, $size)
            && preg_match('/^c_min\s+\d+\s+(\d+)/m', $arc, $min)) {
            $available += max(0, (int) $size[1] - (int) $min[1]);
        }

        return $available;
    }

    public function totalMemoryBytes(): int
    {
        return preg_match('/^MemTotal:\s+(\d+)\s+kB/m', ($this->reader)('/proc/meminfo') ?? '', $match) ? (int) $match[1] * 1024 : 0;
    }

    public function cpuUsedRatio(): float
    {
        if (! preg_match('/^(\d+(?:\.\d+)?)/', ($this->reader)('/proc/loadavg') ?? '', $match)) {
            return 0.0;
        }

        return min(1.0, max(0.0, (float) $match[1] / $this->cpuCores()));
    }

    public function cpuCores(): int
    {
        return max(1, preg_match_all('/^processor\s*:/m', ($this->reader)('/proc/cpuinfo') ?? ''));
    }

    public function poolUsedPercent(): float
    {
        return Cache::remember(self::POOL_CACHE_KEY, self::POOL_CACHE_SECONDS, function (): float {
            $pool = (string) config('yak.sandbox.incus_pool', 'default');
            $result = Process::timeout(self::QUERY_TIMEOUT)->run(['incus', 'storage', 'info', $pool, '--bytes']);

            if ($result->failed()
                || ! preg_match('/space used:\s*"?(\d+)"?/i', $result->output(), $used)
                || ! preg_match('/total space:\s*"?(\d+)"?/i', $result->output(), $total)) {
                throw SandboxCommandFailed::for('pool usage', $result);
            }

            $totalBytes = (float) $total[1];

            return $totalBytes > 0 ? round((float) $used[1] / $totalBytes * 100, 2) : 100.0;
        });
    }

    /** Best effort: a missed lookup clears any previous address so the preview waker resolves and records it itself. */
    /**
     * Writes the values the welcome splash shows to ~/.yak-thread.env as one KEY=value line each. The splash
     * parses the file and never sources it, and control characters are removed here so a title cannot inject
     * lines or terminal escapes.
     */
    private function writeThreadEnv(Thread $thread): void
    {
        $values = [
            'TITLE' => $thread->title,
            'PUBLIC_ID' => $thread->public_id,
            'REPO' => $thread->repo,
            'BRANCH' => (string) $thread->branch,
            'DOCS_URL' => config('docs.base_url') . config('docs.anchors.ssh'),
        ];

        $lines = '';
        foreach ($values as $key => $value) {
            $lines .= $key . '=' . trim((string) preg_replace('/[[:cntrl:]]+/u', ' ', $value)) . "\n";
        }

        try {
            $this->exec($thread, ['sh', '-c', 'cat > ~/.yak-thread.env'], $lines);
        } catch (SandboxCommandFailed) {
            // The splash falls back to placeholders without the file.
        }
    }

    /**
     * A clone carries the host key of the image it was copied from, so every sandbox would share one key. The first
     * start under a new container name replaces the keys; the marker keeps them stable across later restarts.
     */
    private function ensureOwnHostKey(string $container, string $name): void
    {
        $script = <<<'SH'
            marker=/etc/ssh/yak-host-key-owner
            [ "$(cat "$marker" 2>/dev/null)" = "$1" ] && exit 0
            rm -f /etc/ssh/ssh_host_*
            ssh-keygen -A
            printf '%s' "$1" > "$marker"
            systemctl try-restart ssh.service || true
            SH;

        $this->mustRun('host key', ['incus', 'exec', $container, '--', 'sh', '-c', $script, 'sh', $name]);
    }

    private function recordAddress(Thread $thread): void
    {
        try {
            $thread->update(['sandbox_ip' => app(DeploymentContainerManager::class)->resolveContainerIp($this->containerName($thread))]);
        } catch (DeploymentStartTimeoutException) {
            $thread->update(['sandbox_ip' => null]);
        }
    }

    /** Writes both values also when the model holds them already: another process can have changed the row meanwhile. */
    private function recordContainer(Thread $thread, SandboxReference $reference): void
    {
        $values = ['sandbox_container' => $reference->container, 'sandbox_host' => $reference->server];

        Thread::query()->withoutGlobalScopes()->whereKey($thread->id)->update($values);
        $thread->update($values);
    }

    /**
     * @param  list<string>  $argv
     */
    private function mustRun(string $operation, array $argv, int $seconds = self::COMMAND_TIMEOUT): void
    {
        $result = Process::timeout($seconds)->run($argv);

        if ($result->failed()) {
            throw SandboxCommandFailed::for($operation, $result);
        }
    }

    /**
     * Best-effort command whose failure is ignored.
     *
     * @param  list<string>  $argv
     */
    private function query(array $argv): void
    {
        Process::timeout(self::QUERY_TIMEOUT)->run($argv);
    }
}
