<?php

use App\GitOperations;
use App\Services\IncusSandboxManager;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Process\FakeProcessResult;

function fakeSandboxReturningPorcelain(string $stdout, int $exit = 0): IncusSandboxManager
{
    return new class($stdout, $exit) extends IncusSandboxManager
    {
        public string $lastCommand = '';

        public function __construct(private string $stdout, private int $exit) {}

        public function run(string $containerName, string $command, ?int $timeout = null, bool $asRoot = false, ?string $input = null, ?callable $output = null, array $env = []): ProcessResult
        {
            $this->lastCommand = $command;

            return new FakeProcessResult(output: $this->stdout, exitCode: $this->exit);
        }
    };
}

test('reads any line of git status as an uncommitted change', function (string $porcelain, bool $isDirty) {
    $sandbox = fakeSandboxReturningPorcelain($porcelain);

    expect(GitOperations::hasUncommittedChanges($sandbox, 'task-1', '/workspace'))->toBe($isDirty)
        ->and($sandbox->lastCommand)->toContain('git status --porcelain');
})->with([
    'clean' => ['', false],
    'modifications' => [" M app/Foo.php\n?? new-file.txt\n", true],
    'only untracked files' => ["?? unstaged.txt\n", true],
]);

test('throws when the git command exits non-zero', function () {
    $sandbox = fakeSandboxReturningPorcelain('fatal: not a git repository', exit: 128);

    expect(fn () => GitOperations::hasUncommittedChanges($sandbox, 'task-1', '/workspace'))
        ->toThrow(RuntimeException::class, 'hasUncommittedChanges failed');
});
