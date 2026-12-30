<?php

use App\DataTransferObjects\ThreadMessageInput;
use App\Enums\MessageDelivery;
use App\Enums\TaskStatus;
use App\Enums\ThreadListFilter;
use App\Enums\ThreadOwnerSide;
use App\Enums\ThreadState;
use App\Events\ThreadListChanged;
use App\Jobs\RecordThreadStatesJob;
use App\Models\Device;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\ThreadSnooze;
use App\Models\ThreadStar;
use App\Models\ThreadView;
use App\Models\ThreadViewerState;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\ThreadList;
use App\Services\Threads\ThreadMessageSender;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $this->withoutVite();
    $this->user = User::factory()->create(['github_login' => 'alex']);
    $this->thread = Thread::factory()->create(['created_by_user_id' => $this->user->id, 'last_activity_at' => now()]);
});

function listsSnoozeSidebar(User $user, ThreadListFilter $filter = ThreadListFilter::Mine): array
{
    return ThreadList::for($user, $filter, withSidebarExtras: true);
}

function listsAskForReview(Thread $thread): void
{
    ThreadRepository::factory()->create([
        'thread_id' => $thread->id,
        'pull_request_state' => 'open',
        'pull_request_number' => 417,
        'pull_request_url' => 'https://github.com/acme/widgets/pull/417',
        'pull_request_mergeable_state' => 'clean',
        'ci_status' => 'passing',
    ]);
}

function listsRecordSnoozeStates(Thread $thread): void
{
    app()->call([new RecordThreadStatesJob($thread->id), 'handle']);
}

it('moves a thread to the snoozed rows of the person who snoozed it, and of nobody else', function () {
    $until = now()->addDays(3)->startOfHour();
    ThreadStar::factory()->create(['user_id' => $this->user->id, 'thread_id' => $this->thread->id]);

    $this->actingAs($this->user)->post(route('threads.snooze.store', $this->thread), ['until' => $until->toIso8601String()])->assertRedirect();

    $mine = listsSnoozeSidebar($this->user);
    expect(array_column($mine['snoozed'], 'id'))->toBe([$this->thread->public_id])
        ->and($mine['snoozed'][0]['snoozedUntil'])->toBe($until->toIso8601String())
        ->and([...$mine['starred'], ...$mine['needsYou'], ...$mine['threads']])->toBe([]);

    $theirs = listsSnoozeSidebar(User::factory()->create(), ThreadListFilter::Everyone);
    expect($theirs)->not->toHaveKey('snoozed')
        ->and(array_column($theirs['threads'], 'id'))->toBe([$this->thread->public_id]);
});

it('stores the moment of a time zone other than the one of the server', function () {
    $this->freezeTime();
    $until = now()->addDays(2)->setTimezone('America/New_York');

    $this->actingAs($this->user)->post(route('threads.snooze.store', $this->thread), ['until' => $until->toIso8601String()])->assertRedirect();

    expect(ThreadSnooze::query()->sole()->snoozed_until->timestamp)->toBe($until->timestamp);
});

it('keeps one snooze when the day changes, and wakes at once', function () {
    $this->actingAs($this->user);
    $this->post(route('threads.snooze.store', $this->thread), ['until' => now()->addDay()->toIso8601String()]);
    $this->post(route('threads.snooze.store', $this->thread), ['until' => now()->addWeek()->toIso8601String()]);
    expect(ThreadSnooze::query()->sole()->snoozed_until->isAfter(now()->addDays(6)))->toBeTrue();

    $this->delete(route('threads.snooze.destroy', $this->thread))->assertRedirect();

    expect(ThreadSnooze::query()->count())->toBe(0)
        ->and(listsSnoozeSidebar($this->user))->not->toHaveKey('snoozed');
});

it('refuses a day that is not ahead, and one too far ahead', function (?string $until) {
    $this->actingAs($this->user)->post(route('threads.snooze.store', $this->thread), ['until' => $until])
        ->assertSessionHasErrors(['until' => 'Pick a later time, within five years.']);
})->with(['none' => null, 'no date' => 'when it rains', 'past' => '-1 day', 'far' => '+6 years']);

it('refuses a sub-thread and a closed thread', function () {
    $child = Thread::factory()->child($this->thread)->create();
    $closed = Thread::factory()->closed()->create(['created_by_user_id' => $this->user->id]);

    foreach ([$child, $closed] as $thread) {
        $this->actingAs($this->user)->post(route('threads.snooze.store', $thread), ['until' => now()->addDay()->toIso8601String()])->assertUnprocessable();
    }
});

it('sorts the snoozed rows by the day they come back', function () {
    $soon = Thread::factory()->create(['created_by_user_id' => $this->user->id]);
    ThreadSnooze::factory()->create(['user_id' => $this->user->id, 'thread_id' => $this->thread->id, 'snoozed_until' => now()->addWeek()]);
    ThreadSnooze::factory()->create(['user_id' => $this->user->id, 'thread_id' => $soon->id, 'snoozed_until' => now()->addDay()]);

    expect(array_column(listsSnoozeSidebar($this->user)['snoozed'], 'id'))->toBe([$soon->public_id, $this->thread->public_id]);
});

it('leaves a snoozed thread out of the badge on every tab of the sidebar, and in the lists of the apps', function () {
    listsAskForReview($this->thread);
    expect(listsSnoozeSidebar($this->user)['attentionCount'])->toBe(1);

    ThreadSnooze::factory()->create(['user_id' => $this->user->id, 'thread_id' => $this->thread->id]);

    expect(listsSnoozeSidebar($this->user)['attentionCount'])->toBe(0)
        ->and(listsSnoozeSidebar($this->user, ThreadListFilter::Everyone)['attentionCount'])->toBe(0)
        ->and(listsSnoozeSidebar($this->user, ThreadListFilter::Closed)['attentionCount'])->toBe(0);

    $app = ThreadList::for($this->user);
    expect($app['attentionCount'])->toBe(1)
        ->and(array_column($app['threads'], 'id'))->toBe([$this->thread->public_id])
        ->and($app)->not->toHaveKey('snoozed');
});

it('does not count a snoozed failure with the others of its title', function () {
    $threads = Thread::factory()->count(2)->create(['created_by_user_id' => $this->user->id, 'title' => 'Nightly import']);
    $threads->each(fn (Thread $thread) => YakTask::factory()->create(['thread_id' => $thread->id, 'status' => TaskStatus::Failed]));
    ThreadSnooze::factory()->create(['user_id' => $this->user->id, 'thread_id' => $threads[0]->id]);

    $list = listsSnoozeSidebar($this->user);

    expect(array_column($list['snoozed'], 'id'))->toBe([$threads[0]->public_id])
        ->and(collect([...$list['needsYou'], ...$list['threads']])->firstWhere('id', $threads[1]->public_id)['failureCount'])->toBe(1);
});

it('comes back unread on the day, and says so until the person has looked', function () {
    ThreadView::factory()->create(['user_id' => $this->user->id, 'thread_id' => $this->thread->id, 'last_seen_at' => now()]);
    ThreadSnooze::factory()->create(['user_id' => $this->user->id, 'thread_id' => $this->thread->id, 'snoozed_until' => now()->addDays(3)]);

    $this->travel(4)->days();

    $list = listsSnoozeSidebar($this->user);
    expect($list)->not->toHaveKey('snoozed')
        ->and($list['threads'][0])->toMatchArray(['isUnread' => true, 'stateLine' => 'Back from snooze'])
        ->and($list['threads'][0])->not->toHaveKey('snoozedUntil');

    ThreadView::markSeen($this->user, $this->thread);

    expect(listsSnoozeSidebar($this->user)['threads'][0])->toMatchArray(['isUnread' => false, 'stateLine' => null]);
});

it('wakes early when the thread newly needs the person, and stays awake', function () {
    listsRecordSnoozeStates($this->thread);
    ThreadSnooze::factory()->create(['user_id' => $this->user->id, 'thread_id' => $this->thread->id]);
    listsRecordSnoozeStates($this->thread);
    expect(ThreadSnooze::query()->count())->toBe(1);

    listsAskForReview($this->thread);
    listsRecordSnoozeStates($this->thread);

    expect(ThreadSnooze::query()->count())->toBe(0);
});

it('wakes when the person writes in the thread, and not when an agent does', function () {
    Queue::fake();
    YakTask::factory()->create(['thread_id' => $this->thread->id, 'repo' => 'unknown', 'started_by_user_id' => $this->user->id]);
    $this->thread->forceFill(['repo' => 'unknown'])->save();
    ThreadSnooze::factory()->create(['user_id' => $this->user->id, 'thread_id' => $this->thread->id]);
    $send = fn (string $source) => app(ThreadMessageSender::class)->send($this->thread->refresh(), $this->user, new ThreadMessageInput('Go on', null, null, null, MessageDelivery::Steer, null, source: $source, queueWithoutRepository: true));

    $send('agent');
    expect(ThreadSnooze::query()->count())->toBe(1);

    $send(ThreadMessageInput::FROM_PERSON);
    expect(ThreadSnooze::query()->count())->toBe(0);
});

it('sleeps on when the thread already asked for the same when it was snoozed', function () {
    listsAskForReview($this->thread);
    listsRecordSnoozeStates($this->thread);
    ThreadSnooze::factory()->create(['user_id' => $this->user->id, 'thread_id' => $this->thread->id]);

    listsRecordSnoozeStates($this->thread);

    expect(ThreadSnooze::query()->count())->toBe(1);
});

it('sleeps through a trip to a computer, unless something new waits after it', function (?string $news, int $snoozes) {
    listsAskForReview($this->thread);
    listsRecordSnoozeStates($this->thread);
    ThreadSnooze::factory()->create(['user_id' => $this->user->id, 'thread_id' => $this->thread->id]);
    $this->travel(1)->minutes();
    $device = Device::factory()->forUser($this->user)->create();
    $this->thread->forceFill(['owner_side' => ThreadOwnerSide::Device, 'owner_device_id' => $device->id, 'owner_changed_at' => now()])->save();
    listsRecordSnoozeStates($this->thread);
    expect(ThreadViewerState::query()->where('user_id', $this->user->id)->sole()->state)->toBe(ThreadState::Teleported);

    $this->travel(5)->minutes();
    if ($news === 'pull request') {
        $this->thread->update(['last_pull_request_event_at' => now()]);
    } elseif ($news === 'question') {
        YakTask::factory()->withClarificationQuestions()->create(['thread_id' => $this->thread->id, 'status' => TaskStatus::AwaitingClarification, 'started_by_user_id' => $this->user->id]);
    }
    $this->thread->forceFill(['owner_side' => ThreadOwnerSide::Yak, 'owner_device_id' => null, 'owner_changed_at' => now()])->save();
    listsRecordSnoozeStates($this->thread);

    expect(ThreadViewerState::query()->where('user_id', $this->user->id)->sole()->state)->toBe($news === 'question' ? ThreadState::NeedsYou : ThreadState::ReviewForYou)
        ->and(ThreadSnooze::query()->count())->toBe($snoozes);
})->with(['nothing new' => [null, 1], 'the pull request moved' => ['pull request', 0], 'a question' => ['question', 0]]);

it('tells only the person who snoozed', function () {
    Event::fake([ThreadListChanged::class]);

    ThreadSnooze::factory()->create(['user_id' => $this->user->id, 'thread_id' => $this->thread->id]);

    Event::assertDispatchedTimes(ThreadListChanged::class, 1);
    Event::assertDispatched(ThreadListChanged::class, fn (ThreadListChanged $event) => $event->userId === $this->user->id);
});

it('tells the thread page until when it sleeps', function () {
    $snooze = ThreadSnooze::factory()->create(['user_id' => $this->user->id, 'thread_id' => $this->thread->id]);

    $this->actingAs($this->user)->get(route('threads.show', $this->thread))
        ->assertInertia(fn ($page) => $page->where('thread.snoozedUntil', $snooze->refresh()->snoozed_until->toIso8601String()));

    $this->travel(4)->days();

    $this->get(route('threads.show', $this->thread))->assertInertia(fn ($page) => $page->missing('thread.snoozedUntil'));
});

it('answers 404 to a snooze or a wake of a private thread of somebody else', function () {
    $thread = Thread::factory()->private(User::factory()->create())->create();
    ThreadSnooze::factory()->create(['user_id' => $this->user->id, 'thread_id' => $thread->id]);
    $this->actingAs($this->user);

    $this->post(route('threads.snooze.store', $thread), ['until' => now()->addYear()->toIso8601String()])->assertNotFound();
    $this->delete(route('threads.snooze.destroy', $thread))->assertNotFound();

    expect(ThreadSnooze::query()->sole()->snoozed_until->isBefore(now()->addMonths(6)))->toBeTrue();
});
