<?php

namespace Tests\Support;

use App\DataTransferObjects\SandboxReference;
use App\Models\Repository;
use App\Models\YakTask;
use App\Services\IncusSandboxManager;
use App\Services\Threads\SandboxAddress;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Process;

/**
 * Fake sandbox manager for testing.
 *
 * Returns predictable container names and no-ops all Incus operations
 * while allowing Process::fake() to handle any commands that run.
 */
class FakeSandboxManager extends IncusSandboxManager
{
    /** @var array<int, string> */
    public array $createdContainers = [];

    /** @var array<int, string> */
    public array $destroyedContainers = [];

    /** @var array<int, string> */
    public array $snapshots = [];

    /** @var array<int, string> */
    public array $promotedTemplates = [];

    /** @var array<int, string> */
    public array $invalidatedTemplates = [];

    /** @var list<string> */
    public array $destroyedTemplates = [];

    /**
     * Every command passed to run(), in order, so tests can assert on the
     * git plumbing a job drives inside the sandbox.
     *
     * @var array<int, string>
     */
    public array $commands = [];

    /** @var array<string, array<string, string>> Environment passed with each command, keyed by command. */
    public array $environments = [];

    /**
     * Substring => [error output, exit code, failures left (null: every time)], for commands that should come back non-zero.
     *
     * @var array<string, array{0: string, 1: int, 2: int|null}>
     */
    private array $failingCommands = [];

    private bool $hasSnapshotResult = false;

    /**
     * Value returned when the sandbox runs
     * `git rev-list --count origin/<default>..HEAD`. Default 1 keeps
     * pre-existing tests on the "has commits" happy path; set to 0 to
     * exercise the answered-fix safety net.
     */
    private int $commitCount = 1;

    /**
     * Value returned for `git rev-list --count origin/<branch>...HEAD`, the
     * check for a retry that left its branch unchanged. Null falls back to
     * the commit count.
     */
    private ?int $branchDiffCount = null;

    public string $containerIp = '10.0.0.7';

    public function setHasSnapshot(bool $value): self
    {
        $this->hasSnapshotResult = $value;

        return $this;
    }

    private ?string $headSha = null;

    public function setHeadSha(string $sha): self
    {
        $this->headSha = $sha;

        return $this;
    }

    public function setBranchDiffCount(int $count): self
    {
        $this->branchDiffCount = $count;

        return $this;
    }

    public function setCommitCount(int $count): self
    {
        $this->commitCount = $count;

        return $this;
    }

    /**
     * Make any run() whose command contains $substring exit non-zero.
     */
    public function failCommand(string $substring, string $errorOutput = 'command failed', int $exitCode = 1, ?int $times = null): self
    {
        $this->failingCommands[$substring] = [$errorOutput, $exitCode, $times];

        return $this;
    }

    /**
     * @return array<int, string>
     */
    public function commandsMatching(string $substring): array
    {
        return array_values(array_filter(
            $this->commands,
            fn (string $command): bool => str_contains($command, $substring),
        ));
    }

    public function create(YakTask $task, Repository $repository, ?bool $isLimited = null, string $server = SandboxReference::LOCAL, ?string $source = null): string
    {
        $name = $this->containerName($task);
        $this->createdContainers[] = $name;

        return $name;
    }

    public function run(string $containerName, string $command, ?int $timeout = null, bool $asRoot = false, ?string $input = null, ?callable $output = null, array $env = []): ProcessResult
    {
        $this->commands[] = $command;
        $this->environments[$command] = $env;

        foreach ($this->failingCommands as $substring => [$errorOutput, $exitCode, $times]) {
            if (str_contains($command, $substring) && $times !== 0) {
                if ($times !== null) {
                    $this->failingCommands[$substring][2] = $times - 1;
                }

                return Process::result('', $errorOutput, $exitCode);
            }
        }

        if ($command === SandboxAddress::command()) {
            return Process::result("4: eth0    inet {$this->containerIp}/24 brd 10.100.0.255 scope global eth0");
        }

        if ($this->branchDiffCount !== null && str_contains($command, '...HEAD')) {
            return Process::result((string) $this->branchDiffCount);
        }

        if (str_contains($command, 'git rev-list --count origin/')) {
            return Process::result((string) $this->commitCount);
        }

        if ($this->headSha !== null && str_ends_with($command, 'git rev-parse HEAD')) {
            return Process::result($this->headSha);
        }

        return Process::result('');
    }

    /**
     * @return array{resource, array<int, resource>}
     */
    public function streamExec(string $containerName, string $command, bool $asRoot = false): array
    {
        // Create a pair of pipes that the test can use
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = proc_open('echo ""', $descriptors, $pipes);

        return [$process, $pipes];
    }

    public function pullFile(string $containerName, string $remotePath, string $localPath): void
    {
        // No-op in tests
    }

    public function pullDirectory(string $containerName, string $remotePath, string $localPath): void
    {
        // No-op in tests
    }

    public function pushFile(string $containerName, string $localPath, string $remotePath): void
    {
        // No-op in tests
    }

    public function fileExists(string $containerName, string $path): bool
    {
        return false;
    }

    public function snapshot(string $containerName, string $snapshotName): void
    {
        $this->snapshots[] = "{$containerName}/{$snapshotName}";
    }

    public function promoteToTemplate(string $containerName, Repository $repository): string
    {
        $templateName = $this->templateName($repository);
        $this->promotedTemplates[] = $templateName;

        return "{$templateName}/ready";
    }

    public function containerExists(string $containerName): bool
    {
        return in_array($containerName, $this->createdContainers, true)
            && ! in_array($containerName, $this->destroyedContainers, true);
    }

    public function destroy(string $containerName): void
    {
        $this->destroyedContainers[] = $containerName;
    }

    public function destroyTemplate(Repository $repository): void
    {
        $this->destroyedTemplates[] = $this->templateName($repository);
    }

    public function invalidateTemplate(Repository $repository): void
    {
        $this->invalidatedTemplates[] = $this->templateName($repository);

        $repository->update([
            'sandbox_snapshot' => null,
            'sandbox_base_version' => null,
            'sandbox_built_limited' => null,
            'setup_status' => 'pending',
        ]);
    }

    public function hasSnapshot(Repository $repository): bool
    {
        return $this->hasSnapshotResult;
    }

    public function cleanupStale(): int
    {
        return 0;
    }
}
