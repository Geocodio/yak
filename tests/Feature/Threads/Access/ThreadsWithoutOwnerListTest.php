<?php

use App\Enums\RepositoryPermission;
use App\Enums\StackThreadMessageKind;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadListFilter;
use App\Enums\ThreadSource;
use App\Enums\ThreadState;
use App\Enums\ThreadVisibility;
use App\Enums\TurnState;
use App\Jobs\RecordThreadStatesJob;
use App\Models\Repository;
use App\Models\StackThreadMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\ThreadRepository;
use App\Models\ThreadShare;
use App\Models\ThreadViewerState;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\ThreadList;
use App\Services\Threads\ThreadShowChanged;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;

/*
 * Threads that Yak started and nobody owns: the group without an owner in Mine, the "No owner" filter, and claiming one.
 */

/** A thread that an automation started and whose first turn ended. */
function automationThread(TurnState $turn = TurnState::Completed, array $task = [], array $thread = []): Thread
{
    $created = Thread::factory()->create(['source' => ThreadSource::Automation, 'last_activity_at' => now()->subHour(), ...$thread]);
    $request = YakTask::factory()->create(['thread_id' => $created->id, 'started_by_user_id' => null, 'status' => TaskStatus::Success, ...$task]);
    TaskRun::factory()->create(['yak_task_id' => $request->id, 'thread_id' => $created->id, 'turn_state' => $turn, 'driver_user_id' => null, 'finished_at' => $turn === TurnState::Completed ? now()->subHour() : null]);

    return $created;
}

function ownerlessWithPullRequest(Thread $thread, string $ciStatus): Thread
{
    ThreadRepository::factory()->create([
        'thread_id' => $thread->id, 'repo' => $thread->repo, 'pull_request_number' => 7, 'pull_request_url' => "https://github.com/acme/widgets/pull/{$thread->id}",
        'pull_request_state' => 'open', 'ci_status' => $ciStatus, 'pull_request_mergeable_state' => 'clean',
    ]);

    return $thread;
}

/** @return array<string, string> the line of each thread in the group, by thread id */
function needsOwnerLines(User $user): array
{
    return array_column(ThreadList::for($user, withSidebarExtras: true)['needsOwner'] ?? [], 'stateLine', 'id');
}

beforeEach(function (): void {
    // The claim test runs the state pass itself; the passes that the factories queue would only cost time.
    Bus::fake([RecordThreadStatesJob::class]);
    $this->jane = User::factory()->create(['name' => 'Jane Cooper']);
    $this->priya = User::factory()->create(['name' => 'Priya Shah']);
});

test('the group lists the threads without an owner that wait for a person, and says for what', function () {
    $asks = automationThread(task: ['status' => TaskStatus::AwaitingClarification]);
    $failed = automationThread(TurnState::Failed, ['status' => TaskStatus::Failed]);
    $blocked = automationThread(thread: ['blocked_reason' => ThreadBlockReason::AccountExpired]);
    $toReview = ownerlessWithPullRequest(automationThread(), 'passing');
    $finished = automationThread();
    $merged = ownerlessWithPullRequest(automationThread(), 'passing');
    $merged->repositories()->update(['pull_request_state' => 'merged', 'pull_request_closed_at' => now()]);

    expect(needsOwnerLines($this->jane))->toEqualCanonicalizing([
        $asks->public_id => 'Asks a question',
        $failed->public_id => 'Failed',
        $blocked->public_id => 'Blocked',
        $toReview->public_id => 'To review',
        $finished->public_id => 'Finished',
        $merged->public_id => 'Merged',
    ])->and(needsOwnerLines($this->priya))->toHaveCount(6);
});

test('a merged thread stays merged with an idle sub-thread that nobody started, in the group and for who claims it', function () {
    $thread = ownerlessWithPullRequest(automationThread(), 'passing');
    $thread->repositories()->update(['pull_request_state' => 'merged', 'pull_request_closed_at' => now()]);
    Thread::factory()->child($thread)->create(['result_summary' => 'Found the cause.']);

    expect(needsOwnerLines($this->jane))->toBe([$thread->public_id => 'Merged']);

    $this->actingAs($this->jane)->post(route('threads.claim', $thread));

    expect(ThreadList::rowFor($this->jane, $thread))->toMatchArray(['viewerState' => 'merged', 'stateLine' => 'Merged'])
        ->and(ThreadList::rowFor($this->priya, $thread))->toMatchArray(['viewerState' => 'merged', 'stateLine' => 'Merged']);
});

test('the group leaves out threads that work, wait for checks, review a pull request, never started or have a person', function () {
    automationThread(TurnState::Running);
    ownerlessWithPullRequest(automationThread(), 'pending');
    automationThread(task: ['mode' => TaskMode::Review]);
    Thread::factory()->create(['source' => ThreadSource::Automation]);
    automationThread(thread: ['owner_user_id' => $this->priya->id]);
    automationThread(thread: ['created_by_user_id' => $this->priya->id]);

    expect(ThreadList::for($this->jane, withSidebarExtras: true))->not->toHaveKey('needsOwner');
});

test('failed threads of one title keep a row each, so each can be claimed', function () {
    $failed = collect(range(1, 3))->map(fn (): Thread => automationThread(TurnState::Failed, ['status' => TaskStatus::Failed], ['title' => 'Nightly import']));

    $this->actingAs($this->jane)->post(route('threads.claim', $failed[0]));

    expect(array_keys(needsOwnerLines($this->jane)))->toEqualCanonicalizing([$failed[1]->public_id, $failed[2]->public_id]);
});

test('the group leaves out a private thread whose owner has no account any more', function () {
    $thread = automationThread(thread: ['visibility' => ThreadVisibility::Private]);
    ThreadShare::factory()->create(['thread_id' => $thread->id, 'user_id' => $this->jane->id]);

    expect(needsOwnerLines($this->jane))->toBe([])
        ->and(array_column(ThreadList::for($this->jane, ThreadListFilter::Everyone)['threads'], 'id'))->toBe([$thread->public_id]);
});

test('a quiet thread leaves the group at the dust setting of the viewer, but a question stays', function () {
    $quiet = ['last_activity_at' => now()->subDays(8)];
    $asks = automationThread(task: ['status' => TaskStatus::AwaitingClarification], thread: $quiet);
    $finished = automationThread(thread: $quiet);
    $this->priya->forceFill(['dust_after_days' => 0])->save();

    expect(array_keys(needsOwnerLines($this->jane)))->toBe([$asks->public_id])
        ->and(array_keys(needsOwnerLines($this->priya->refresh())))->toEqualCanonicalizing([$asks->public_id, $finished->public_id]);
});

test('a quiet thread stays while a sub-thread asks a question, and leaves once that is answered', function (string $kind) {
    $thread = automationThread(thread: ['last_activity_at' => now()->subDays(8)]);
    $child = Thread::factory()->child($thread)->create(['last_activity_at' => now()->subDays(8), 'open_questions' => $kind === 'open question' ? [['id' => 'q1', 'userId' => null, 'runId' => null, 'questions' => [['text' => 'Which one?', 'options' => []]]]] : null]);
    $task = YakTask::factory()->create(['thread_id' => $child->id, 'started_by_user_id' => null, 'status' => $kind === 'parked question' ? TaskStatus::AwaitingClarification : TaskStatus::Success]);
    $message = $kind === 'message' ? StackThreadMessage::factory()->create(['root_thread_id' => $thread->id, 'from_thread_id' => $child->id, 'to_thread_id' => $thread->id, 'kind' => StackThreadMessageKind::Question, 'created_at' => now()->subDays(8)]) : null;

    expect(needsOwnerLines($this->jane))->toBe([$thread->public_id => 'Asks a question']);

    $child->update(['open_questions' => null]);
    YakTask::query()->whereKey($task->id)->toBase()->update(['status' => TaskStatus::Success->value]);
    $message === null || TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $child->id, 'turn_state' => TurnState::Completed, 'started_at' => now()->subDays(7), 'finished_at' => now()->subDays(7)]);
    DB::table('threads')->update(['last_activity_at' => now()->subDays(8)]);

    expect(needsOwnerLines($this->jane))->toBe([]);
})->with(['open question', 'parked question', 'message']);

test('the group looks at the newest 100 threads, also for a person who switched dust off', function () {
    $this->jane->forceFill(['dust_after_days' => 0])->save();
    $oldest = automationThread(thread: ['created_at' => now()->subDay()]);
    collect(range(1, 100))->each(fn () => automationThread());

    expect(needsOwnerLines($this->jane))->toHaveCount(100)->not->toHaveKey($oldest->public_id);
});

test('the counts and the lists of the apps leave out the threads without an owner', function () {
    automationThread(task: ['status' => TaskStatus::AwaitingClarification]);

    $sidebar = ThreadList::for($this->jane, withSidebarExtras: true);

    expect($sidebar['needsYouCount'])->toBe(0)
        ->and($sidebar['attentionCount'])->toBe(0)
        ->and($sidebar['needsYou'])->toBe([])
        ->and(ThreadList::for($this->jane))->not->toHaveKey('needsOwner');
});

test('the group costs the same number of queries for 1 thread and for 5', function () {
    $count = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        ThreadList::for($this->jane, withSidebarExtras: true);

        return count(DB::getQueryLog());
    };
    ownerlessWithPullRequest(automationThread(), 'passing');
    $one = $count();
    collect(range(1, 19))->each(fn () => ownerlessWithPullRequest(automationThread(), 'passing'));

    expect($count())->toBe($one);
});

test('the filter finds every thread without an owner, together with the other filters', function () {
    $working = automationThread(TurnState::Running);
    $review = automationThread(task: ['mode' => TaskMode::Review], thread: ['source' => ThreadSource::Github]);
    automationThread(thread: ['owner_user_id' => $this->priya->id]);
    $ids = fn (array $sources): array => collect(ThreadList::for($this->jane, ThreadListFilter::Everyone, sources: $sources, starters: [ThreadList::NO_OWNER_KEY], withSidebarExtras: true)['threads'])->pluck('id')->all();

    $facets = ThreadList::for($this->jane, ThreadListFilter::Everyone, withSidebarExtras: true)['facets']['starters'];

    expect($ids([]))->toEqualCanonicalizing([$working->public_id, $review->public_id])
        ->and($ids(['github']))->toBe([$review->public_id])
        ->and(end($facets))->toBe(['key' => 'no_owner', 'name' => 'No owner', 'avatarUrl' => null, 'count' => 2])
        // The phone has no place for it among its starters.
        ->and(array_column(ThreadList::for($this->jane, ThreadListFilter::Everyone)['facets']['starters'], 'key'))->not->toContain('no_owner');
});

test('a claimed thread moves to the lists of its owner and leaves the group for everybody', function () {
    $asks = automationThread(task: ['status' => TaskStatus::AwaitingClarification]);
    $failed = automationThread(TurnState::Failed, ['status' => TaskStatus::Failed]);

    foreach ([$asks, $failed] as $thread) {
        $this->actingAs($this->jane)->from('/threads/log')->post(route('threads.claim', $thread))->assertRedirect('/threads/log')->assertSessionMissing('error');
    }

    Bus::assertDispatched(RecordThreadStatesJob::class, fn (RecordThreadStatesJob $job): bool => $job->rootThreadId === $asks->id);
    app()->call([new RecordThreadStatesJob($asks->id), 'handle']);
    $mine = ThreadList::for($this->jane, withSidebarExtras: true);

    expect(ThreadViewerState::query()->where('thread_id', $asks->id)->pluck('state', 'user_id')->all())->toBe([$this->jane->id => ThreadState::NeedsYou])
        ->and($asks->refresh()->owner_user_id)->toBe($this->jane->id)
        ->and(array_column($mine['needsYou'], 'stateLine', 'id'))->toEqualCanonicalizing([$asks->public_id => 'Asked you a question', $failed->public_id => 'Failed'])
        ->and($mine['attentionCount'])->toBe(2)
        ->and($mine)->not->toHaveKey('needsOwner')
        ->and(ThreadList::for($this->priya, withSidebarExtras: true))->not->toHaveKey('needsOwner')
        ->and(ThreadList::for($this->priya, ThreadListFilter::Everyone)['needsYouCount'])->toBe(0);
});

test('a claim makes the open pages of the thread and its sub-threads load again, and a second one only says who was faster', function () {
    $thread = automationThread();
    $child = Thread::factory()->child($thread)->create();
    $keys = fn (): array => [ThreadShowChanged::key($thread->id), ThreadShowChanged::key($child->id)];
    $before = $keys();

    $this->actingAs($this->priya)->post(route('threads.claim', $thread));
    $after = $keys();
    $told = ThreadEvent::query()->whereIn('thread_id', [$thread->id, $child->id])->distinct()->pluck('thread_id');

    $this->actingAs($this->jane)->post(route('threads.claim', $thread))->assertSessionHas('error', 'Priya Shah already claimed this thread.');
    session()->forget('error');
    $this->actingAs($this->priya)->post(route('threads.claim', $thread))->assertSessionMissing('error');

    expect(array_intersect($before, $after))->toBe([])
        ->and($told)->toHaveCount(2)
        ->and($keys())->toBe($after)
        ->and($thread->refresh()->owner_user_id)->toBe($this->priya->id);
});

test('a sub-thread from before the claim that failed or is blocked shows in the group, and then needs the new owner', function (array $child, ?TaskStatus $status, string $line) {
    $thread = automationThread();
    $sub = Thread::factory()->child($thread)->create(['name' => 'api', 'title' => 'Api', ...$child]);
    $status === null || YakTask::factory()->create(['thread_id' => $sub->id, 'started_by_user_id' => null, 'status' => $status]);

    expect(needsOwnerLines($this->jane)[$thread->public_id])->toBe($line);

    $this->actingAs($this->jane)->post(route('threads.claim', $thread));
    $mine = ThreadList::for($this->jane, withSidebarExtras: true);

    expect(array_column($mine['needsYou'], 'id'))->toBe([$thread->public_id])
        ->and($mine['needsYou'][0]['children'][0]['viewerState'])->toBe('needs_you')
        ->and(ThreadList::for($this->priya, ThreadListFilter::Everyone)['needsYouCount'])->toBe(0);
})->with([
    'failed' => [['failure_retries' => 2], TaskStatus::Failed, 'Api: Failed'],
    'blocked' => [['blocked_reason' => ThreadBlockReason::UsageLimit], null, 'Api: Blocked'],
    'blocked on its account' => [['blocked_reason' => ThreadBlockReason::AccountExpired], null, 'Blocked'],
]);

test('a sub-thread that a teammate asked for stays theirs in the thread of its owner', function () {
    $thread = automationThread(thread: ['owner_user_id' => $this->jane->id]);
    $child = Thread::factory()->child($thread)->create(['owner_user_id' => $this->jane->id, 'created_by_user_id' => $this->priya->id]);

    expect(ThreadList::for($this->jane, withSidebarExtras: true)['threads'][0]['children'][0]['viewerState'])->toBe('waiting_on_others')
        ->and(ThreadList::rowFor($this->jane, $child)['viewerState'])->toBe('waiting_on_others')
        ->and(ThreadList::for($this->priya, ThreadListFilter::Everyone)['threads'][0]['children'][0]['viewerState'])->toBe('your_turn');
});

test('a claim makes the open pages of the thread and its sub-threads load again, and a second one does not', function () {
    $thread = automationThread();
    $child = Thread::factory()->child($thread)->create();
    $keys = fn (): array => [ThreadShowChanged::key($thread->id), ThreadShowChanged::key($child->id)];
    $before = $keys();

    $this->actingAs($this->jane)->post(route('threads.claim', $thread));
    $after = $keys();
    $told = ThreadEvent::query()->whereIn('thread_id', [$thread->id, $child->id])->distinct()->pluck('thread_id');
    $this->actingAs($this->priya)->post(route('threads.claim', $thread));

    expect(array_intersect($before, $after))->toBe([])
        ->and($told)->toHaveCount(2)
        ->and($keys())->toBe($after);
});

test('a claim queues a state pass, which records the thread for its new owner', function () {
    $thread = automationThread(task: ['status' => TaskStatus::AwaitingClarification]);
    // Making the thread already queued a pass, which holds the unique lock.
    Cache::lock('laravel_unique_job:' . RecordThreadStatesJob::class . ':' . $thread->id)->forceRelease();
    Bus::fake([RecordThreadStatesJob::class]);

    $this->actingAs($this->jane)->post(route('threads.claim', $thread));

    Bus::assertDispatched(RecordThreadStatesJob::class, fn (RecordThreadStatesJob $job): bool => $job->rootThreadId === $thread->id);

    app()->call([new RecordThreadStatesJob($thread->id), 'handle']);

    expect(ThreadViewerState::query()->where('thread_id', $thread->id)->pluck('state', 'user_id')->all())->toBe([$this->jane->id => ThreadState::NeedsYou]);
});

test('a second claim changes nothing and says who was faster', function () {
    $thread = automationThread();
    $this->actingAs($this->priya)->post(route('threads.claim', $thread));

    $this->actingAs($this->jane)->post(route('threads.claim', $thread))->assertSessionHas('error', 'Priya Shah already claimed this thread.');
    $this->actingAs($this->priya)->post(route('threads.claim', $thread))->assertSessionMissing('error');

    expect($thread->refresh()->owner_user_id)->toBe($this->priya->id);
});

test('a thread that a teammate started is theirs, also while no owner is stored', function () {
    $thread = automationThread(thread: ['source' => ThreadSource::Linear, 'created_by_user_id' => $this->priya->id]);

    $this->actingAs($this->jane)->get(route('threads.show', $thread))->assertInertia(fn (AssertableInertia $page) => $page->missing('thread.canClaim'));
    $this->actingAs($this->jane)->post(route('threads.claim', $thread))->assertSessionHas('error');

    expect($thread->refresh()->owner_user_id)->toBeNull();
});

test('a person who may not see a thread gets the answer of a missing one and cannot claim it', function () {
    config()->set('app.debug', false);
    $private = Thread::factory()->private($this->priya)->create();
    $elsewhere = automationThread(thread: ['repo' => 'acme/secret']);
    askGitHubWhoOpensRepositories();
    letOpen(Repository::factory()->create(['slug' => 'acme/secret']), RepositoryPermission::Write, $this->priya);
    letOpen(Repository::factory()->create(['slug' => $private->repo]), RepositoryPermission::Write, $this->jane, $this->priya);
    $missing = $this->actingAs($this->jane)->post(route('threads.claim', 'missing-thread'))->assertNotFound()->getContent();

    foreach ([$private, $elsewhere] as $thread) {
        $hidden = $this->post(route('threads.claim', $thread))->assertNotFound();

        expect(str_replace($thread->public_id, 'missing-thread', $hidden->getContent()))->toBe($missing);
    }

    expect($private->refresh()->owner_user_id)->toBe($this->priya->id)
        ->and(needsOwnerLines($this->jane))->toBe([]);

    // Threads are read as the signed-in person.
    $this->actingAs($this->priya);

    expect($elsewhere->refresh()->owner_user_id)->toBeNull()
        ->and(needsOwnerLines($this->priya))->toBe([$elsewhere->public_id => 'Finished']);
});

test('the thread page names the owner of a thread that Yak started', function () {
    $thread = automationThread();

    $this->actingAs($this->jane)->get(route('threads.show', $thread))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('thread.canClaim', true)->missing('thread.ownerName'));

    $thread->update(['owner_user_id' => $this->priya->id]);

    $this->actingAs($this->jane)->get(route('threads.show', $thread))
        ->assertInertia(fn (AssertableInertia $page) => $page->missing('thread.canClaim')->where('thread.ownerName', 'Priya Shah'));
});
