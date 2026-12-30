<?php

use App\Channels\GitHub\AppService;
use App\Jobs\Threads\FixMergeConflictsJob;
use App\Jobs\Threads\MergePullRequestJob;
use App\Jobs\Threads\OpenRepositoryPullRequestJob;
use App\Jobs\Threads\RetryRepositoryCiJob;
use App\Models\Repository;
use App\Services\Remote\ActionRuns;
use App\Services\Remote\RemoteRead;
use App\Services\Repositories\RepositoryRemoteReads;
use App\Services\Threads\PullRequests\RepositoryCiRetry;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/merging_helpers.php';

/** A repository with `main` as its default branch and the required checks `tests` and `lint` in the cache. */
function prMenuRepository(): void
{
    $repository = Repository::factory()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api', 'default_branch' => 'main']);
    RemoteRead::put(RepositoryRemoteReads::key($repository, 'required-checks'), ['present' => true, 'names' => ['tests', 'lint']]);
}

/**
 * @param  array<string, string>  $states  check name => state
 * @return list<array{name: string, state: string}>
 */
function menuChecks(array $states = ['tests' => 'passing', 'coverage' => 'failing']): array
{
    return array_map(fn (string $name, string $state): array => ['name' => $name, 'state' => $state], array_keys($states), array_values($states));
}

beforeEach(function () {
    Http::preventStrayRequests();
    Queue::fake();
    config()->set('yak.channels.github.installation_id', 99);
});

it('shows the menu from stored facts without a call to GitHub, and who started each run', function () {
    prMenuRepository();
    [$owner, $thread, $row] = prMergeWorld(['ci_checks' => menuChecks(['tests' => 'passing', 'lint' => 'passing', 'coverage' => 'failing']), 'pull_request_mergeable_state' => 'unstable', 'ci_status' => 'failing', 'base_has_required_checks' => true, 'pull_request_author_login' => 'amorgan']);
    $owner->forceFill(['last_merge_method' => 'rebase'])->save();
    ActionRuns::start($thread, MergePullRequestJob::kindFor($row->id), $owner)->succeed(['outcome' => 'merged']);
    $url = route('threads.pull-requests.show', $thread);

    $response = $this->actingAs($owner)->getJson($url)->assertOk()
        ->assertJsonPath('hasGitHubToken', true)
        ->assertJsonPath('pullRequests.0.requiredChecks', ['passed' => 2, 'total' => 2])
        ->assertJsonPath('pullRequests.0.optionalFailures', ['coverage'])
        ->assertJsonPath('pullRequests.0.merge.isMergeable', true)
        ->assertJsonPath('pullRequests.0.merge.defaultMethod', 'squash')
        ->assertJsonPath('pullRequests.0.merge.position', 1)
        ->assertJsonPath('pullRequests.0.merge.methods.2.isAllowed', false)
        ->assertJsonPath('pullRequests.0.approval.canMarkReviewed', true)
        ->assertJsonPath('pullRequests.0.actionRuns.merge.startedBy', ['name' => $owner->name, 'isYou' => true])
        ->assertJsonPath('state', 'ready');
    expect($response->json('connectGitHubUrl'))->toContain('return=%2Fthreads%2F');

    foreach ([null, []] as $checks) {
        $row->update(['ci_checks' => $checks, 'ci_status' => 'passing', 'pull_request_mergeable_state' => 'clean']);

        $this->actingAs(prMergePerson())->getJson($url)->assertOk()
            ->assertJsonPath('pullRequests.0.requiredChecks', null)
            ->assertJsonPath('pullRequests.0.ci.status', 'passing')
            ->assertJsonPath('pullRequests.0.actionRuns.merge.startedBy', ['name' => $owner->name, 'isYou' => false]);
    }
});

it('starts a CI fix only when a check fails that the base branch requires', function (string $base, array $required, bool $startsFix) {
    Repository::factory()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api', 'default_branch' => 'main']);
    $github = $this->mock(AppService::class);
    $github->shouldReceive('getPullRequest')->andReturn(['base' => ['ref' => $base]]);
    $github->shouldReceive('requiredStatusChecks')->andReturn($required);
    [, , $row] = prMergeWorld(['role' => 'changes', 'sandbox_path' => '/workspace/api', 'ci_checks' => menuChecks()]);

    app(RepositoryCiRetry::class)->handleResult($row, false, 'boom', 'abc');

    expect(Queue::pushed(RetryRepositoryCiJob::class)->count())->toBe($startsFix ? 1 : 0)
        ->and($row->refresh()->ci_status)->toBe($startsFix ? 'failing' : 'passing');
})->with([
    'an optional check fails' => ['main', ['present' => true, 'names' => ['tests']], false],
    'a required check fails' => ['main', ['present' => true, 'names' => ['tests', 'coverage']], true],
    'required checks unknown' => ['main', ['present' => true, 'names' => []], true],
    'a required check reported as a commit status' => ['main', ['present' => true, 'names' => ['tests', 'ci/legacy-status']], true],
    'no required checks' => ['main', ['present' => false, 'names' => []], true],
    'a pull request into another branch' => ['release/1', ['present' => true, 'names' => ['tests']], true],
]);

it('opens the pull request when only optional checks fail on a row without one', function () {
    Repository::factory()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api']);
    $this->mock(AppService::class)->shouldReceive('requiredStatusChecks')->andReturn(['present' => true, 'names' => ['tests']]);
    [, , $row] = prMergeWorld(['role' => 'changes', 'pull_request_number' => null, 'pull_request_url' => null, 'ci_checks' => menuChecks()]);

    app(RepositoryCiRetry::class)->handleResult($row, false, 'boom', 'abc');

    Queue::assertPushed(OpenRepositoryPullRequestJob::class);
    Queue::assertNotPushed(RetryRepositoryCiJob::class);
    expect($row->refresh()->ci_status)->toBe('passing');
});

it('asks Yak to fix merge conflicts, not the checks', function () {
    [$owner, $thread, $row] = prMergeWorld(['pull_request_mergeable_state' => 'dirty', 'ci_status' => 'passing', 'role' => 'changes']);

    $this->actingAs($owner)->postJson(route('threads.pull-requests.fix', ['thread' => $thread, 'repository' => $row->id]))->assertStatus(202);

    Queue::assertPushed(FixMergeConflictsJob::class, 1);
    Queue::assertNotPushed(RetryRepositoryCiJob::class);
});
