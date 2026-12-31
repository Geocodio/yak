<?php

use App\Channels\GitHub\AppService;
use App\Enums\TaskMode;
use App\Jobs\Deployments\RebuildRepositoryDeploymentsJob;
use App\Jobs\RefreshRemoteReadJob;
use App\Jobs\Repositories\ReviewOpenPullRequestsJob;
use App\Jobs\ResearchYakJob;
use App\Models\ActionRun;
use App\Models\Repository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Remote\RemoteAudience;
use App\Services\Remote\RemoteRead;
use App\Services\Repositories\RepositoryRemoteReads;
use App\Services\RepositoryConfig;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    $this->actingAs(User::factory()->admin()->create());
});

/** Lists these open pull requests of acme/planner on GitHub, then runs the queued check of them. */
function repositorySettingsCheckOpenPulls(array|Throwable $pulls): ActionRun
{
    $github = test()->mock(AppService::class);
    $github->shouldReceive('appBotLogin')->andReturn('yak-bot[bot]');
    $listing = $github->shouldReceive('listOpenPullRequests');
    $pulls instanceof Throwable ? $listing->andThrow($pulls) : $listing->andReturn(array_map(fn (array $pull): array => [
        'number' => $pull['number'],
        'html_url' => "u{$pull['number']}",
        'title' => '',
        'body' => '',
        'draft' => $pull['draft'] ?? false,
        'user' => ['login' => $pull['author'] ?? 'maria', 'id' => TEST_GITHUB_PERSON_ID],
        'head' => ['ref' => 'h', 'sha' => "s{$pull['number']}", 'repo' => ['full_name' => 'acme/planner']],
        'base' => ['ref' => 'main', 'sha' => 'b'],
    ], $pulls));
    runPushedJobs(ReviewOpenPullRequestsJob::class);

    return ActionRun::where('kind', 'review-open-prs')->sole();
}

it('turns a repository off and on again', function () {
    $repository = Repository::factory()->create(['is_active' => true]);

    $this->from('/origin')->post(route('repos.toggle-active', $repository))->assertRedirect('/origin')->assertSessionHas('success', 'Repository deactivated.');
    expect($repository->fresh()->is_active)->toBeFalse();

    $this->post(route('repos.toggle-active', $repository))->assertSessionHas('success', 'Repository activated.');
    expect($repository->fresh()->is_active)->toBeTrue();
});

it('runs setup again and lands on the new run', function () {
    $repository = Repository::factory()->create();

    $response = $this->post(route('repos.rerun-setup', $repository));

    $task = YakTask::where('repo', $repository->slug)->where('mode', TaskMode::Setup)->sole();
    $response->assertRedirect(route('repos.runs.show', [$repository, $task]))->assertSessionHas('success', 'Setup task dispatched.');
    expect($repository->fresh()->setup_task_id)->toBe($task->id);
});

it('queues research for the concerns file and lands on the run', function () {
    $repository = Repository::factory()->create();

    $response = $this->post(route('repos.concerns.draft', $repository));

    $task = YakTask::where('mode', TaskMode::Research)->sole();
    expect($task->source)->toBe('dashboard');
    Queue::assertPushed(ResearchYakJob::class, fn (ResearchYakJob $job): bool => $job->task->is($task));
    $response->assertRedirect(route('repos.runs.show', [$repository, $task]))
        ->assertSessionHas('success', 'Concerns research queued. If it finishes and .yak/ can be read, Yak opens a PR with .yak/risk-profile.yml.');
});

it('does no research on an inactive repository', function () {
    $repository = Repository::factory()->inactive()->create();

    $this->post(route('repos.concerns.draft', $repository))->assertStatus(422);

    expect(YakTask::count())->toBe(0);
});

it('sends the old risk profile page to approvals', function () {
    $repository = Repository::factory()->create();

    $this->get(route('repos.risk-profile.show', $repository))->assertRedirect(route('repos.approvals.show', $repository));
});

it('queues one check of the open pull requests for two clicks', function () {
    $repository = Repository::factory()->create();

    $this->from('/origin')->post(route('repos.review-open-prs', $repository))->assertRedirect('/origin');
    $this->post(route('repos.review-open-prs', $repository));

    Queue::assertPushed(ReviewOpenPullRequestsJob::class, 1);
    expect(ActionRun::where('kind', 'review-open-prs')->value('status'))->toBe('pending');
});

it('says what happened to the open pull requests', function (array $pulls, array $alreadyReviewing, string $message, bool $hasLink) {
    linkGitHubPerson();
    config(['yak.channels.github.installation_id' => 12345, 'yak.pr_review.self_review_enabled' => false]);
    $repository = Repository::factory()->create(['slug' => 'acme/planner', 'github_full_name' => 'Acme/planner']);
    foreach ($alreadyReviewing as $number) {
        YakTask::factory()->create(['mode' => TaskMode::Review, 'external_id' => "u{$number}", 'status' => 'pending', 'context' => json_encode(['head_sha' => "s{$number}"])]);
    }
    $this->post(route('repos.review-open-prs', $repository));

    $run = repositorySettingsCheckOpenPulls($pulls);

    expect($run->status)->toBe('done')
        ->and($run->result['message'])->toBe($message)
        ->and($run->result['link'])->toBe($hasLink ? ['label' => 'See checks in progress', 'href' => route('pr-reviews', ['repo' => 'acme/planner'])] : null)
        ->and(YakTask::where('mode', TaskMode::Review)->count())->toBe(count($alreadyReviewing) + ($run->result['queued'] ?? 0));
})->with([
    'only already reviewing' => [[['number' => 1]], [1], '1 open PR is already being checked. Nothing new to queue.', true],
    'several already reviewing' => [[['number' => 1], ['number' => 2]], [1, 2], '2 open PRs are already being checked. Nothing new to queue.', true],
    'queued and already reviewing' => [[['number' => 1], ['number' => 2], ['number' => 3], ['number' => 4]], [4], 'Queued checks for 3 open PRs. 1 more is already being checked.', true],
    'queued only' => [[['number' => 1], ['number' => 2], ['number' => 3]], [], 'Queued checks for 3 open PRs.', true],
    'one queued' => [[['number' => 1]], [], 'Queued a check for 1 open PR.', true],
    'nothing reviewable' => [[['number' => 1, 'draft' => true], ['number' => 2, 'author' => 'yak-bot[bot]']], [], 'No PRs to check. 2 open PRs are drafts, forks or opened by Yak.', false],
    'no open pull requests' => [[], [], 'Acme/planner has no open pull requests.', false],
]);

it('fails the check when GitHub cannot list the pull requests', function () {
    Exceptions::fake();
    $this->post(route('repos.review-open-prs', Repository::factory()->create()));

    $run = repositorySettingsCheckOpenPulls(new RuntimeException('boom'));

    expect($run->status)->toBe('failed')->and($run->message)->toBe('Could not list open pull requests on GitHub. Try again.');
});

it('queues the rebuild of the deployments', function () {
    $repository = Repository::factory()->create();

    $this->from('/origin')->post(route('repos.rebuild-deployments', $repository))->assertRedirect('/origin');

    Queue::assertPushed(RebuildRepositoryDeploymentsJob::class, fn (RebuildRepositoryDeploymentsJob $job): bool => $job->repositoryId === $repository->id);
});

it('deletes a repository only when it has no tasks', function () {
    $kept = Repository::factory()->create(['slug' => 'has-tasks']);
    YakTask::factory()->create(['repo' => 'has-tasks']);
    $gone = Repository::factory()->create(['slug' => 'no-tasks']);

    $this->delete(route('repos.destroy', $kept))->assertRedirect()->assertSessionHas('error', 'Cannot delete a repository with tasks.');
    $this->delete(route('repos.destroy', $gone))->assertRedirect(route('repos'));

    expect(Repository::whereIn('slug', ['has-tasks', 'no-tasks'])->pluck('slug')->all())->toBe(['has-tasks']);
});

it('reads .yak/ again while the page keeps showing the old config', function () {
    $repository = Repository::factory()->create();
    Cache::put(RepositoryConfig::headCacheKey($repository), str_repeat('1', 40));
    $key = RepositoryRemoteReads::key($repository, 'yak-config');
    RemoteRead::put($key, ['state' => 'read']);

    $this->post(route('repos.config.refresh', $repository))->assertRedirect()->assertSessionHas('success', 'Yak will read .yak/ again.');

    expect(Cache::has(RepositoryConfig::headCacheKey($repository)))->toBeFalse()
        ->and(RemoteRead::read($key, 60, static fn () => [], RemoteAudience::forRepository($repository))['state'])->toBe('refreshing');
    Queue::assertPushed(RefreshRemoteReadJob::class);
});
