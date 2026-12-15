<?php

namespace App\Services\Datasets;

use App\Exceptions\DatasetCommandFailed;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Process;

/**
 * The only place that builds `incus storage volume` and dataset device
 * commands. Arguments are always an argv array, never a shell string.
 */
class DatasetVolumes
{
    /** Quick commands (info, show, attach, detach) answer within seconds; the limits keep a data step inside the lock that guards it. */
    private const TIMEOUT = 30;

    private const CLONE_TIMEOUT = 120;

    /** Commands that delete or snapshot data, or change the size of a volume. */
    private const SLOW_TIMEOUT = 120;

    /** The state of a container that Incus does not know. */
    public const GONE = 'GONE';

    private const TIMED_OUT = 124;

    /**
     * Creates the volume. A volume that exists keeps its data and only takes the new size:
     * a null size removes the limit.
     */
    public function createVolume(string $volume, ?int $sizeCapGb): void
    {
        $command = ['incus', 'storage', 'volume', 'create', $this->pool(), $volume];
        if ($sizeCapGb !== null) {
            $command[] = "size={$sizeCapGb}GiB";
        }

        $result = $this->process($command);

        if ($result->successful()) {
            return;
        }

        if (! str_contains($result->errorOutput(), 'already exists')) {
            throw DatasetCommandFailed::for('create volume', (int) $result->exitCode(), $this->scrub($result->errorOutput()));
        }

        $sizeCapGb === null ? $this->run('remove volume size', ['incus', 'storage', 'volume', 'unset', $this->pool(), $volume, 'size']) : $this->resizeVolume($volume, $sizeCapGb);
    }

    public function resizeVolume(string $volume, int $gigabytes): void
    {
        $this->run('resize volume', ['incus', 'storage', 'volume', 'set', $this->pool(), $volume, "size={$gigabytes}GiB"], timeout: self::SLOW_TIMEOUT);
    }

    /**
     * Bytes the volume holds, or null when Incus gives no answer.
     */
    public function usedBytes(string $volume): ?int
    {
        $result = $this->process(['incus', 'query', "/1.0/storage-pools/{$this->pool()}/volumes/custom/{$volume}/state"]);
        $used = $result->successful() ? (json_decode($result->output(), true)['usage']['used'] ?? null) : null;

        return is_int($used) ? $used : null;
    }

    /**
     * Whole gibibytes free in the pool, or null when Incus gives no answer.
     */
    public function poolFreeGigabytes(): ?int
    {
        $result = $this->process(['incus', 'storage', 'info', $this->pool(), '--bytes']);

        if ($result->failed() || ! preg_match('/space used:\s*"?(\d+)"?/i', $result->output(), $used) || ! preg_match('/total space:\s*"?(\d+)"?/i', $result->output(), $total)) {
            return null;
        }

        return max(0, intdiv((int) $total[1] - (int) $used[1], 1024 ** 3));
    }

    /**
     * Makes the sandbox's `yak` user the owner of a path inside the container.
     */
    public function giveToSandboxUser(string $container, string $path): void
    {
        $this->run('give volume to sandbox user', ['incus', 'exec', $container, '--', 'chown', 'yak:yak', $path]);
    }

    /** The instance status in upper case (`STOPPED`, `RUNNING`), or null when Incus gives no answer. */
    public function instanceStatus(string $container): ?string
    {
        $state = $this->instanceState($container);

        return $state === self::GONE ? null : $state;
    }

    /** The status like instanceStatus, GONE on the measured "not found" answer, and null on any other failure. */
    public function instanceState(string $container): ?string
    {
        $result = $this->process(['incus', 'info', $container], self::TIMEOUT);

        if (! $result->successful()) {
            $error = $result->errorOutput();

            return str_contains($error, 'Failed to fetch instance') && str_contains($error, 'Instance not found') ? self::GONE : null;
        }

        return preg_match('/^Status:\s*(\w+)/mi', $result->output(), $match) ? strtoupper($match[1]) : null;
    }

    /**
     * Makes the sandbox user the owner of the mount folder itself. Nothing below it is touched, and
     * nothing at all when the owner is right already: the data can be hundreds of gigabytes.
     */
    public function claimMountForSandboxUser(string $container, string $path): void
    {
        $this->run('give volume to sandbox user', ['incus', 'exec', $container, '--', 'sh', '-c', '[ "$(stat -c %U "$1")" = yak ] || chown yak:yak "$1"', 'sh', $path]);
    }

    /**
     * Writes a gitignore pattern once into the exclude file of the repository in the workspace folder, as the
     * sandbox user. Nothing happens when the workspace is not a repository.
     */
    public function excludeFromGit(string $container, string $workspace, string $pattern): void
    {
        $script = '[ -d .git ] || exit 0; mkdir -p .git/info; f=.git/info/exclude; grep -qxF -- "$1" "$f" 2>/dev/null && exit 0; [ -n "$(tail -c1 "$f" 2>/dev/null)" ] && echo >> "$f"; printf "%s\\n" "$1" >> "$f"';

        $this->run('exclude data from git', ['incus', 'exec', $container, '--cwd', $workspace, '--env', 'HOME=/home/yak', '--', 'setpriv', '--reuid=1001', '--regid=1001', '--init-groups', '--', 'sh', '-c', $script, 'sh', $pattern]);
    }

    /**
     * @param  bool  $mayExist  a snapshot of that name is fine: an earlier run took it and then stopped
     */
    public function snapshot(string $volume, string $version, bool $mayExist = false): void
    {
        $this->run('snapshot', ['incus', 'storage', 'volume', 'snapshot', 'create', $this->pool(), $volume, $version], tolerate: $mayExist ? 'already in use' : null, timeout: self::SLOW_TIMEOUT);
    }

    public function deleteSnapshot(string $volume, string $version): void
    {
        $this->run('delete snapshot', ['incus', 'storage', 'volume', 'snapshot', 'delete', $this->pool(), $volume, $version], tolerate: 'not found', timeout: self::SLOW_TIMEOUT);
    }

    public function deleteVolume(string $volume): void
    {
        $this->run('delete volume', ['incus', 'storage', 'volume', 'delete', $this->pool(), $volume], tolerate: 'not found', timeout: self::SLOW_TIMEOUT);
    }

    public function clone(string $volume, string $version, string $clone): void
    {
        $pool = $this->pool();

        $this->run('clone', ['incus', 'storage', 'volume', 'copy', "{$pool}/{$volume}/{$version}", "{$pool}/{$clone}"], timeout: self::CLONE_TIMEOUT);
    }

    public function attach(string $container, string $volume, string $path, bool $readOnly = false): void
    {
        $command = ['incus', 'config', 'device', 'add', $container, 'data', 'disk', 'pool=' . $this->pool(), "source={$volume}", "path={$path}"];
        if ($readOnly) {
            $command[] = 'readonly=true';
        }

        $this->run('attach', $command);
    }

    public function detach(string $container): void
    {
        $this->run('detach', ['incus', 'config', 'device', 'remove', $container, 'data'], tolerate: "doesn't exist");
    }

    /**
     * Deletes the volume. False when Incus says it is in use; a volume that is not there counts as deleted.
     */
    public function deleteVolumeUnlessInUse(string $volume): bool
    {
        $result = $this->process(['incus', 'storage', 'volume', 'delete', $this->pool(), $volume], self::SLOW_TIMEOUT);

        if ($result->successful() || str_contains($result->errorOutput(), 'not found')) {
            return true;
        }

        if (str_contains($result->errorOutput(), 'still in use')) {
            return false;
        }

        throw DatasetCommandFailed::for('delete volume', (int) $result->exitCode(), $this->scrub($result->errorOutput()));
    }

    /**
     * Name and creation time of every custom volume of the pool, or null when the list cannot be read.
     *
     * @return list<array{name: string, created_at: CarbonImmutable}>|null
     */
    public function customVolumes(): ?array
    {
        $result = $this->process(['incus', 'storage', 'volume', 'list', $this->pool(), '--format', 'json']);
        $rows = $result->successful() ? json_decode($result->output(), true) : null;

        if (! is_array($rows)) {
            return null;
        }

        $volumes = [];

        foreach ($rows as $row) {
            if (is_array($row) && ($row['type'] ?? null) === 'custom' && is_string($row['name'] ?? null) && is_string($row['created_at'] ?? null)) {
                $volumes[] = ['name' => $row['name'], 'created_at' => CarbonImmutable::parse($row['created_at'])];
            }
        }

        return $volumes;
    }

    public function volumeExists(string $volume): bool
    {
        $result = $this->process(['incus', 'storage', 'volume', 'show', $this->pool(), $volume]);

        if ($result->exitCode() === self::TIMED_OUT) {
            throw DatasetCommandFailed::for('check volume', self::TIMED_OUT, $result->errorOutput());
        }

        return $result->successful();
    }

    /**
     * Replace every configured S3 credential value with a placeholder.
     */
    public function scrub(string $text): string
    {
        $secrets = array_filter(DatasetSource::fromConfig()->secrets(), fn (string $secret): bool => $secret !== '');

        return str_replace($secrets, '[redacted]', $text);
    }

    private function pool(): string
    {
        return (string) config('yak.sandbox.incus_pool', 'default');
    }

    /**
     * @param  list<string>  $command
     */
    private function run(string $operation, array $command, ?string $tolerate = null, int $timeout = self::TIMEOUT): void
    {
        $result = $this->process($command, $timeout);

        if ($result->successful()) {
            return;
        }

        if ($tolerate !== null && str_contains($result->errorOutput(), $tolerate)) {
            return;
        }

        throw DatasetCommandFailed::for($operation, (int) $result->exitCode(), $this->scrub($result->errorOutput()));
    }

    /**
     * Runs a command with closed stdin. A timeout comes back as a failed result with exit code 124.
     *
     * @param  list<string>  $command
     */
    private function process(array $command, int $timeout = self::TIMEOUT): ProcessResult
    {
        try {
            return Process::timeout($timeout)->input('')->run($command);
        } catch (ProcessTimedOutException) {
            return Process::result('', 'The command timed out.', self::TIMED_OUT);
        }
    }
}
