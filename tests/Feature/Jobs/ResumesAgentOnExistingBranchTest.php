<?php

use App\Jobs\Concerns\ResumesAgentOnExistingBranch;
use App\Models\Repository;
use App\Models\YakTask;
use App\Services\IncusSandboxManager;
use Illuminate\Support\Sleep;
use Tests\Support\FakeSandboxManager;

function infraPrepareBranch(IncusSandboxManager $sandbox): void
{
    $job = new class(YakTask::factory()->make())
    {
        use ResumesAgentOnExistingBranch;

        public function __construct(private readonly YakTask $task) {}

        public function prepare(IncusSandboxManager $sandbox, Repository $repository): void
        {
            $this->prepareExistingBranch($sandbox, 'container', $repository, 'yak/eng-1603');
        }
    };

    $job->prepare($sandbox, Repository::factory()->make(['default_branch' => 'main']));
}

it('checks out the remote branch, or creates it from the default branch when it was never pushed', function (int $lookupExitCode, int $created, int $checkedOut) {
    $sandbox = new FakeSandboxManager;
    if ($lookupExitCode !== 0) {
        $sandbox->failCommand('git ls-remote', exitCode: $lookupExitCode);
    }

    infraPrepareBranch($sandbox);

    expect($sandbox->commandsMatching('git checkout -b yak/eng-1603 origin/main'))->toHaveCount($created)
        ->and($sandbox->commandsMatching('git checkout -b'))->toHaveCount($created)
        ->and($sandbox->commandsMatching('git checkout yak/eng-1603'))->toHaveCount($checkedOut);
})->with([
    'on the remote' => [0, 0, 1],
    'not on the remote' => [2, 1, 0],
]);

it('looks the branch up again after a network blip', function () {
    $sandbox = (new FakeSandboxManager)->failCommand('git ls-remote', "fatal: unable to access 'https://github.com/acme/app.git/': Could not resolve host: github.com", 128, times: 2);

    infraPrepareBranch($sandbox);

    expect($sandbox->commandsMatching('git ls-remote'))->toHaveCount(3)
        ->and($sandbox->commandsMatching('git checkout yak/eng-1603'))->toHaveCount(1);
    Sleep::assertSleptTimes(2);
});

it('creates no branch when the lookup fails, and retries only network errors', function (string $error, int $lookups) {
    $sandbox = (new FakeSandboxManager)->failCommand('git ls-remote', $error, 128);

    expect(fn () => infraPrepareBranch($sandbox))->toThrow(RuntimeException::class, "branch 'yak/eng-1603' exists on the remote: {$error}")
        ->and($sandbox->commandsMatching('git ls-remote'))->toHaveCount($lookups)
        ->and($sandbox->commandsMatching('git checkout'))->toBe([]);
    Sleep::assertSleptTimes($lookups - 1);
})->with([
    'the network stays down' => ['fatal: Could not resolve host: github.com', 3],
    'another failure' => ['fatal: repository is corrupt', 1],
]);
