<?php

use App\Actions\ApplyPrReviewToOpenPulls;
use App\Channels\GitHub\AppService as GitHubAppService;
use App\Enums\TaskMode;
use App\Models\Repository;
use App\Models\YakTask;
use Illuminate\Support\Facades\Bus;

beforeEach(function () {
    linkGitHubPerson();

    config()->set('yak.channels.github.installation_id', 12345);
    config()->set('yak.channels.github.app_bot_login', 'yak-bot[bot]');
});

it('enqueues review tasks for each open non-draft non-Yak PR when self review is disabled', function () {
    Bus::fake();
    config()->set('yak.pr_review.self_review_enabled', false);

    $repo = Repository::factory()->create([
        'slug' => 'acme/api',
        'pr_review_enabled' => true,
        'is_active' => true,
    ]);

    $github = mock(GitHubAppService::class);
    $github->shouldReceive('appBotLogin')->andReturn('yak-bot[bot]');
    $github->shouldReceive('listOpenPullRequests')->andReturn([
        ['number' => 1, 'html_url' => 'u1', 'title' => '', 'body' => '', 'draft' => false, 'user' => ['login' => 'maria', 'id' => TEST_GITHUB_PERSON_ID], 'head' => ['ref' => 'h1', 'sha' => 's1', 'repo' => ['full_name' => 'acme/api']], 'base' => ['ref' => 'main', 'sha' => 'b1']],
        ['number' => 2, 'html_url' => 'u2', 'title' => '', 'body' => '', 'draft' => true, 'user' => ['login' => 'maria', 'id' => TEST_GITHUB_PERSON_ID], 'head' => ['ref' => 'h2', 'sha' => 's2', 'repo' => ['full_name' => 'acme/api']], 'base' => ['ref' => 'main', 'sha' => 'b2']],
        ['number' => 3, 'html_url' => 'u3', 'title' => '', 'body' => '', 'draft' => false, 'user' => ['login' => 'yak-bot[bot]'], 'head' => ['ref' => 'h3', 'sha' => 's3', 'repo' => ['full_name' => 'acme/api']], 'base' => ['ref' => 'main', 'sha' => 'b3']],
    ]);
    app()->instance(GitHubAppService::class, $github);

    $outcome = app(ApplyPrReviewToOpenPulls::class)($repo);

    expect(YakTask::where('mode', TaskMode::Review)->count())->toBe(1);
    expect($outcome)->toBe(['queued' => 1, 'alreadyReviewing' => 0, 'skipped' => 2, 'totalOpen' => 3]);
});

it('includes Yak-authored PRs when self review is enabled', function () {
    Bus::fake();

    $repo = Repository::factory()->create([
        'slug' => 'acme/api',
        'pr_review_enabled' => true,
        'is_active' => true,
    ]);

    $github = mock(GitHubAppService::class);
    $github->shouldReceive('listOpenPullRequests')->andReturn([
        ['number' => 1, 'html_url' => 'u1', 'title' => '', 'body' => '', 'draft' => false, 'user' => ['login' => 'maria', 'id' => TEST_GITHUB_PERSON_ID], 'head' => ['ref' => 'h1', 'sha' => 's1', 'repo' => ['full_name' => 'acme/api']], 'base' => ['ref' => 'main', 'sha' => 'b1']],
        ['number' => 3, 'html_url' => 'u3', 'title' => '', 'body' => '', 'draft' => false, 'user' => ['login' => 'yak-bot[bot]'], 'head' => ['ref' => 'h3', 'sha' => 's3', 'repo' => ['full_name' => 'acme/api']], 'base' => ['ref' => 'main', 'sha' => 'b3']],
    ]);
    app()->instance(GitHubAppService::class, $github);

    app(ApplyPrReviewToOpenPulls::class)($repo);

    expect(YakTask::where('mode', TaskMode::Review)->count())->toBe(2);
});
