<?php

namespace App\Services\Threads;

use App\DataTransferObjects\SandboxReference;
use App\Enums\ThreadSandboxState;
use App\Exceptions\DeploymentStartTimeoutException;
use App\Exceptions\SandboxCommandFailed;
use App\Exceptions\SandboxFrozen;
use App\Models\Repository;
use App\Models\Thread;
use App\Services\DeploymentContainerManager;
use App\Services\IncusSandboxManager;
use App\Services\Sandboxes\SandboxServers;
use App\Services\Ssh\SandboxShellUser;
use App\Services\Threads\Contracts\SandboxManager;
use Closure;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;
use RuntimeException;

/**
 * Real thread sandboxes on Incus, one container per thread. The sandbox state
 * lives on the thread row; this class only performs the Incus operations.
 */
class IncusThreadSandboxManager implements SandboxManager
{
    private const COMMAND_TIMEOUT = 600;

    private const QUERY_TIMEOUT = 30;

    private const READY_POLL_MILLISECONDS = 200;

    private const ATTACH_ATTEMPTS = 3;

    private const ATTACH_RETRY_MILLISECONDS = 300;

    /** Incus says this when its helper ended before it reported a process in the container: the command has, but for a tiny window, not started. */
    private const ATTACH_FAILED = '/^Error: Failed to retrieve PID of executing child process/mi';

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

    public function create(Thread $thread): void
    {
        $container = $this->target($thread);
        $repository = Repository::where('slug', $thread->repo)->firstOrFail();
        $source = $this->taskSandboxes->resolveSource($repository);

        // Last guard: the bare base image has an empty workspace, so a thread of a repository without a template waits for setup instead.
        if (! $repository->is_workspace && empty($repository->sandbox_snapshot) && $source === $this->taskSandboxes->resolveBaseSource()) {
            throw new RuntimeException("{$repository->slug} has no sandbox template yet. The thread waits for the repository's setup.");
        }

        $copy = ['incus', 'copy', $source, $container];
        $result = Process::timeout(self::COMMAND_TIMEOUT)->run($copy);

        if ($result->failed()) {
            if (! str_contains(strtolower($result->errorOutput()), 'already exists') || ! $this->isUnusedLeftover($thread)) {
                throw SandboxCommandFailed::for('create', $result);
            }

            Log::warning('Replacing the container that a start cut off half way left behind', ['thread' => $thread->id, 'container' => $container]);
            $this->destroy($thread);
            $this->mustRun('create', $copy);
        }

        $this->applyLimits($container);

        $this->recordContainer($thread, SandboxReference::of($thread)->container);
    }

    /**
     * A worker killed during the first start, as by a deploy, leaves its container behind while the thread still has no
     * sandbox. No turn ran in it, so it holds no work. In any other state it may, so it is never deleted then.
     */
    private function isUnusedLeftover(Thread $thread): bool
    {
        return $thread->sandbox_state === ThreadSandboxState::None
            && ! Thread::query()->withoutGlobalScopes()->where('sandbox_container', SandboxReference::of($thread)->container)->whereKeyNot($thread->id)->exists();
    }

    private function applyLimits(string $container): void
    {
        $cpu = (int) config('yak.sandbox.cpu_limit', 4);
        $memory = (string) config('yak.sandbox.memory_limit', '8GB');
        $disk = (string) config('yak.sandbox.disk_limit', '30GB');
        $this->mustRun('create', ['incus', 'config', 'set', $container, "limits.cpu={$cpu}", "limits.memory={$memory}"]);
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

        $result = Process::timeout(self::COMMAND_TIMEOUT)->run(['incus', 'start', $container]);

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

        throw SandboxCommandFailed::for('start (not ready within ' . $timeout . 's)', $probe);
    }

    /** A shell setup that fails here is retried by the job; the shell and the person token refuse an unprepared sandbox. */
    private function prepareShellUser(Thread $thread): void
    {
        Cache::forget(SandboxShellUser::readyCacheKey($thread));

        try {
            SandboxShellUser::ensureReady($this, $thread);
        } catch (\Throwable $exception) {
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
        $result = Process::timeout(300)->run(['incus', 'delete', $this->target($thread), '--force']);

        if ($result->failed() && ! str_contains(strtolower($result->errorOutput()), 'not found')) {
            throw SandboxCommandFailed::for('destroy', $result);
        }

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
        // setpriv gives the sandbox user its own group and supplementary groups (docker);
        // `incus exec --user` alone would leave the command in group root.
        array_push($argv, '--', 'setpriv', '--reuid=' . self::SANDBOX_USER, '--regid=' . self::SANDBOX_USER, '--init-groups', '--', ...$command);

        $process = Process::timeout($timeout ?? self::COMMAND_TIMEOUT);
        if ($stdin !== null) {
            $process = $process->input($stdin);
        }

        for ($attempt = 1; ; $attempt++) {
            $result = $process->run($argv);
            $isAttachFailure = $result->failed() && preg_match(self::ATTACH_FAILED, $result->errorOutput()) === 1;

            if (! $isAttachFailure || $attempt === self::ATTACH_ATTEMPTS) {
                break;
            }

            Sleep::for(self::ATTACH_RETRY_MILLISECONDS)->milliseconds();
        }

        if ($result->failed() && preg_match('/^Error: .*frozen/mi', $result->errorOutput())) {
            throw SandboxFrozen::in('exec', $result);
        }

        if ($isAttachFailure || ($result->failed() && preg_match('/^Error: .*(not found|not running|connection|websocket)/mi', $result->errorOutput()))) {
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
        $this->recordContainer($target, SandboxReference::of($target)->container);
    }

    /** Containers warmed while a person types a new thread are named with this prefix. */
    public const WARM_PREFIX = 'yak-warm-';

    /**
     * Copies the template and starts it for a thread that is not there yet: limits, the public repo removals and its own
     * host key, as a thread's start gives them. Nothing that belongs to a thread goes in: no MCP config, no thread values,
     * no GitHub token. {@see adoptWarm()} adds those when a thread takes the container.
     */
    public function warm(string $source, string $container, bool $isLimited): void
    {
        $this->mustRun('warm', ['incus', 'copy', $source, $container]);
        $this->applyLimits($container);

        if ($isLimited) {
            $this->taskSandboxes->removePrivateAccess($container);
        }

        $this->mustRun('warm', ['incus', 'start', $container]);

        $deadline = now()->addSeconds((int) config('yak.sandbox.ready_timeout_seconds', 60));
        do {
            $probe = Process::timeout(10)->run(['incus', 'exec', $container, '--', 'true']);

            if ($probe->successful()) {
                $this->ensureOwnHostKey($container, $container);

                return;
            }

            Sleep::for(self::READY_POLL_MILLISECONDS)->milliseconds();
        } while (now()->lt($deadline));

        throw SandboxCommandFailed::for('warm (not ready in time)', $probe);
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
        $thread->sandbox_host = SandboxReference::LOCAL;
        $this->recordContainer($thread, $container);
        $this->recordAddress($thread);
        $this->taskSandboxes->pushYakBrowser($container);
        $this->taskSandboxes->pushPlugins($container);

        if (! $thread->hasPublicRepoLimits()) {
            $this->taskSandboxes->pushMcpConfig($container);
        }

        $this->writeThreadEnv($thread);
        $this->prepareEmptyWorkspace($thread);
    }

    /** A container that is gone already counts as deleted. */
    public function deleteContainer(string $container): void
    {
        $result = Process::timeout(300)->run(['incus', 'delete', $container, '--force']);

        if ($result->failed() && ! str_contains(strtolower($result->errorOutput()), 'not found')) {
            throw SandboxCommandFailed::for('delete', $result);
        }
    }

    /**
     * The names of every warmed container on the host, whether a lease, a thread or nobody holds it.
     *
     * @return list<string>
     */
    public function warmContainers(): array
    {
        $result = Process::timeout(self::QUERY_TIMEOUT)->run(['incus', 'list', self::WARM_PREFIX, '--format', 'csv', '--columns', 'n']);

        if ($result->failed()) {
            throw SandboxCommandFailed::for('list', $result);
        }

        return array_values(array_filter(array_map('trim', explode("\n", $result->output())), fn (string $name): bool => str_starts_with($name, self::WARM_PREFIX)));
    }

    public function state(Thread $thread): ThreadSandboxState
    {
        return $thread->sandbox_state;
    }

    /**
     * One `incus info`, to catch a container changed behind our back. Destroyed only when Incus says that it has no such
     * container; any other failure cannot tell a missing container from a slow daemon, so it gives the recorded state.
     */
    public function reconcile(Thread $thread): ThreadSandboxState
    {
        if (! $this->servers->isReachable($thread->sandboxServer())) {
            return $thread->sandbox_state;
        }

        $result = Process::timeout(self::QUERY_TIMEOUT)->run(['incus', 'info', $this->containerName($thread)]);

        if ($result->failed()) {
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

    private function recordContainer(Thread $thread, string $container): void
    {
        $thread->update([
            'sandbox_container' => $container,
            'sandbox_host' => $thread->sandboxServer(),
        ]);
    }

    /**
     * @param  list<string>  $argv
     */
    private function mustRun(string $operation, array $argv): void
    {
        $result = Process::timeout(self::COMMAND_TIMEOUT)->run($argv);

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
