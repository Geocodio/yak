<?php

use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadSource;
use App\Models\Repository;
use App\Models\TaskLog;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Queue::fake();
    $this->user = User::factory()->admin()->create(['name' => 'Alex Morgan']);
    $this->actingAs($this->user);
    $this->repository = Repository::factory()->create(['slug' => 'acme/site', 'sandbox_snapshot' => 'acme-site-v1', 'sandbox_base_version' => 6, 'test_command' => 'make test', 'preview_manifest' => ['port' => 8000, 'cold_start' => 'make serve']]);
});

function repositorySettingsRun(array $attributes = []): YakTask
{
    return YakTask::factory()->create(['repo' => 'acme/site', 'mode' => TaskMode::Setup, 'source' => 'dashboard', 'status' => TaskStatus::Success, ...$attributes]);
}

function repositorySettingsResearch(array $attributes = []): YakTask
{
    return repositorySettingsRun(['mode' => TaskMode::Research, 'external_id' => 'risk-profile-' . fake()->uuid(), ...$attributes]);
}

function repositorySettingsReview(array $attributes = []): YakTask
{
    return repositorySettingsRun([
        'mode' => TaskMode::Review,
        'source' => 'github',
        'external_id' => 'https://github.com/acme/site/pull/35',
        'pr_url' => 'https://github.com/acme/site/pull/35',
        'context' => json_encode(['pr_number' => 35, 'title' => 'Add score card', 'review_scope' => 'full', 'head_sha' => 'ab20d17fe9c1']),
        ...$attributes,
    ]);
}

it('lists setup, research and check runs newest first, and nothing else', function () {
    $setup = repositorySettingsRun(['created_at' => now()->subDays(3), 'num_turns' => 16, 'duration_ms' => 120000, 'cost_usd' => 0.3, 'started_by_user_id' => $this->user->id]);
    $research = repositorySettingsResearch(['created_at' => now()->subDays(2), 'cost_usd' => 0.07]);
    $review = repositorySettingsReview(['created_at' => now()->subDay()]);
    $failed = repositorySettingsRun(['status' => TaskStatus::Failed, 'created_at' => now(), 'error_log' => "port 8000 never answered\nmore detail"]);
    repositorySettingsRun(['mode' => TaskMode::Fix]);
    repositorySettingsRun(['repo' => 'acme/other']);

    $this->get(route('repos.runs.index', $this->repository))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Repositories/Runs')
        ->has('runs', 4)
        ->where('runs.0.id', $failed->public_id)
        ->where('runs.0.kind', 'setup')
        ->where('runs.0.status', 'failed')
        ->where('runs.0.resultLine', 'Failed: port 8000 never answered')
        ->where('runs.1.id', $review->public_id)
        ->where('runs.1.kind', 'review')
        ->where('runs.1.prNumber', 35)
        ->where('runs.1.prTitle', 'Add score card')
        ->where('runs.1.status', 'done')
        ->where('runs.2.id', $research->public_id)
        ->where('runs.2.kind', 'repository_research')
        ->where('runs.2.status', 'done')
        ->where('runs.2.resultLine', 'Done')
        ->where('runs.2.startedBy', 'Yak')
        ->where('runs.3.id', $setup->public_id)
        ->where('runs.3.status', 'ready')
        ->where('runs.3.resultLine', 'Ready, 16 steps, 2m')
        ->where('runs.3.startedBy', 'Alex Morgan')
        ->where('runs.3.costUsd', 0.3)
        ->where('selected.id', $failed->public_id)
        ->where('isRunOpen', false)
        ->where('header.sections.6.slug', 'runs')
        ->where('header.sections.6.url', route('repos.runs.index', $this->repository))
        ->where('rerunSetupUrl', route('repos.rerun-setup', $this->repository))
        ->where('researchUrl', route('repos.concerns.draft', $this->repository))
        ->where('canResearch', true));
});

it('narrows the runs by kind and status and keeps the filter in the url of the selected run', function (array $filters, array $expected) {
    $runs = [
        'ready' => repositorySettingsRun(['created_at' => now()->subDays(3)]),
        'failed' => repositorySettingsRun(['status' => TaskStatus::Failed, 'created_at' => now()->subDays(2)]),
        'research' => repositorySettingsResearch(['created_at' => now()->subDay()]),
        'review' => repositorySettingsReview(),
    ];
    $first = $expected === [] ? null : $runs[$expected[0]];

    $this->get(route('repos.runs.index', [$this->repository, ...$filters]))->assertInertia(fn (Assert $page) => $page
        ->where('runs', fn ($rows) => $rows->pluck('id')->all() === array_map(fn (string $name): string => $runs[$name]->public_id, $expected))
        ->where('totalCount', count($expected))
        ->where('filters.kind', fn ($kind): bool => $kind === ($filters['kind'] ?? $kind))
        ->where('filters.status', fn ($status): bool => $status === ($filters['status'] ?? $status))
        ->where('selected', fn ($selected): bool => ($selected['id'] ?? null) === $first?->public_id)
        ->where('selectedUrl', $first === null ? null : route('repos.runs.show', [$this->repository, $first, ...$filters])));
})->with([
    'setup' => [['kind' => 'setup'], ['failed', 'ready']],
    'review' => [['kind' => 'review'], ['review']],
    'failed' => [['status' => 'failed'], ['failed']],
    'failed research' => [['kind' => 'repository_research', 'status' => 'failed'], []],
]);

it('shows an empty tab without runs', function () {
    $this->get(route('repos.runs.index', $this->repository))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->has('runs', 0)
        ->where('selected', null)
        ->where('shouldPoll', false)
        ->where('header.slug', 'acme/site'));
});

it('names the reason of a setup the system started', function () {
    repositorySettingsRun(['source' => 'system', 'description' => 'Re-provision sandbox for site (yak-base updated)']);

    $this->get(route('repos.runs.index', $this->repository))
        ->assertInertia(fn (Assert $page) => $page->where('runs.0.startedBy', 'Yak, after a base image update'));
});

it('opens a failed setup run with its error, log and retry', function () {
    $run = repositorySettingsRun(['status' => TaskStatus::Failed, 'error_log' => str_repeat('x', 900)]);

    $this->get(route('repos.runs.show', [$this->repository, $run]))->assertInertia(fn (Assert $page) => $page
        ->where('isRunOpen', true)
        ->where('selected.id', $run->public_id)
        ->where('selected.status', 'failed')
        ->where('selected.canRetry', true)
        ->where('selected.errorIsTruncated', true)
        ->where('selected.error', fn (string $error): bool => mb_strlen($error) <= 601)
        ->where('selected.remembered', null)
        ->where('selected.logUrl', route('repos.runs.log', [$this->repository, $run]))
        ->where('selected.threadUrl', null)
        ->where('settingsUrl', route('repos.settings.show', [$this->repository, 'sandbox'])));
});

it('gives a member no button to start or retry anything', function () {
    $run = repositorySettingsRun(['status' => TaskStatus::Failed]);
    $this->actingAs(User::factory()->create());

    $this->get(route('repos.runs.show', [$this->repository, $run]))->assertInertia(fn (Assert $page) => $page
        ->where('rerunSetupUrl', null)
        ->where('researchUrl', null)
        ->where('canResearch', false)
        ->where('selected.canRetry', false)
        ->where('selected.retryUrl', null));
});

it('shows what Yak remembers and who waits on the newest successful setup run', function () {
    $newest = repositorySettingsRun(['result_summary' => 'The **dev environment** works.']);
    $older = repositorySettingsRun(['created_at' => now()->subDay()]);
    $waiting = Thread::factory()->create(['repo' => 'acme/site', 'blocked_reason' => ThreadBlockReason::WaitingForRepository, 'title' => 'Update the landing page']);
    Thread::factory()->private()->create(['repo' => 'acme/site', 'blocked_reason' => ThreadBlockReason::WaitingForRepository]);
    Thread::factory()->create(['repo' => 'acme/other', 'blocked_reason' => ThreadBlockReason::WaitingForRepository]);

    $this->get(route('repos.runs.show', [$this->repository, $newest]))->assertInertia(fn (Assert $page) => $page
        ->where('selected.answerHtml', fn (string $html): bool => str_contains($html, '<strong>dev environment</strong>'))
        ->where('selected.remembered', ['testCommand' => 'make test', 'previewPort' => 8000, 'startCommand' => 'make serve', 'snapshot' => 'Saved, sandbox base version 6'])
        ->has('selected.waitingThreads', 1)
        ->where('selected.waitingThreads.0.title', 'Update the landing page')
        ->where('selected.waitingThreads.0.url', route('threads.show', $waiting)));

    $this->get(route('repos.runs.show', [$this->repository, $older]))
        ->assertInertia(fn (Assert $page) => $page->where('selected.remembered', null)->where('selected.waitingThreads', []));
});

it('links the concerns and the thread of a research run', function () {
    $thread = Thread::factory()->create(['repo' => 'acme/site', 'source' => ThreadSource::RepositoryResearch]);
    $run = repositorySettingsRun(['mode' => TaskMode::Research, 'thread_id' => $thread->id]);

    $this->get(route('repos.runs.show', [$this->repository, $run]))->assertInertia(fn (Assert $page) => $page
        ->where('selected.kind', 'repository_research')
        ->where('selected.canRetry', false)
        ->where('selected.concernsUrl', route('repos.approvals.show', $this->repository))
        ->where('selected.threadUrl', route('threads.show', $thread)));
});

it('hides the research run of a private thread of somebody else', function () {
    $thread = Thread::factory()->private()->create(['repo' => 'acme/site', 'source' => ThreadSource::RepositoryResearch]);
    $run = repositorySettingsResearch(['thread_id' => $thread->id]);

    $this->get(route('repos.runs.index', $this->repository))->assertInertia(fn (Assert $page) => $page->has('runs', 0));
    $this->get(route('repos.runs.show', [$this->repository, $run]))->assertNotFound();
    $this->getJson(route('repos.runs.log', [$this->repository, $run]))->assertNotFound();
});

it('knows no run of another repository or of another kind', function (array $attributes) {
    $run = repositorySettingsRun([...$attributes, 'status' => TaskStatus::Failed]);

    $this->get(route('repos.runs.show', [$this->repository, $run]))->assertNotFound();
    $this->getJson(route('repos.runs.log', [$this->repository, $run]))->assertNotFound();
    $this->post(route('repos.runs.retry', [$this->repository, $run]))->assertNotFound();
    expect($run->fresh()->status)->toBe(TaskStatus::Failed);
})->with([
    'another repository' => [['repo' => 'acme/other']],
    'a fix' => [['mode' => TaskMode::Fix]],
]);

it('answers the log of a run', function () {
    $run = repositorySettingsRun();
    TaskLog::create(['yak_task_id' => $run->id, 'level' => 'info', 'message' => 'Installing packages']);

    $this->getJson(route('repos.runs.log', [$this->repository, $run]))
        ->assertOk()
        ->assertJsonPath('entries.0.text', 'Installing packages')
        ->assertJsonPath('nextCursor', null);
});

it('starts a failed setup run again and lands on it', function () {
    $run = repositorySettingsRun(['status' => TaskStatus::Failed, 'error_log' => 'boom']);

    $this->post(route('repos.runs.retry', [$this->repository, $run]))->assertRedirect(route('repos.runs.show', [$this->repository, $run]));

    expect($run->fresh()->status)->toBe(TaskStatus::Pending);
});

it('retries only setup runs', function () {
    $run = repositorySettingsResearch(['status' => TaskStatus::Failed]);

    $this->post(route('repos.runs.retry', [$this->repository, $run]))->assertNotFound();

    expect($run->fresh()->status)->toBe(TaskStatus::Failed);
});

it('opens a running check run with its scope and head, without retry', function () {
    $run = repositorySettingsReview(['status' => TaskStatus::Running, 'num_turns' => 23]);

    $this->get(route('repos.runs.show', [$this->repository, $run]))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('selected.kind', 'review')
        ->where('selected.status', 'running')
        ->where('selected.isLive', true)
        ->where('selected.prNumber', 35)
        ->where('selected.reviewScope', 'full')
        ->where('selected.headSha', 'ab20d17')
        ->where('selected.stepCount', 23)
        ->where('selected.canRetry', false)
        ->where('selected.retryUrl', null)
        ->where('selected.concernsUrl', null)
        ->where('selected.reviewUrl', route('pr-reviews.for-pr', ['acme/site', 35]))
        ->where('selected.logUrl', route('repos.runs.log', [$this->repository, $run]))
        ->where('shouldPoll', true));

    $this->getJson(route('repos.runs.log', [$this->repository, $run]))->assertOk();
});

it('polls only while a run of the last half hour or the open run is live', function () {
    $old = repositorySettingsRun(['status' => TaskStatus::Pending, 'created_at' => now()->subHours(2)]);
    $done = repositorySettingsRun(['created_at' => now()->subHour()]);

    $this->get(route('repos.runs.show', [$this->repository, $done]))->assertInertia(fn (Assert $page) => $page->where('shouldPoll', false));
    $this->get(route('repos.runs.show', [$this->repository, $old]))->assertInertia(fn (Assert $page) => $page->where('shouldPoll', true));

    repositorySettingsRun(['status' => TaskStatus::Running, 'created_at' => now()->subMinutes(10)]);
    $this->get(route('repos.runs.show', [$this->repository, $done]))->assertInertia(fn (Assert $page) => $page->where('shouldPoll', true));
});
