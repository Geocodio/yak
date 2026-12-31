<?php

use App\Enums\RepositoryPermission;
use App\Models\AiUsage;
use App\Models\DailyCost;
use App\Models\Repository;
use App\Models\User;
use App\Models\VideoMetric;
use App\Models\YakTask;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->actingAs(User::factory()->create());
});

test('guests are sent to the login page', function () {
    auth()->logout();

    $this->get('/costs')->assertRedirect('/login');
});

test('blank filters survive a period switch and an unknown period is refused', function () {
    // The page sends every filter on each switch, so an unset one arrives blank.
    foreach (['weekly&repo=&source=' => 'weekly', 'monthly&repo&source' => 'monthly'] as $query => $period) {
        $this->get("/costs?period={$query}")
            ->assertOk()
            ->assertSessionHasNoErrors()
            ->assertInertia(fn (Assert $page) => $page->where('filters.period', $period));
    }

    $this->get('/costs?period=yearly')->assertSessionHasErrors('period');
});

test('sums up the tasks of the period, with the breakdown per source and the filter choices', function () {
    $task = fn (string $source, string $repo, float $cost, string $status, int $daysAgo = 0) => YakTask::factory()->create([
        'source' => $source, 'repo' => $repo, 'cost_usd' => $cost, 'status' => $status, 'duration_ms' => 660_000, 'created_at' => now()->subDays($daysAgo),
    ]);
    $task('slack', 'my-app', 2.0, 'success');
    $task('linear', 'other-app', 3.0, 'failed');
    $task('sentry', 'other-app', 5.0, 'awaiting_clarification');
    $task('slack', 'my-app', 10.0, 'success', daysAgo: 35);

    $this->get('/costs')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Costs/Index')
        ->where('summary.claudeCode.amount', 10)
        ->where('summary.claudeCode.tasks', 3)
        ->where('summary.taskCount', 3)
        ->where('summary.avgCost', 3.33)
        ->where('summary.avgDuration', '11m')
        ->where('summary.successRate', 33)
        ->where('summary.clarificationRate', 33)
        ->has('breakdown', 1, fn (Assert $row) => $row
            ->where('tasks', 3)
            ->where('sources.slack', 2)
            ->where('sources.linear', 3)
            ->where('sources.sentry', 5)
            ->where('total', 10)
            ->etc())
        ->where('filters.period', 'daily')
        ->where('filters.repo', '')
        ->where('filters.source', '')
        ->where('filters.repos', ['my-app', 'other-app'])
        ->where('filters.sources', ['linear', 'sentry', 'slack']));

    $this->get('/costs?period=monthly')->assertInertia(fn (Assert $page) => $page->where('summary.claudeCode.amount', 20));
    $this->get('/costs?repo=my-app')->assertInertia(fn (Assert $page) => $page->where('summary.claudeCode.amount', 2)->where('filters.repo', 'my-app'));
    $this->get('/costs?source=sentry')->assertInertia(fn (Assert $page) => $page->where('summary.claudeCode.amount', 5));
});

test('weekly and monthly periods add their days into one bucket each', function () {
    // A Wednesday in the middle of a month.
    $this->travelTo('2026-12-16 12:00:00');
    foreach (['2026-12-14' => 1.0, '2026-12-15' => 2.0, '2026-12-07' => 4.0] as $date => $total) {
        DailyCost::create(['date' => $date, 'total_usd' => $total, 'task_count' => 1]);
    }

    $this->get('/costs')->assertInertia(fn (Assert $page) => $page->has('chart.buckets', 3));
    $this->get('/costs?period=weekly')->assertInertia(fn (Assert $page) => $page
        ->has('chart.buckets', 2)
        ->where('chart.buckets.0.claudeCode', 4)
        ->where('chart.buckets.1.claudeCode', 3));

    foreach (['2026-12-01' => ['slack', 2.0, 0.001], '2026-12-02' => ['slack', 3.0, 0.001], '2026-11-01' => ['linear', 1.0, 0.004]] as $date => [$source, $cost, $apiCost]) {
        YakTask::factory()->create(['source' => $source, 'cost_usd' => $cost, 'created_at' => $date]);
        AiUsage::factory()->create(['yak_task_id' => null, 'cost_usd' => $apiCost, 'created_at' => $date]);
    }

    $this->get('/costs?period=monthly')->assertInertia(fn (Assert $page) => $page
        ->has('breakdown', 2)
        ->where('breakdown.0.sources.slack', 5)
        ->where('breakdown.0.tasks', 2)
        ->where('breakdown.1.sources.linear', 1)
        ->has('apiSpend', 2)
        ->where('apiSpend.0.calls', 2)
        ->where('apiSpend.1.total', 0.004));
});

test('api spend counts the calls in range, per day, and follows the source filter through the task', function () {
    $slackTask = YakTask::factory()->create(['source' => 'slack']);
    $linearTask = YakTask::factory()->create(['source' => 'linear']);
    foreach ([[$slackTask->id, 0.0015, 0], [$linearTask->id, 0.0025, 0], [null, 0.004, 1], [null, 100.0, 40]] as [$taskId, $cost, $daysAgo]) {
        AiUsage::factory()->create(['yak_task_id' => $taskId, 'cost_usd' => $cost, 'created_at' => now()->subDays($daysAgo)]);
    }

    $this->get('/costs')->assertInertia(fn (Assert $page) => $page
        ->where('summary.apiSpend.amount', 0.008)
        ->where('summary.apiSpend.calls', 3)
        ->has('apiSpend', 2));
    $this->get('/costs?source=slack')->assertInertia(fn (Assert $page) => $page
        ->where('summary.apiSpend.amount', 0.0015)
        ->where('summary.apiSpend.calls', 1));
});

test('video summary counts the renders of the period and follows the repo and source filters', function () {
    $alpha = YakTask::factory()->success()->create(['repo' => 'alpha', 'source' => 'sentry']);
    $beta = YakTask::factory()->success()->create(['repo' => 'beta', 'source' => 'slack']);
    $video = fn (YakTask $task, array $attributes = []) => VideoMetric::factory()->for($task, 'task')->create($attributes);
    $video($alpha, ['render_ms' => 60_000, 'output_bytes' => 10 * 1024 * 1024, 'tts_characters' => 1200]);
    $video($beta, ['render_ms' => 120_000, 'output_bytes' => 20 * 1024 * 1024, 'tts_characters' => 800]);
    VideoMetric::factory()->failed()->for($beta, 'task')->create();
    $video($alpha, ['created_at' => now()->subDays(60)]);

    $this->get('/costs')->assertInertia(fn (Assert $page) => $page
        ->where('videoSummary.rendered', 2)
        ->where('videoSummary.failed', 1)
        ->where('videoSummary.avgRenderTime', '1m 30s')
        ->where('videoSummary.outputMb', 30)
        ->where('videoSummary.voiceoverCredits', 2000));

    foreach (['repo=alpha', 'source=sentry'] as $filter) {
        $this->get("/costs?{$filter}")->assertInertia(fn (Assert $page) => $page->where('videoSummary.rendered', 1)->where('videoSummary.failed', 0));
    }
});

test('the chart reads the daily totals, but only the visible tasks for a person who cannot open every repository', function () {
    DailyCost::create(['date' => now()->toDateString(), 'total_usd' => 40.0, 'task_count' => 2]);
    DailyCost::create(['date' => now()->subDay()->toDateString(), 'total_usd' => 2.0, 'task_count' => 1]);

    $this->get('/costs')->assertInertia(fn (Assert $page) => $page
        ->has('chart.buckets', 2)
        ->where('chart.buckets.1.claudeCode', 40)
        ->where('chart.buckets.1.current', true)
        ->where('chart.max', 40));

    askGitHubWhoOpensRepositories();
    $open = Repository::factory()->create(['slug' => 'acme/open', 'github_full_name' => 'acme/open', 'github_visibility' => 'private']);
    $secret = Repository::factory()->create(['slug' => 'acme/secret', 'github_full_name' => 'acme/secret', 'github_visibility' => 'private']);
    $person = User::factory()->withGitHub(102, 'priya')->create();
    letOpen($open, RepositoryPermission::Write, $person);
    letOpen($secret, RepositoryPermission::Write, User::factory()->withGitHub(101, 'jane')->create());
    YakTask::factory()->create(['repo' => 'acme/open', 'cost_usd' => 3.0]);
    YakTask::factory()->create(['repo' => 'acme/secret', 'cost_usd' => 37.0]);

    $this->actingAs($person)->get('/costs')->assertInertia(fn (Assert $page) => $page
        ->has('chart.buckets', 1)
        ->where('chart.buckets.0.claudeCode', 3)
        ->where('summary.claudeCode.amount', 3));
});

test('merge rate counts the pull requests of each repository', function () {
    $this->get('/costs')->assertInertia(fn (Assert $page) => $page->where('mergeRate', []));

    YakTask::factory()->count(2)->merged()->create(['repo' => 'org/repo-a']);
    YakTask::factory()->closedWithoutMerge()->create(['repo' => 'org/repo-a']);
    YakTask::factory()->merged()->create(['repo' => 'org/repo-b']);

    $this->get('/costs')->assertInertia(fn (Assert $page) => $page
        ->has('mergeRate', 2)
        ->where('mergeRate.0', ['repo' => 'org/repo-a', 'totalPrs' => 3, 'merged' => 2, 'closed' => 1, 'pending' => 0, 'rate' => 67])
        ->where('mergeRate.1.repo', 'org/repo-b')
        ->where('mergeRate.1.rate', 100));
});
