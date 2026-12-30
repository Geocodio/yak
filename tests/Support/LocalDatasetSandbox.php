<?php

namespace Tests\Support;

use App\DataTransferObjects\DatasetUnitState;
use App\Models\Dataset;
use App\Models\Repository;
use App\Services\Datasets\DatasetConfig;
use App\Services\Datasets\DatasetSandbox;
use App\Services\Datasets\DatasetSecrets;
use App\Services\Datasets\DatasetVolumes;
use App\Services\IncusSandboxManager;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process as ProcessFacade;
use Symfony\Component\Process\Process;

/**
 * A data sandbox that runs the real download command on this machine, for tests that follow a whole
 * update. It keeps everything of `DatasetSandbox` except what needs Incus, systemd or GNU tools:
 *
 * - `create()` makes a temporary folder in place of the container and the volume, and copies the script
 *   under test to `.yak/data.sh` in a workspace folder, as the checkout of the repository would.
 * - `start()` writes the command to a file and runs it with bash, as the unit does: the workspace is the
 *   working directory, `YAK_DATA_DIR` and `YAK_DATA_VERSIONS` are in its environment, and its output goes
 *   to a log. It does not use a login shell and does not read the environment from a root-only file.
 * - `state()` and `outputTail()` read that process and log instead of systemd and the log file.
 * - `fingerprint()` hashes the same records as the real one (path, size and modification time of every file
 *   that is not a folder, sorted bytewise), with perl in place of GNU find. The time is a double, so it is
 *   exact to about a microsecond where the real one has nanoseconds.
 * - `stop()` does nothing and `remove()` ends the process and deletes the workspace; the volume stays.
 *
 * Where it is easier than the real sandbox: the command has no time limit (TimedOut never happens), it
 * runs as the user of the test, there is no template and no checkout of the repository, no login is in its
 * environment, the volume has no size cap, and a snapshot is a plain copy.
 *
 * Snapshots still go through `DatasetVolumes`: `answer()` is the Process fake that stands in for Incus. It
 * makes a snapshot as a copy of the volume folder that keeps modes and times.
 */
class LocalDatasetSandbox extends DatasetSandbox
{
    private const PERL_RECORDS = <<<'PERL'
        use File::Find; use Time::HiRes qw(lstat);
        my $root = shift;
        find({ no_chdir => 1, wanted => sub {
            return if $_ eq $root;
            my @stat = lstat($_) or return;
            return if -d _;
            printf("%s\t%d\t%.9f\0", substr($_, length($root) + 1), $stat[7], $stat[9]);
        } }, $root);
        PERL;

    /** How long a test waits for the command; a wait that takes longer fails with a message. */
    public const WAIT_SECONDS = 30;

    private string $root;

    private ?Process $process = null;

    public function __construct(private readonly string $script)
    {
        parent::__construct(app(DatasetVolumes::class), app(IncusSandboxManager::class));

        $this->root = (string) realpath(sys_get_temp_dir()) . '/yak-dataset-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/volume', 0755, true);
    }

    public function volumePath(): string
    {
        return $this->root . '/volume';
    }

    public function snapshotPath(string $name): string
    {
        return $this->root . '/snapshots/' . $name;
    }

    public function workspacePath(): string
    {
        return $this->root . '/workspace';
    }

    /** The command's output so far. */
    public function output(): string
    {
        return (string) @file_get_contents($this->root . '/run/log');
    }

    /** A folder for the files the command reads. */
    public function sourcePath(): string
    {
        return $this->root . '/source';
    }

    public function create(Dataset $dataset, Repository $repository, DatasetConfig $config): ?string
    {
        $this->remove($this->name($dataset));
        mkdir($this->root . '/workspace/.yak', 0755, true);
        copy($this->script, $this->root . '/workspace/.yak/data.sh');
        chmod($this->root . '/workspace/.yak/data.sh', 0755);

        return $config->isCommand() ? str_repeat('a', 40) : null;
    }

    public function start(Dataset $dataset, DatasetConfig $config, DatasetSecrets $secrets, array $versions): void
    {
        if ($this->process !== null) {
            return;
        }

        is_dir($this->root . '/run') || mkdir($this->root . '/run', 0755, true);
        file_put_contents($this->root . '/run/command', (string) $config->command);

        $this->process = Process::fromShellCommandline('bash "$COMMAND_FILE" >> "$LOG_FILE" 2>&1', $this->root . '/workspace', [
            'COMMAND_FILE' => $this->root . '/run/command',
            'LOG_FILE' => $this->root . '/run/log',
            'YAK_DATA_DIR' => $this->volumePath(),
            'YAK_DATA_VERSIONS' => implode(' ', $versions),
        ]);
        $this->process->setTimeout(self::WAIT_SECONDS * 4);
        $this->process->start();
    }

    public function state(string $sandbox): DatasetUnitState
    {
        return match (true) {
            $this->process === null => DatasetUnitState::Lost,
            $this->process->isRunning() => DatasetUnitState::Running,
            $this->process->isSuccessful() => DatasetUnitState::Succeeded,
            default => DatasetUnitState::Failed,
        };
    }

    public function outputTail(string $sandbox, DatasetSecrets $secrets): string
    {
        $log = @file_get_contents($this->root . '/run/log');

        return $secrets->redact(substr((string) $log, -4000));
    }

    public function fingerprint(string $sandbox): ?string
    {
        $records = [];
        foreach ($this->records($this->volumePath()) as $path => $details) {
            $records[] = "{$path}\t{$details}\0";
        }

        return $records === [] ? null : hash('sha256', implode('', $records));
    }

    /**
     * Size and modification time (to the nanosecond) of every file under a folder that is not a
     * folder, by path, sorted bytewise: what the fingerprint hashes.
     *
     * @return array<string, string>
     */
    public function records(string $folder): array
    {
        $perl = new Process(['perl', '-e', self::PERL_RECORDS, $folder]);
        $perl->mustRun();

        $records = [];
        foreach (array_filter(explode("\0", $perl->getOutput()), fn (string $record): bool => $record !== '') as $record) {
            [$path, $details] = explode("\t", $record, 2);
            $records[$path] = $details;
        }
        ksort($records, SORT_STRING);

        return $records;
    }

    public function stop(string $sandbox): void {}

    public function remove(string $sandbox): void
    {
        $this->kill();
        $this->process = null;
        $this->deleteFolder($this->root . '/workspace');
        $this->deleteFolder($this->root . '/run');
    }

    /** Waits for the command to end, and fails the test after WAIT_SECONDS. */
    public function waitForExit(): void
    {
        $this->waitUntil(fn (): bool => $this->process === null || ! $this->process->isRunning(), 'the command to end');
    }

    /** Waits until the condition holds, and fails after WAIT_SECONDS. */
    public function waitUntil(callable $condition, string $what): void
    {
        $deadline = microtime(true) + self::WAIT_SECONDS;

        while (! $condition()) {
            if (microtime(true) > $deadline) {
                $this->kill();

                throw new \RuntimeException('Waited ' . self::WAIT_SECONDS . " seconds for {$what}.");
            }

            usleep(1000);
        }
    }

    /**
     * Kills the command without letting it clean up, as a killed container does, together with
     * everything it started.
     */
    public function kill(): void
    {
        if ($this->process === null || ! $this->process->isRunning()) {
            return;
        }

        $children = $this->descendants((int) $this->process->getPid());
        $this->process->signal(9);
        $this->process->wait();

        foreach ($children as $pid) {
            posix_kill($pid, 9);
        }
    }

    /** Ends the command and deletes every folder this sandbox made. */
    public function cleanUp(): void
    {
        $this->kill();
        $this->deleteFolder($this->root);
    }

    /** The Process fake for the Incus calls of an update: snapshots are copies of the volume folder. */
    public function answer(PendingProcess $process): ProcessResult
    {
        $command = implode(' ', (array) $process->command);

        if (! preg_match('/snapshot (create|delete) \S+ \S+ (\S+)$/', $command, $match)) {
            return match (true) {
                str_contains($command, 'query') => ProcessFacade::result('{"usage":{"total":0,"used":4096}}'),
                str_contains($command, 'storage info') => ProcessFacade::result('space used: ' . 100 * 1024 ** 3 . "\ntotal space: " . 1000 * 1024 ** 3 . "\n"),
                default => ProcessFacade::result(),
            };
        }

        $snapshot = $this->snapshotPath($match[2]);

        if ($match[1] === 'create') {
            if (is_dir($snapshot)) {
                return ProcessFacade::result('', "Error: Snapshot \"{$match[2]}\" already in use", 1);
            }

            is_dir(dirname($snapshot)) || mkdir(dirname($snapshot), 0755, true);
            (new Process(['cp', '-Rp', $this->volumePath(), $snapshot]))->mustRun();

            return ProcessFacade::result();
        }

        if (! is_dir($snapshot)) {
            return ProcessFacade::result('', 'Error: Storage pool volume not found', 1);
        }

        $this->deleteFolder($snapshot);

        return ProcessFacade::result();
    }

    /** @return list<int> */
    private function descendants(int $pid): array
    {
        $pgrep = new Process(['pgrep', '-P', (string) $pid]);
        $pgrep->run();
        $children = array_map('intval', array_filter(explode("\n", $pgrep->getOutput())));

        return array_merge($children, ...array_map(fn (int $child): array => $this->descendants($child), $children));
    }

    private function deleteFolder(string $folder): void
    {
        if (is_dir($folder)) {
            (new Process(['rm', '-rf', $folder]))->mustRun();
        }
    }
}
