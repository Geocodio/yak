<?php

use App\Enums\TaskStatus;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadListFilter;
use App\Enums\ThreadOwnerSide;
use App\Enums\ThreadSource;
use App\Enums\ThreadStatus;
use App\Enums\ThreadVisibility;
use App\Enums\TurnState;
use App\Jobs\Threads\CloseQuietErrorThreadsJob;
use App\Models\ActionRun;
use App\Models\CoOwnerRequest;
use App\Models\StepHold;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadConnectionRequest;
use App\Models\ThreadPlan;
use App\Models\ThreadPlanPart;
use App\Models\ThreadRepository;
use App\Models\ThreadSecretRequest;
use App\Models\ThreadSnooze;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\ErrorFixes;
use App\Services\Threads\FakeSandboxManager;
use App\Services\Threads\ThreadList;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;

/*
 * The threads that Yak started for an error: their group in the sidebar, the Open view of Observations, and closing those with
 * nothing to merge.
 */

/**
 * @param  array<string, mixed>  $thread
 * @param  array<string, mixed>  $task
 */
function errorThread(array $thread = [], array $task = [], TurnState $turn = TurnState::Completed): Thread
{
    $created = Thread::factory()->create(['source' => ThreadSource::Sentry, 'created_at' => now()->subDays(3), 'last_activity_at' => now()->subDays(3), ...$thread]);
    $request = YakTask::factory()->create(['thread_id' => $created->id, 'started_by_user_id' => null, 'source' => 'sentry', 'status' => TaskStatus::Success, ...$task]);
    TaskRun::factory()->create(['yak_task_id' => $request->id, 'thread_id' => $created->id, 'turn_state' => $turn, 'driver_user_id' => null, 'finished_at' => $turn === TurnState::Completed ? now()->subDays(3) : null]);

    return $created;
}

/** @param  array<string, mixed>  $pullRequest */
function withFix(Thread $thread, array $pullRequest = []): Thread
{
    ThreadRepository::factory()->create([
        'thread_id' => $thread->id, 'repo' => $thread->repo, 'pull_request_number' => $thread->id, 'pull_request_url' => "https://github.com/acme/widgets/pull/{$thread->id}",
        'pull_request_state' => 'open', 'ci_status' => 'passing', 'pull_request_mergeable_state' => 'clean', ...$pullRequest,
    ]);

    return $thread;
}

/** Writes copies of an error that has a fix, one insert for each table: a factory for each of a hundred takes a second. */
function copyOfError(Thread $thread, int $copies): void
{
    $rows = fn (string $table, string $column): array => (array) DB::table($table)->where($column, $thread->id)->sole();
    [$threadRow, $task, $run, $repository] = [$rows('threads', 'id'), $rows('tasks', 'thread_id'), $rows('task_runs', 'thread_id'), $rows('thread_repositories', 'thread_id')];
    $numbers = collect(range(1, $copies));
    $id = fn (int $number): int => $thread->id + 1000 + $number;
    $copy = fn (array $row, array $values): array => [...Arr::except($row, 'id'), ...$values];

    DB::table('threads')->insert($numbers->map(fn (int $number): array => [...$threadRow, 'id' => $id($number), 'public_id' => "copy{$number}"])->all());
    DB::table('tasks')->insert($numbers->map(fn (int $number): array => $copy($task, ['thread_id' => $id($number), 'public_id' => "copy{$number}", 'external_id' => "copy-{$number}"]))->all());
    DB::table('task_runs')->insert($numbers->map(fn (int $number): array => $copy($run, ['thread_id' => $id($number)]))->all());
    DB::table('thread_repositories')->insert($numbers->map(fn (int $number): array => $copy($repository, ['thread_id' => $id($number), 'pull_request_number' => $id($number)]))->all());
}

/** @return array<string, string> the section of each thread on the page, by thread id */
function errorSections(User $user): array
{
    $errors = ThreadList::errorFixesFor($user);

    return [...array_column($errors['rows'], 'section', 'id'), ...array_fill_keys(array_column($errors['quiet'], 'id'), 'nothing')];
}

beforeEach(function (): void {
    $this->jane = User::factory()->create(['name' => 'Jane Cooper']);
    $this->priya = User::factory()->create(['name' => 'Priya Shah']);
});

test('each error stands in one section, and the sidebar gets the ones that ask for something', function () {
    $expected = [
        errorThread(task: ['status' => TaskStatus::AwaitingClarification])->public_id => 'asks',
        errorThread(task: ['status' => TaskStatus::Failed], turn: TurnState::Failed)->public_id => 'look',
        errorThread(['blocked_reason' => ThreadBlockReason::UsageLimit])->public_id => 'look',
        errorThread(['remaining_work' => 'the second import'])->public_id => 'look',
        withFix(errorThread())->public_id => 'ready',
        withFix(errorThread(), ['ci_status' => 'failing'])->public_id => 'ready',
        errorThread(turn: TurnState::Running)->public_id => 'working',
    ];
    $quiet = [
        errorThread()->public_id => 'nothing',
        errorThread(['created_at' => now()->subHour(), 'last_activity_at' => now()->subHour()])->public_id => 'nothing',
        withFix(errorThread(), ['pull_request_state' => 'closed'])->public_id => 'nothing',
    ];
    $merged = withFix(errorThread(['status' => ThreadStatus::Closed, 'close_reason' => 'pr_merged', 'closed_at' => now()->subHour()]), ['pull_request_state' => 'merged', 'pull_request_closed_at' => now()->subHour()]);
    withFix(errorThread(['status' => ThreadStatus::Closed, 'close_reason' => 'pr_merged', 'closed_at' => now()->subDays(2)]), ['pull_request_state' => 'merged']);

    $sidebar = ThreadList::for($this->jane, withSidebarExtras: true);

    expect(errorSections($this->jane))->toEqualCanonicalizing([...$expected, ...$quiet, $merged->public_id => 'done'])
        ->and(ThreadList::errorFixesFor($this->jane)['quietCount'])->toBe(3)
        ->and(array_column($sidebar['errorFixes'], 'section', 'id'))->toEqualCanonicalizing($expected)
        ->and($sidebar)->not->toHaveKey('needsOwner')
        ->and($sidebar['attentionCount'])->toBe(0);
});

test('an error that still waits for somebody after days does not count as nothing to merge', function (Closure $wait) {
    $thread = errorThread();
    $wait($thread);

    expect(errorSections($this->jane))->toBe([$thread->public_id => 'asks']);
})->with([
    'a co-owner' => [fn (Thread $thread) => CoOwnerRequest::factory()->create(['task_id' => $thread->tasks()->sole()->id])],
    'a held step' => [fn (Thread $thread) => StepHold::factory()->create(['thread_id' => $thread->id])],
    'a connection' => [fn (Thread $thread) => ThreadConnectionRequest::factory()->create(['thread_id' => $thread->id])],
    'a key' => [fn (Thread $thread) => ThreadSecretRequest::factory()->create(['thread_id' => $thread->id])],
    'a plan' => [fn (Thread $thread) => ThreadPlanPart::factory()->create(['thread_plan_id' => ThreadPlan::factory()->create(['thread_id' => $thread->id])->id])],
]);

test('an error that Yak paused after a long run needs a look, also when it is fresh', function (int $days) {
    $thread = errorThread(['created_at' => now()->subDays($days), 'last_activity_at' => now()->subDays($days)], turn: TurnState::StoppedByGuard);

    expect(errorSections($this->jane))->toBe([$thread->public_id => 'look']);
})->with(['today' => 0, 'days ago' => 3]);

test('work that is left in the thread or in a sub-thread keeps an error out of nothing to merge', function (string $section, array $attributes, ?Closure $work, bool $isInSubThread) {
    $error = errorThread($isInSubThread ? [] : $attributes);
    $thread = $isInSubThread ? Thread::factory()->child($error)->create($attributes) : $error;
    $work === null || $work($thread);

    expect(errorSections($this->jane))->toBe([$error->public_id => $section]);
})->with([
    'commits that did not push' => ['look', ['unpushed_commits_error' => 'The push was refused.'], null],
    'a push without a pull request' => ['look', [], fn (Thread $thread) => withFix($thread, ['pull_request_state' => null, 'pull_request_url' => null, 'pull_request_number' => null, 'last_pushed_sha' => 'abc123'])],
    'a failed task' => ['look', [], fn (Thread $thread) => YakTask::factory()->create(['thread_id' => $thread->id, 'started_by_user_id' => null, 'status' => TaskStatus::Failed])],
    'a paused turn' => ['look', [], fn (Thread $thread) => TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => YakTask::factory()->create(['thread_id' => $thread->id, 'started_by_user_id' => null, 'status' => TaskStatus::Success])->id, 'turn_state' => TurnState::StoppedByGuard])],
    'work on a computer' => ['working', ['owner_side' => ThreadOwnerSide::Device], null],
    'an open question' => ['asks', ['open_questions' => [['id' => 'q1', 'userId' => null, 'runId' => null, 'questions' => [['text' => 'Which address?', 'options' => []]]]]], null],
])->with(['main thread' => false, 'sub-thread' => true]);

test('an error that a person kept open at its last merge needs a look, until a later merge ends that', function (bool $isInSubThread) {
    $error = errorThread();
    $merged = $isInSubThread ? Thread::factory()->child($error)->create(['status' => ThreadStatus::Closed]) : $error;
    withFix($merged, ['pull_request_state' => 'merged', 'pull_request_closed_at' => now()->subDays(3), 'merge_keeps_open' => true]);

    expect(errorSections($this->jane))->toBe([$error->public_id => 'look']);

    withFix($error, ['repo' => 'acme/web', 'pull_request_state' => 'merged', 'pull_request_closed_at' => now()->subDays(2), 'merge_keeps_open' => false]);

    expect(errorSections($this->jane))->toBe([$error->public_id => 'nothing']);
})->with(['main thread' => false, 'sub-thread' => true]);

test('an error whose last turn failed after the work was done still needs a look after days', function (TurnState $turn, array $run) {
    $thread = errorThread(turn: $turn);
    TaskRun::query()->where('thread_id', $thread->id)->sole()->update($run);

    expect(errorSections($this->jane))->toBe([$thread->public_id => 'look']);
})->with([
    'failed turn' => [TurnState::Failed, []],
    'turn that ended with an error' => [TurnState::Completed, ['last_result_event' => ['is_error' => true]]],
]);

test('an error is a Sentry alert, a failed check or a preview that did not start, and no other thread is one', function () {
    $errors = [
        errorThread()->public_id => 'alert',
        errorThread(['source' => ThreadSource::Github], ['source' => 'ci-failure'])->public_id => 'check',
        errorThread(['source' => ThreadSource::Github], ['source' => 'flaky-test'])->public_id => 'check',
        errorThread(['source' => ThreadSource::PreviewRepair], ['source' => 'preview-repair'])->public_id => 'preview',
    ];
    errorThread(['source' => ThreadSource::Github], ['source' => 'github']);
    errorThread(['source' => ThreadSource::Automation], ['source' => 'automation']);
    errorThread(['created_by_user_id' => $this->priya->id]);
    errorThread(['visibility' => ThreadVisibility::Private, 'owner_user_id' => $this->jane->id]);

    expect(array_column(ThreadList::errorFixesFor($this->jane)['quiet'], 'kind', 'id'))->toEqualCanonicalizing($errors);
});

test('a claimed error stays an error of the team with the name of its owner, and shows in their own list too', function () {
    $asks = errorThread(task: ['status' => TaskStatus::AwaitingClarification]);
    $this->actingAs($this->priya)->post(route('threads.claim', $asks));

    $forJane = ThreadList::for($this->jane, withSidebarExtras: true);
    $forPriya = ThreadList::for($this->priya->refresh(), withSidebarExtras: true);

    expect($forJane['errorFixes'][0])->toMatchArray(['id' => $asks->public_id, 'section' => 'asks', 'errorOwner' => ['name' => 'Priya Shah', 'isYou' => false], 'stateLine' => 'Asks a question'])
        ->and($forJane['needsYou'])->toBe([])
        ->and($forPriya['errorFixes'][0])->toMatchArray(['id' => $asks->public_id, 'section' => 'asks', 'errorOwner' => ['name' => 'Priya Shah', 'isYou' => true]])
        ->and(array_column($forPriya['needsYou'], 'id'))->toBe([$asks->public_id])
        ->and($asks->refresh()->owner_user_id)->toBe($this->priya->id);
});

test('an error of a teammate that the person worked in keeps its section in both places', function () {
    $asks = errorThread(['owner_user_id' => $this->priya->id], ['status' => TaskStatus::AwaitingClarification]);
    TaskRun::query()->where('thread_id', $asks->id)->update(['driver_user_id' => $this->jane->id]);

    $sidebar = ThreadList::for($this->jane, withSidebarExtras: true);

    expect($sidebar['errorFixes'][0])->toMatchArray(['section' => 'asks', 'errorOwner' => ['name' => 'Priya Shah', 'isYou' => false]])
        ->and(errorSections($this->jane))->toBe([$asks->public_id => 'asks']);
});

test('the errors come only with Mine without a search, and follow its filters', function () {
    $fix = withFix(errorThread(['repo' => 'acme/api']));
    withFix(errorThread(['repo' => 'acme/web']));

    expect(ThreadList::for($this->jane, ThreadListFilter::Everyone, withSidebarExtras: true))->not->toHaveKey('errorFixes')
        ->and(ThreadList::for($this->jane))->not->toHaveKey('errorFixes')
        ->and(array_column(ThreadList::for($this->jane, repos: ['acme/api'], withSidebarExtras: true)['errorFixes'], 'id'))->toBe([$fix->public_id]);
});

test('the list and the page cost the same number of queries for 1 error and for 20', function (Closure $read) {
    $count = function () use ($read): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $read($this->jane);

        return count(DB::getQueryLog());
    };
    withFix(errorThread());
    errorThread();
    $one = $count();
    collect(range(1, 19))->each(fn () => [withFix(errorThread()), errorThread()]);

    expect($count())->toBe($one);
})->with([
    'sidebar' => [fn (User $user) => ThreadList::for($user, withSidebarExtras: true)],
    'page' => [fn (User $user) => ThreadList::errorFixesFor($user)],
]);

test('with more errors than the sidebar reads, the rest is not counted as nothing to merge', function () {
    copyOfError(withFix(errorThread()), ErrorFixes::LIMIT + 1);
    errorThread();
    // Those in the person's own list come on top of the limit.
    withFix(errorThread(['owner_user_id' => $this->jane->id]));

    $sidebar = ThreadList::for($this->jane, withSidebarExtras: true);

    expect($sidebar['errorFixes'])->toHaveCount(ErrorFixes::LIMIT + 1)
        ->and(ThreadList::errorFixesFor($this->jane)['quietCount'])->toBe(1);
});

test('the page loads its errors after the first paint', function () {
    withFix(errorThread(['title' => 'Fix the import']));

    $this->actingAs($this->jane)->get(route('observations.open'))->assertInertia(fn (AssertableInertia $page) => $page
        ->component('Observations/Open')
        ->where('isSentryDown', false)
        ->missing('errorFixes')
        ->loadDeferredProps(fn (AssertableInertia $reload) => $reload->where('errorFixes.rows.0.title', 'Fix the import')->where('errorFixes.quietCount', 0)));
});

test('the page says that Sentry does not answer, after a check that ran in the queue', function (int $status, bool $isDown) {
    config(['yak.channels.sentry.auth_token' => 'token', 'yak.channels.sentry.webhook_secret' => 'secret', 'yak.channels.sentry.org_slug' => 'acme', 'yak.channels.sentry.region_url' => 'https://us.sentry.io']);
    Queue::fake();
    Http::preventStrayRequests();
    $page = fn (bool $isSentryDown) => $this->actingAs($this->jane)->get(route('observations.open'))->assertInertia(fn (AssertableInertia $page) => $page->where('isSentryDown', $isSentryDown));

    $page(false);
    Http::assertNothingSent();
    Http::fake(['us.sentry.io/api/0/organizations/acme/' => Http::response(['name' => 'Acme'], $status)]);
    runRemoteReads();

    $page($isDown);
})->with(['an error' => [503, true], 'an answer' => [200, false]]);

test('the filters count an error only while the list shows it', function () {
    withFix(errorThread(['repo' => 'acme/api']));
    $snoozed = withFix(errorThread(['repo' => 'acme/web']));
    ThreadSnooze::factory()->create(['thread_id' => $snoozed->id, 'user_id' => $this->jane->id, 'snoozed_until' => now()->addDay()]);

    expect(array_column(ThreadList::for($this->jane, withSidebarExtras: true)['facets']['repos'], 'count', 'key'))->toBe(['acme/web' => 1]);
});

test('a snoozed error leaves the errors and stands under snoozed only', function () {
    $error = withFix(errorThread());
    ThreadSnooze::factory()->create(['thread_id' => $error->id, 'user_id' => $this->jane->id, 'snoozed_until' => now()->addDay()]);

    $forJane = ThreadList::for($this->jane, withSidebarExtras: true);

    expect($forJane)->not->toHaveKey('errorFixes')
        ->and(array_column($forJane['snoozed'], 'id'))->toBe([$error->public_id])
        ->and(array_column(ThreadList::for($this->priya, withSidebarExtras: true)['errorFixes'], 'id'))->toBe([$error->public_id]);
});

test('closing takes only the threads with nothing to merge that nobody else claimed', function () {
    Queue::fake([CloseQuietErrorThreadsJob::class]);
    $quiet = errorThread();
    $mine = errorThread(['owner_user_id' => $this->jane->id]);
    $priyas = errorThread(['owner_user_id' => $this->priya->id]);
    $fix = withFix(errorThread());
    $asks = errorThread(task: ['status' => TaskStatus::AwaitingClarification]);
    $noError = Thread::factory()->create(['source' => ThreadSource::Automation]);
    $notSent = errorThread();
    $ids = array_map(fn (Thread $thread): string => $thread->public_id, [$quiet, $mine, $priyas, $fix, $asks, $noError]);

    $this->actingAs($this->jane)->from(route('observations.open'))->post(route('observations.close'), ['threads' => $ids])
        ->assertRedirect(route('observations.open'))->assertSessionHas('success', 'Yak closes 2 threads.');

    Queue::assertPushed(CloseQuietErrorThreadsJob::class, fn (CloseQuietErrorThreadsJob $job): bool => count($job->actionRunIds) === 2);
    // The rows go at once, while the sandboxes stop.
    expect(array_keys(errorSections($this->jane)))->not->toContain($quiet->public_id)->not->toContain($mine->public_id)->toContain($priyas->public_id, $notSent->public_id);

    $this->actingAs($this->jane)->post(route('observations.close'), ['threads' => $ids])->assertSessionHas('error');
    Queue::assertPushed(CloseQuietErrorThreadsJob::class, 1);
});

test('a thread that changed when its turn to close comes stays open', function (Closure $change, ?string $reason) {
    app()->instance(SandboxManager::class, new FakeSandboxManager);
    Queue::fake([CloseQuietErrorThreadsJob::class]);
    $thread = errorThread();
    $this->actingAs($this->jane)->post(route('observations.close'), ['threads' => [$thread->public_id]]);
    $change($thread, $this);

    app()->call([Queue::pushed(CloseQuietErrorThreadsJob::class)->sole(), 'handle']);

    $run = ActionRun::query()->where('kind', 'thread.close')->sole();
    expect($thread->refresh()->status)->toBe($reason === null ? ThreadStatus::Closed : ThreadStatus::Open)
        ->and($run->status)->toBe($reason === null ? 'done' : 'failed')
        ->and($run->message)->toBe($reason);
})->with([
    'nothing' => [fn () => null, null],
    'claimed by the person who closes it' => [fn (Thread $thread, object $test) => $thread->update(['owner_user_id' => $test->jane->id]), null],
    'claimed by a teammate' => [fn (Thread $thread, object $test) => $thread->update(['owner_user_id' => $test->priya->id]), 'Somebody else claimed this thread. The thread stays open.'],
    'a pull request' => [fn (Thread $thread) => withFix($thread), 'A pull request is still open. The thread stays open.'],
    'planned work' => [fn (Thread $thread) => $thread->update(['remaining_work' => 'the second import']), 'More work is planned. The thread stays open.'],
    'a held step' => [fn (Thread $thread) => StepHold::factory()->create(['thread_id' => $thread->id]), 'Something in it needs a look. The thread stays open.'],
    'a connection' => [fn (Thread $thread) => ThreadConnectionRequest::factory()->create(['thread_id' => $thread->id]), 'Something in it needs a look. The thread stays open.'],
    'a key' => [fn (Thread $thread) => ThreadSecretRequest::factory()->create(['thread_id' => $thread->id]), 'Something in it needs a look. The thread stays open.'],
    'a paused turn' => [fn (Thread $thread) => TaskRun::query()->where('thread_id', $thread->id)->update(['turn_state' => TurnState::StoppedByGuard]), 'Something in it needs a look. The thread stays open.'],
    'a move to a computer' => [fn (Thread $thread) => $thread->update(['owner_side' => ThreadOwnerSide::Device]), 'Something in it needs a look. The thread stays open.'],
    'a held step in a sub-thread' => [fn (Thread $thread) => StepHold::factory()->create(['thread_id' => Thread::factory()->child($thread)->create()->id]), 'Something in it needs a look. The thread stays open.'],
    'a close by hand' => [fn (Thread $thread) => $thread->update(['status' => ThreadStatus::Closed]), null],
]);

test('many threads close one in each turn of the queue, and the ones that wait stay out of the list', function () {
    app()->instance(SandboxManager::class, new FakeSandboxManager);
    Queue::fake([CloseQuietErrorThreadsJob::class]);
    $threads = [errorThread(), errorThread()];
    $this->actingAs($this->jane)->post(route('observations.close'), ['threads' => array_column($threads, 'public_id')]);
    $job = Queue::pushed(CloseQuietErrorThreadsJob::class)->sole();

    // The queue was busy for almost as long as a run may be silent.
    $this->travel(10)->minutes();
    $job->handle();
    $this->travel(10)->minutes();

    expect($threads[0]->refresh()->status)->toBe(ThreadStatus::Closed)
        ->and($threads[1]->refresh()->status)->toBe(ThreadStatus::Open)
        ->and(errorSections($this->jane))->toBe([]);

    Queue::pushed(CloseQuietErrorThreadsJob::class)->last()->handle();

    expect($threads[1]->refresh()->status)->toBe(ThreadStatus::Closed);
    Queue::assertPushed(CloseQuietErrorThreadsJob::class, 2);
});

test('a close that takes too long does not stop the ones after it', function () {
    Queue::fake([CloseQuietErrorThreadsJob::class]);
    $threads = [errorThread(), errorThread()];
    $this->actingAs($this->jane)->post(route('observations.close'), ['threads' => array_column($threads, 'public_id')]);

    Queue::pushed(CloseQuietErrorThreadsJob::class)->sole()->failed(null);

    expect(ActionRun::query()->orderBy('id')->pluck('status')->all())->toBe(['failed', 'pending'])
        ->and(errorSections($this->jane))->toBe([$threads[0]->public_id => 'nothing']);
    Queue::assertPushed(CloseQuietErrorThreadsJob::class, 2);
});

test('closing costs the same number of queries for 1 error and for 10', function () {
    Queue::fake([CloseQuietErrorThreadsJob::class]);
    $count = function (int $threads): int {
        $ids = array_map(fn (): string => errorThread()->public_id, range(1, $threads));
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($this->jane)->post(route('observations.close'), ['threads' => $ids])->assertSessionHas('success');

        return count(DB::getQueryLog());
    };
    $count(1);

    expect($count(10))->toBe($count(1));
});
