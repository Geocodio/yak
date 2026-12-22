<?php

use App\Jobs\Concerns\ResumesAgentOnExistingBranch;
use App\Models\Repository;
use App\Models\YakTask;
use App\Services\IncusSandboxManager;
use Illuminate\Support\Sleep;
use Tests\Support\FakeSandboxManager;

function branchPreparer(): object
{
    return new class(YakTask::factory()->create())
    {
        use ResumesAgentOnExistingBranch;

        public function __construct(private readonly YakTask $task) {}

        public function prepare(IncusSandboxManager $sandbox, Repository $repository, string $branch): void
        {
            $this->prepareExistingBranch($sandbox, 'container', $repository, $branch);
        }
    };
}

it('creates the branch from the default branch when it is not on the remote', function () {
    $sandbox = (new FakeSandboxManager)->failCommand('git ls-remote', exitCode: 2);
    $repository = Repository::factory()->create(['default_branch' => 'main']);

    branchPreparer()->prepare($sandbox, $repository, 'yak/eng-1603');

    expect($sandbox->commandsMatching('git checkout -b yak/eng-1603 origin/main'))->toHaveCount(1);
});

it('checks out the existing remote branch', function () {
    $sandbox = new FakeSandboxManager;
    $repository = Repository::factory()->create(['default_branch' => 'main']);

    branchPreparer()->prepare($sandbox, $repository, 'yak/eng-1603');

    expect($sandbox->commandsMatching('git checkout yak/eng-1603'))->toHaveCount(1)
        ->and($sandbox->commandsMatching('git checkout -b'))->toBe([]);
});

it('fails without creating a branch when the remote lookup errors', function () {
    $sandbox = (new FakeSandboxManager)->failCommand('git ls-remote', 'network down', 128);
    $repository = Repository::factory()->create(['default_branch' => 'main']);

    expect(fn () => branchPreparer()->prepare($sandbox, $repository, 'yak/eng-1603'))->toThrow(RuntimeException::class, 'yak/eng-1603')
        ->and($sandbox->commandsMatching('git checkout -b'))->toBe([]);
});

it('looks the branch up again when the lookup hits a network blip', function () {
    Sleep::fake();
    $sandbox = (new FakeSandboxManager)->failCommand('git ls-remote', "fatal: unable to access 'https://github.com/acme/app.git/': Could not resolve host: github.com", 128, times: 2);
    $repository = Repository::factory()->create(['default_branch' => 'main']);

    branchPreparer()->prepare($sandbox, $repository, 'yak/eng-1603');

    expect($sandbox->commandsMatching('git ls-remote'))->toHaveCount(3)
        ->and($sandbox->commandsMatching('git checkout yak/eng-1603'))->toHaveCount(1);
    Sleep::assertSleptTimes(2);
});

it('gives up after three lookups that hit the network', function () {
    Sleep::fake();
    $sandbox = (new FakeSandboxManager)->failCommand('git ls-remote', 'fatal: Could not resolve host: github.com', 128);
    $repository = Repository::factory()->create(['default_branch' => 'main']);

    expect(fn () => branchPreparer()->prepare($sandbox, $repository, 'yak/eng-1603'))->toThrow(RuntimeException::class, 'Could not resolve host')
        ->and($sandbox->commandsMatching('git ls-remote'))->toHaveCount(3);
});

it('does not repeat a lookup that failed for another reason', function () {
    Sleep::fake();
    $sandbox = (new FakeSandboxManager)->failCommand('git ls-remote', 'network down', 128);
    $repository = Repository::factory()->create(['default_branch' => 'main']);

    expect(fn () => branchPreparer()->prepare($sandbox, $repository, 'yak/eng-1603'))->toThrow(RuntimeException::class)
        ->and($sandbox->commandsMatching('git ls-remote'))->toHaveCount(1);
    Sleep::assertNeverSlept();
});
