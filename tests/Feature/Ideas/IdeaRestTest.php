<?php

use App\DataTransferObjects\ThreadMessageInput;
use App\Enums\IdeaState;
use App\Enums\MessageDelivery;
use App\Enums\ThreadListFilter;
use App\Enums\ThreadVisibility;
use App\Jobs\RecordThreadStatesJob;
use App\Models\Artifact;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadViewerState;
use App\Models\User;
use App\Models\YakTask;
use App\Services\ClarificationAnswerSubmitter;
use App\Services\Push\ThreadPush;
use App\Services\Threads\ThreadComments;
use App\Services\Threads\ThreadFactory;
use App\Services\Threads\ThreadList;
use App\Services\Threads\ThreadMessageSender;
use Illuminate\Support\Facades\Queue;
use Inertia\Inertia;

require_once __DIR__ . '/../../Support/AppApiHelpers.php';

beforeEach(function () {
    Queue::fake();
    $this->withoutVite();
    $this->jane = User::factory()->create(['name' => 'Jane Cooper']);
    $this->priya = User::factory()->create(['name' => 'Priya Shah']);
    $this->idea = Thread::factory()->idea($this->jane)->create(['title' => 'Offline maps', 'visibility' => ThreadVisibility::Team]);
    $this->change = fn (array $data, ?User $by = null) => $this->actingAs($by ?? $this->jane)->put(route('threads.idea.update', $this->idea), $data);
    $this->state = fn (): IdeaState => IdeaState::of($this->idea->refresh());
});

/** The ids that the sidebar of a person lists on Mine. */
function stackViewSidebarOf(User $person, ?string $search = null): array
{
    $list = ThreadList::for($person, ThreadListFilter::Mine, $search);

    return array_column([...$list['needsYou'], ...$list['threads'], ...$list['starred']], 'id');
}

it('wakes at the start of the day where the person is', function (string $zone, string $before, string $after) {
    $this->travelTo('2026-02-20 12:00:00');
    ($this->change)(['action' => 'rest', 'until' => '2026-03-01', 'timezone' => $zone])->assertSessionHasNoErrors()->assertRedirect();

    $this->travelTo($before);
    expect(($this->state)())->toBe(IdeaState::Resting);
    $this->actingAs($this->jane)->get(route('ideas'))->assertInertia(fn ($page) => $page->where('awake', [])->where('ideas.data.0.rest.until', '2026-03-01')->missing('hasAwakeIdea'));

    $this->travelTo($after);
    expect(($this->state)())->toBe(IdeaState::Awake);
    $this->get(route('ideas'))->assertInertia(fn ($page) => $page->where('awake.0.title', 'Offline maps')->where('ideas.data', [])->where('hasAwakeIdea', true));
})->with([
    'Auckland, 13 hours ahead' => ['Pacific/Auckland', '2026-02-28 10:59:59', '2026-02-28 11:00:00'],
    'Los Angeles, 8 hours behind' => ['America/Los_Angeles', '2026-03-01 07:59:59', '2026-03-01 08:00:00'],
]);

it('takes only a day after today where the person is', function () {
    // It is already March 2 in Auckland.
    $this->travelTo('2026-03-01 12:00:00');

    ($this->change)(['action' => 'rest', 'until' => '2026-03-02', 'timezone' => 'Pacific/Auckland'])->assertSessionHasErrors('until');
    ($this->change)(['action' => 'rest', 'until' => '2026-03-03', 'timezone' => 'Pacific/Auckland'])->assertSessionHasNoErrors();
    ($this->change)(['action' => 'rest', 'until' => 'soon', 'timezone' => 'UTC'])->assertSessionHasErrors('until');
    ($this->change)(['action' => 'rest', 'until' => '2040-01-01', 'timezone' => 'UTC'])->assertSessionHasErrors('until');
    ($this->change)(['action' => 'rest', 'until' => '2026-04-01'])->assertSessionHasErrors('timezone');
    ($this->change)(['action' => 'rest', 'until' => '2026-04-01', 'timezone' => 'Mars/Base'])->assertSessionHasErrors('timezone');
    ($this->change)(['action' => 'sleep'])->assertSessionHasErrors('action');
});

it('knows the time zone a browser reports, also by its old name', function (string $zone, string $wakesAt) {
    $this->travelTo('2026-02-20 12:00:00');

    ($this->change)(['action' => 'rest', 'until' => '2026-03-01', 'timezone' => $zone])->assertSessionHasNoErrors();

    expect($this->idea->refresh()->idea_wakes_at->toDateTimeString())->toBe($wakesAt);
})->with([
    'India' => ['Asia/Calcutta', '2026-02-28 18:30:00'],
    'Ukraine' => ['Europe/Kiev', '2026-02-28 22:00:00'],
    'UTC' => ['UTC', '2026-03-01 00:00:00'],
    'a fixed offset' => ['Etc/GMT+5', '2026-03-01 05:00:00'],
]);

it('opens a woken idea and ends its rest', function () {
    $this->idea->update(['idea_rested_at' => now()->subMonth(), 'idea_rested_by_user_id' => $this->jane->id, 'idea_rests_until' => now()->toDateString(), 'idea_wakes_at' => now()->startOfDay()]);

    ($this->change)(['action' => 'open'])->assertRedirect(route('threads.show', $this->idea));

    expect(($this->state)())->toBe(IdeaState::Growing)->and($this->idea->idea_rests_until)->toBeNull();
});

it('ends a rest without a day when the person who set it opens the thread, and at no other look', function () {
    ($this->change)(['action' => 'rest'])->assertSessionHasNoErrors();
    $see = fn (User $person, array $data = []) => $this->actingAs($person)->post(route('threads.seen', $this->idea), $data)->assertNoContent();

    // Leaving the page posts too, and a teammate only looks.
    $see($this->jane);
    $see($this->priya, ['opened' => true]);
    expect(($this->state)())->toBe(IdeaState::Resting);

    $see($this->jane, ['opened' => true]);
    expect(($this->state)())->toBe(IdeaState::Growing);
});

it('ends the rest when the person opens the idea in the phone app', function () {
    ($this->change)(['action' => 'rest']);

    [, $headers] = phoneWithHeaders(['user_id' => $this->jane->id]);
    $this->postJson(appThreadPath($this->idea, '/seen'), [], $headers)->assertNoContent();

    expect(($this->state)())->toBe(IdeaState::Growing);
});

it('ends the rest when the person opens the thread of an idea whose day has come', function () {
    ($this->change)(['action' => 'rest', 'until' => now()->addWeek()->toDateString(), 'timezone' => 'UTC']);
    $this->travel(8)->days();
    expect(($this->state)())->toBe(IdeaState::Awake);

    $this->actingAs($this->priya)->post(route('threads.seen', $this->idea), ['opened' => true]);
    expect(($this->state)())->toBe(IdeaState::Awake);

    $this->actingAs($this->jane)->post(route('threads.seen', $this->idea), ['opened' => true]);
    expect(($this->state)())->toBe(IdeaState::Growing);
});

it('keeps resting when the person looks before the day', function () {
    ($this->change)(['action' => 'rest', 'until' => now()->addWeek()->toDateString(), 'timezone' => 'UTC']);

    $this->actingAs($this->jane)->post(route('threads.seen', $this->idea), ['opened' => true]);

    expect(($this->state)())->toBe(IdeaState::Resting);
});

it('ends the rest when somebody comments', function () {
    ($this->change)(['action' => 'rest']);

    app(ThreadComments::class)->add($this->idea->refresh(), $this->priya, 'I need this too.');

    expect(($this->state)())->toBe(IdeaState::Growing);
});

it('ends the rest when somebody writes in a sub-thread, and not when they only look at it', function () {
    ($this->change)(['action' => 'rest']);
    $child = Thread::factory()->child($this->idea->refresh())->create();

    $this->actingAs($this->jane)->post(route('threads.seen', $child), ['opened' => true])->assertNoContent();
    expect(($this->state)())->toBe(IdeaState::Resting);

    app(ThreadComments::class)->add($child->refresh(), $this->jane, 'Try a smaller one.');
    expect(($this->state)())->toBe(IdeaState::Growing);
});

it('ends the rest when a person writes, and not when an agent does', function () {
    ($this->change)(['action' => 'rest']);
    $this->idea->refresh()->forceFill(['repo' => 'unknown'])->save();
    YakTask::factory()->create(['thread_id' => $this->idea->id, 'repo' => 'unknown', 'started_by_user_id' => $this->jane->id]);
    $send = fn (string $source) => app(ThreadMessageSender::class)->send($this->idea->refresh(), $this->priya, new ThreadMessageInput('Show it on a phone', null, null, null, MessageDelivery::Steer, null, source: $source, queueWithoutRepository: true));

    $send('agent');
    expect(($this->state)())->toBe(IdeaState::Resting);

    $send(ThreadMessageInput::FROM_PERSON);
    expect(($this->state)())->toBe(IdeaState::Growing);
});

it('ends the rest when a person answers a question, and not when an agent does', function (string $via, IdeaState $expected) {
    ($this->change)(['action' => 'rest']);
    $task = YakTask::factory()->withClarificationQuestions()->create(['thread_id' => $this->idea->id]);

    expect(app(ClarificationAnswerSubmitter::class)->submit($task, ['scope' => ['choices' => ['Small'], 'other' => null]], null, 'Jane Cooper', $via, $this->jane))->toBeTrue();

    expect(($this->state)())->toBe($expected);
})->with(['a person' => ['dashboard', IdeaState::Growing], 'an agent' => ['agent', IdeaState::Resting]]);

it('lets an idea go and brings it back as it was, and deletes nothing', function () {
    ($this->change)(['action' => 'rest']);
    ($this->change)(['action' => 'let_go'])->assertRedirect();

    expect(($this->state)())->toBe(IdeaState::LetGo);
    $this->get(route('ideas'))->assertInertia(fn ($page) => $page->where('ideas.data', [])->where('letGoCount', 1)->reloadOnly('letGo', fn ($reload) => $reload->where('letGo.0.title', 'Offline maps')));

    ($this->change)(['action' => 'bring_back']);
    expect(($this->state)())->toBe(IdeaState::Resting);
});

it('brings a let-go idea back when somebody writes in it, and not when they only look', function () {
    ($this->change)(['action' => 'let_go']);
    $this->actingAs($this->jane)->post(route('threads.seen', $this->idea), ['opened' => true]);
    expect(($this->state)())->toBe(IdeaState::LetGo);

    app(ThreadComments::class)->add($this->idea->refresh(), $this->jane, 'Let us try this after all.');
    expect(($this->state)())->toBe(IdeaState::Growing);
});

it('lets everybody who can write change it, and hides the rest of the threads', function () {
    ($this->change)(['action' => 'rest'], $this->priya)->assertRedirect();
    expect($this->idea->refresh()->idea_rested_by_user_id)->toBe($this->priya->id);
    $this->actingAs($this->jane)->get(route('ideas'))->assertInertia(fn ($page) => $page->where('ideas.data.0.rest.byName', 'Priya Shah')->where('ideas.data.0.rest.isMine', false));

    $this->idea->update(['visibility' => ThreadVisibility::Private]);
    ($this->change)(['action' => 'let_go'], $this->priya)->assertNotFound();
    expect(($this->state)())->toBe(IdeaState::Resting);

    $change = Thread::factory()->create(['owner_user_id' => $this->jane->id]);
    $this->actingAs($this->jane)->put(route('threads.idea.update', $change), ['action' => 'let_go'])->assertNotFound();
});

it('keeps growing ideas in the sidebar and leaves out the resting and let-go ones', function () {
    expect(stackViewSidebarOf($this->jane))->toBe([$this->idea->public_id]);

    ($this->change)(['action' => 'rest', 'until' => now()->addWeek()->toDateString(), 'timezone' => 'UTC']);
    expect(stackViewSidebarOf($this->jane))->toBe([])->and(stackViewSidebarOf($this->jane, 'offline'))->toBe([$this->idea->public_id]);

    $this->travel(8)->days();
    expect(stackViewSidebarOf($this->jane))->toBe([$this->idea->public_id]);

    ($this->change)(['action' => 'let_go']);
    expect(stackViewSidebarOf($this->jane))->toBe([]);
});

it('shows a resting idea that asks something as needing the person', function () {
    ($this->change)(['action' => 'rest']);
    $this->idea->refresh()->update(['open_questions' => [['id' => 'q1', 'userId' => $this->jane->id, 'runId' => null, 'questions' => [['text' => 'Which one?', 'options' => []]]]]]);

    $list = ThreadList::for($this->jane);
    expect(array_column($list['needsYou'], 'id'))->toBe([$this->idea->public_id])->and($list['needsYouCount'])->toBe(1)->and($list['attentionCount'])->toBe(1);

    ($this->change)(['action' => 'let_go']);
    expect(ThreadList::for($this->jane)['needsYouCount'])->toBe(0);
});

it('keeps a resting idea in the sidebar while its sub-thread asks the person something', function () {
    ($this->change)(['action' => 'rest']);
    $child = Thread::factory()->child($this->idea->refresh())->create(['brief_by_user_id' => $this->jane->id]);
    expect(stackViewSidebarOf($this->jane))->toBe([]);

    $child->update(['open_questions' => [['id' => 'q1', 'userId' => $this->jane->id, 'runId' => null, 'questions' => [['text' => 'Which one?', 'options' => []]]]]]);

    expect(stackViewSidebarOf($this->jane))->toBe([$this->idea->public_id])->and(ThreadList::for($this->jane)['needsYouCount'])->toBe(1);
});

it('tells only the person who asked for the day', function () {
    $this->idea->update(['idea_rested_at' => now()->subMonth(), 'idea_rested_by_user_id' => $this->priya->id, 'idea_rests_until' => now()->toDateString(), 'idea_wakes_at' => now()->startOfDay()]);

    $this->actingAs($this->jane)->get(route('ideas'))->assertInertia(fn ($page) => $page->has('awake', 1)->missing('hasAwakeIdea'));
    $this->actingAs($this->priya)->get(route('ideas'))->assertInertia(fn ($page) => $page->where('hasAwakeIdea', true));

    // A person who lost access hears nothing of it. A real request starts without the shared props of the last one.
    Inertia::flushShared();
    $this->idea->update(['visibility' => ThreadVisibility::Private]);
    $this->actingAs($this->priya)->get(route('ideas'))->assertInertia(fn ($page) => $page->where('awake', [])->missing('hasAwakeIdea'));
});

it('shows no dot for the awake idea that the person opens now, and one while another is awake', function () {
    $awake = ['idea_rested_at' => now()->subMonth(), 'idea_rested_by_user_id' => $this->jane->id, 'idea_rests_until' => now()->toDateString(), 'idea_wakes_at' => now()->startOfDay()];
    $this->idea->update($awake);

    $this->actingAs($this->jane)->get(route('threads.show', $this->idea))->assertInertia(fn ($page) => $page->missing('hasAwakeIdea'));

    Thread::factory()->idea($this->jane)->create($awake);
    $this->get(route('threads.show', $this->idea))->assertInertia(fn ($page) => $page->where('hasAwakeIdea', true));
});

it('sends no push about a quiet idea', function (bool $isIdea, int $pushes) {
    $this->idea->update(['is_idea' => $isIdea, 'last_activity_at' => now()->subMonth(), 'created_by_user_id' => $this->jane->id]);
    $this->jane->update(['dust_after_days' => 7]);
    $state = ThreadList::rowFor($this->jane, $this->idea->refresh())['viewerState'];
    ThreadViewerState::query()->where('thread_id', $this->idea->id)->delete();
    ThreadViewerState::query()->create(['thread_id' => $this->idea->id, 'user_id' => $this->jane->id, 'state' => $state, 'is_dusty' => false, 'state_since' => now()->subMonth()]);
    $push = $this->mock(ThreadPush::class);
    $push->shouldReceive('send')->times($pushes);

    (new RecordThreadStatesJob($this->idea->id))->handle($push);
})->with(['an idea' => [true, 0], 'another thread' => [false, 1]]);

it('goes on in the new thread after /clear, and the page lists it once', function () {
    $task = YakTask::factory()->create(['thread_id' => $this->idea->id, 'repo' => $this->idea->repo, 'started_by_user_id' => $this->jane->id]);
    Artifact::factory()->shared('idea-cover.png')->create(['yak_task_id' => $task->id]);

    $next = app(ThreadFactory::class)->continuing($this->idea, $task);

    $this->actingAs($this->jane)->get(route('ideas'))->assertInertia(fn ($page) => $page->has('ideas.data', 1)->where('ideas.data.0.id', $next->public_id)->whereNot('ideas.data.0.coverUrl', null));
});

it('becomes a change of the repository it moves to', function () {
    Repository::factory()->create(['slug' => 'acme/widgets']);
    $task = YakTask::factory()->create(['thread_id' => $this->idea->id, 'repo' => $this->idea->repo]);
    $moved = app(ThreadFactory::class)->moved($this->idea, $task, 'acme/widgets');

    expect($moved->is_idea)->toBeFalse()->and($moved->continued_from_thread_id)->toBe($this->idea->id)->and($this->idea->refresh()->is_idea)->toBeFalse();
});

it('does not let a person who cannot see the idea end its rest by opening it', function (bool $isPhone) {
    ($this->change)(['action' => 'rest']);
    $this->idea->update(['visibility' => ThreadVisibility::Private, 'idea_rested_by_user_id' => null]);

    if ($isPhone) {
        [, $headers] = phoneWithHeaders(['user_id' => $this->priya->id]);
        $this->postJson(appThreadPath($this->idea, '/seen'), [], $headers)->assertNotFound();
    } else {
        $this->actingAs($this->priya)->post(route('threads.seen', $this->idea), ['opened' => true])->assertNotFound();
    }

    expect(($this->state)())->toBe(IdeaState::Resting);
})->with(['the web page' => [false], 'the phone app' => [true]]);
