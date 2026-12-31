<?php

use App\Channels\GitHub\AppService;
use App\Jobs\CreatePullRequestJob;
use App\Models\Repository;
use App\Models\YakTask;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    config()->set('yak.channels.github.installation_id', 4242);
    Repository::factory()->create(['slug' => 'acme/web', 'path' => '/home/yak/repos/web']);
});

it('comments on an open pull request instead of creating a second one', function () {
    $github = $this->mock(AppService::class);
    $github->shouldReceive('findOpenPullRequestForBranch')->once()->andReturn(['number' => 9, 'html_url' => 'https://github.com/acme/web/pull/9']);
    $github->shouldNotReceive('createPullRequest');
    $github->shouldReceive('commentOnPullRequest')->once()->withArgs(fn ($installation, $slug, $number, $body) => $number === 9 && str_contains($body, 'feedback'))->andReturn(true);
    $task = YakTask::factory()->success()->create(['repo' => 'acme/web', 'branch_name' => 'yak/CSV-1', 'pr_url' => null, 'result_summary' => 'Handled the empty state']);

    (new CreatePullRequestJob($task))->handle($github);

    expect($task->fresh()->only(['pr_number', 'pr_url']))->toBe(['pr_number' => 9, 'pr_url' => 'https://github.com/acme/web/pull/9']);
});

it('creates a pull request and stores its number when the branch has none', function () {
    $github = $this->mock(AppService::class);
    $github->shouldReceive('findOpenPullRequestForBranch')->once()->andReturn(null);
    $github->shouldReceive('appBotLogin')->andReturn('yak-bot[bot]');
    $github->shouldReceive('createPullRequest')->once()->andReturn(['number' => 12, 'html_url' => 'https://github.com/acme/web/pull/12']);
    $github->shouldReceive('addLabels')->once();
    $task = YakTask::factory()->awaitingCi()->create(['repo' => 'acme/web', 'branch_name' => 'yak/NEW-1', 'pr_url' => null]);

    (new CreatePullRequestJob($task))->handle($github);

    expect($task->fresh()->only(['pr_number', 'pr_url']))->toBe(['pr_number' => 12, 'pr_url' => 'https://github.com/acme/web/pull/12']);
});

it('throws when GitHub returns an open pull request without a number', function () {
    $github = $this->mock(AppService::class);
    $github->shouldReceive('findOpenPullRequestForBranch')->once()->andReturn(['html_url' => 'https://github.com/acme/web/pull/9']);
    $github->shouldNotReceive('createPullRequest');
    $github->shouldNotReceive('commentOnPullRequest');
    $task = YakTask::factory()->success()->create(['repo' => 'acme/web', 'branch_name' => 'yak/CSV-1']);

    expect(fn () => (new CreatePullRequestJob($task))->handle($github))->toThrow(RuntimeException::class);
});
