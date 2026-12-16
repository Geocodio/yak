<?php

use App\Channels\GitHub\AppService as GitHubAppService;
use App\Enums\TaskMode;
use App\Jobs\Deployments\RebuildRepositoryDeploymentsJob;
use App\Jobs\Repositories\ReviewOpenPullRequestsJob;
use App\Models\ActionRun;
use App\Models\Repository;
use App\Models\User;
use App\Models\YakTask;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    linkGitHubPerson();

    config()->set('yak.channels.github.installation_id', 12345);
    config()->set('yak.channels.github.app_bot_login', 'yak-bot[bot]');
    config()->set('yak.pr_review.self_review_enabled', false);
    $this->actingAs(User::factory()->create(['is_admin' => true]));
});

test('toggle active deactivates an active repository', function () {
    $repo = Repository::factory()->create(['is_active' => true]);

    $this->from('/origin')->post(route('repos.toggle-active', $repo))->assertRedirect('/origin');

    expect($repo->refresh()->is_active)->toBeFalse();
});

test('toggle active activates an inactive repository', function () {
    $repo = Repository::factory()->inactive()->create();

    $this->from('/origin')->post(route('repos.toggle-active', $repo))->assertRedirect('/origin');

    expect($repo->refresh()->is_active)->toBeTrue();
});

test('rerun setup dispatches a new setup task', function () {
    Queue::fake();
    $repo = Repository::factory()->create(['slug' => 'rerun-test']);

    $this->post(route('repos.rerun-setup', $repo))->assertRedirect();

    expect($repo->refresh()->setup_task_id)->not->toBeNull();
    expect(YakTask::where('repo', 'rerun-test')->where('mode', TaskMode::Setup)->exists())->toBeTrue();
});

test('rerun setup redirects to the new task', function () {
    Queue::fake();
    $repo = Repository::factory()->create(['slug' => 'redirect-test']);

    $this->post(route('repos.rerun-setup', $repo))
        ->assertRedirect(route('repos.runs.show', [$repo, YakTask::where('repo', 'redirect-test')->first()]));
});

test('review open prs answers at once and queues the job without calling GitHub', function () {
    Queue::fake();
    Http::preventStrayRequests();
    $repo = Repository::factory()->create(['slug' => 'acme/api']);

    $this->from('/origin')->post(route('repos.review-open-prs', $repo))->assertRedirect('/origin');
    $this->post(route('repos.review-open-prs', $repo));

    Queue::assertPushed(ReviewOpenPullRequestsJob::class, 1);
    Http::assertNothingSent();
    expect(ActionRun::where('kind', 'review-open-prs')->value('status'))->toBe('pending');
});

test('review open prs enqueues retroactive review tasks', function () {
    Bus::fake()->except(ReviewOpenPullRequestsJob::class);
    $repo = Repository::factory()->create(['slug' => 'acme/api']);

    $github = mock(GitHubAppService::class);
    $github->shouldReceive('appBotLogin')->andReturn('yak-bot[bot]');
    $github->shouldReceive('listOpenPullRequests')->andReturn([
        ['number' => 1, 'html_url' => 'u1', 'title' => '', 'body' => '', 'draft' => false, 'user' => ['login' => 'maria', 'id' => TEST_GITHUB_PERSON_ID], 'head' => ['ref' => 'h', 'sha' => 's1', 'repo' => ['full_name' => 'acme/api']], 'base' => ['ref' => 'main', 'sha' => 'b1']],
    ]);
    app()->instance(GitHubAppService::class, $github);

    $this->from('/origin')->post(route('repos.review-open-prs', $repo))->assertRedirect('/origin');

    expect(YakTask::where('mode', TaskMode::Review)->count())->toBe(1);
});

test('review open prs fails the run when GitHub cannot list the pull requests', function () {
    Bus::fake()->except(ReviewOpenPullRequestsJob::class);
    $repo = Repository::factory()->create(['slug' => 'acme/api']);
    $github = mock(GitHubAppService::class);
    $github->shouldReceive('appBotLogin')->andReturn('yak-bot[bot]');
    $github->shouldReceive('listOpenPullRequests')->andThrow(new RuntimeException('boom'));
    app()->instance(GitHubAppService::class, $github);
    Exceptions::fake();

    $this->post(route('repos.review-open-prs', $repo));

    $run = ActionRun::where('kind', 'review-open-prs')->firstOrFail();
    expect($run->status)->toBe('failed')->and($run->message)->toBe('Could not list open pull requests on GitHub. Try again.');
});

test('rebuild deployments dispatches the bulk rebuild job', function () {
    Bus::fake();
    $repo = Repository::factory()->create();

    $this->from('/origin')->post(route('repos.rebuild-deployments', $repo))->assertRedirect('/origin');

    Bus::assertDispatched(
        RebuildRepositoryDeploymentsJob::class,
        fn (RebuildRepositoryDeploymentsJob $job): bool => $job->repositoryId === $repo->id,
    );
});

function fakeOpenPulls(array $pulls): void
{
    $github = mock(GitHubAppService::class);
    $github->shouldReceive('appBotLogin')->andReturn('yak-bot[bot]');
    $github->shouldReceive('listOpenPullRequests')->andReturn(array_map(fn (array $pull): array => [
        'number' => $pull['number'],
        'html_url' => "u{$pull['number']}",
        'title' => '',
        'body' => '',
        'draft' => $pull['draft'] ?? false,
        'user' => ['login' => $pull['author'] ?? 'maria', 'id' => TEST_GITHUB_PERSON_ID],
        'head' => ['ref' => 'h', 'sha' => "s{$pull['number']}", 'repo' => ['full_name' => 'acme/planner']],
        'base' => ['ref' => 'main', 'sha' => 'b'],
    ], $pulls));
    app()->instance(GitHubAppService::class, $github);
}

function alreadyReviewing(int $number): void
{
    YakTask::factory()->create([
        'mode' => TaskMode::Review,
        'external_id' => "u{$number}",
        'status' => 'pending',
        'context' => json_encode(['head_sha' => "s{$number}"]),
    ]);
}

test('review open prs says what happened for each case', function (array $pulls, array $alreadyReviewing, string $message, bool $hasLink) {
    Bus::fake()->except(ReviewOpenPullRequestsJob::class);
    $repo = Repository::factory()->create(['slug' => 'acme/planner', 'github_full_name' => 'Acme/planner']);
    fakeOpenPulls($pulls);
    array_map(alreadyReviewing(...), $alreadyReviewing);

    $this->post(route('repos.review-open-prs', $repo));

    $run = ActionRun::where('kind', 'review-open-prs')->firstOrFail();
    expect($run->status)->toBe('done')
        ->and($run->result['message'])->toBe($message)
        ->and($run->result['link'])->toBe($hasLink ? ['label' => 'See reviews in progress', 'href' => route('pr-reviews', ['repo' => 'acme/planner'])] : null);
})->with([
    'only already reviewing' => [[['number' => 1]], [1], '1 open PR is already being reviewed. Nothing new to queue.', true],
    'several already reviewing' => [[['number' => 1], ['number' => 2]], [1, 2], '2 open PRs are already being reviewed. Nothing new to queue.', true],
    'queued and already reviewing' => [[['number' => 1], ['number' => 2], ['number' => 3], ['number' => 4]], [4], 'Queued reviews for 3 open PRs. 1 more is already being reviewed.', true],
    'queued only' => [[['number' => 1], ['number' => 2], ['number' => 3]], [], 'Queued reviews for 3 open PRs.', true],
    'one queued' => [[['number' => 1]], [], 'Queued a review for 1 open PR.', true],
    'nothing reviewable' => [[['number' => 1, 'draft' => true], ['number' => 2, 'author' => 'yak-bot[bot]']], [], 'No PRs to review. 2 open PRs are drafts, forks or opened by Yak.', false],
    'no open prs' => [[], [], 'Acme/planner has no open pull requests.', false],
]);
