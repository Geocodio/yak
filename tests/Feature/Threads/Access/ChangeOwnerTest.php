<?php

use App\Enums\ConnectionAccess;
use App\Enums\CoOwnerRequestStatus;
use App\Enums\DecisionState;
use App\Enums\NeedsYouReason;
use App\Enums\NotificationType;
use App\Enums\RepositoryPermission;
use App\Enums\TaskStatus;
use App\Enums\ThreadListFilter;
use App\Enums\ThreadVisibility;
use App\Enums\TurnState;
use App\Exceptions\ThreadActionRefused;
use App\Jobs\RecordThreadStatesJob;
use App\Models\Artifact;
use App\Models\Connection;
use App\Models\CoOwnerRequest;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadConnectionRequest;
use App\Models\ThreadConnectionUse;
use App\Models\ThreadDecision;
use App\Models\ThreadEvent;
use App\Models\ThreadPlan;
use App\Models\ThreadPlanPart;
use App\Models\ThreadShare;
use App\Models\User;
use App\Models\YakTask;
use App\Services\DirectMessageRecipients;
use App\Services\Push\PushRecipients;
use App\Services\Threads\ThreadList;
use App\Services\Threads\ThreadSharing;
use App\Services\Threads\ThreadWaits;
use Illuminate\Support\Facades\Bus;
use Inertia\Testing\AssertableInertia;

/** A thread that the person started, with one turn that waits for an answer. */
function changeOwnerThread(User $starter, array $attributes = []): Thread
{
    $thread = Thread::factory()->create(['created_by_user_id' => $starter->id, 'owner_user_id' => $starter->id, 'last_activity_at' => now(), ...$attributes]);
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'started_by_user_id' => $starter->id, 'author_user_id' => $starter->id, 'responsible_user_id' => $starter->id, 'status' => TaskStatus::AwaitingClarification]);
    TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => TurnState::Completed, 'driver_user_id' => $starter->id, 'finished_at' => now()]);

    return $thread;
}

/** @return list<string> */
function changeOwnerMine(User $user): array
{
    $list = ThreadList::for($user, ThreadListFilter::Mine);

    return array_column([...$list['needsYou'], ...$list['threads']], 'id');
}

beforeEach(function (): void {
    Bus::fake([RecordThreadStatesJob::class]);
    $this->jane = User::factory()->create(['name' => 'Jane Cooper']);
    $this->priya = User::factory()->create(['name' => 'Priya Shah']);
    $this->sam = User::factory()->create(['name' => 'Sam Lee']);
    $this->handOver = fn (Thread $thread, User $from, User $to) => $this->actingAs($from)->put(route('threads.owner.update', $thread), ['user_id' => $to->id]);
});

it('moves the thread and its sub-threads to the new owner, who is asked and told from then on', function () {
    $thread = changeOwnerThread($this->jane, ['open_questions' => [['id' => 'q1', 'userId' => $this->jane->id, 'runId' => null, 'questions' => [['text' => 'Which one?', 'options' => []]]]]]);
    $child = Thread::factory()->child($thread)->create(['owner_user_id' => $this->jane->id, 'created_by_user_id' => $this->jane->id, 'brief_by_user_id' => $this->jane->id]);

    ($this->handOver)($thread, $this->jane, $this->priya)->assertRedirect()->assertSessionHasNoErrors();

    $thread->refresh();
    $task = $thread->tasks()->firstOrFail();

    expect([$thread->owner_user_id, $child->refresh()->owner_user_id, $thread->created_by_user_id])->toBe([$this->priya->id, $this->priya->id, $this->jane->id])
        ->and([$task->responsible_user_id, $task->responsible_name, $task->started_by_user_id])->toBe([$this->priya->id, 'Priya Shah', $this->jane->id])
        ->and(changeOwnerMine($this->priya))->toBe([$thread->public_id])
        ->and(changeOwnerMine($this->jane))->toBe([])
        ->and(ThreadList::ownerIds($thread))->toBe([$this->priya->id])
        ->and(ThreadWaits::for(collect([$thread]), $this->priya)[$thread->id])->toMatchArray(['isForViewer' => true])
        ->and(ThreadWaits::for(collect([$thread]), $this->jane)[$thread->id])->toMatchArray(['isForViewer' => false, 'text' => 'Asks Priya'])
        ->and($thread->open_questions[0]['userId'])->toBe($this->priya->id)
        ->and(array_column(app(PushRecipients::class)->forTurn($thread->runs()->firstOrFail()), 'id'))->toBe([$this->priya->id])
        ->and(array_column(app(PushRecipients::class)->forClarification($thread), 'id'))->toBe([$this->priya->id]);

    $event = ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'action')->sole();

    expect($event->payload['kind'])->toBe('thread.owner_changed')
        ->and($event->payload['actor']['id'])->toBe($this->jane->id)
        ->and($event->payload['forPerson']['id'])->toBe($this->priya->id);

    $this->actingAs($this->jane)->get(route('threads.show', $thread))->assertInertia(fn (AssertableInertia $page) => $page
        ->where('thread.ownerName', 'Priya Shah')->where('thread.canShare', false));
});

it('leaves everybody who handed it on, and comes back to the starter', function () {
    $thread = changeOwnerThread($this->jane);

    ($this->handOver)($thread, $this->jane, $this->priya);
    ($this->handOver)($thread, $this->priya, $this->sam);

    expect([changeOwnerMine($this->jane), changeOwnerMine($this->priya), changeOwnerMine($this->sam)])->toBe([[], [], [$thread->public_id]]);

    ($this->handOver)($thread, $this->sam, $this->jane);

    expect([changeOwnerMine($this->jane), changeOwnerMine($this->sam)])->toBe([[$thread->public_id], []])
        ->and($thread->refresh()->standInFor($this->jane->id))->toBe($this->jane->id);

    $this->actingAs($this->jane)->get(route('threads.show', $thread))->assertInertia(fn (AssertableInertia $page) => $page->missing('thread.ownerName'));
});

it('gives the thread back to the people of it when the new owner is gone, or an earlier one owns it again', function () {
    $thread = changeOwnerThread($this->jane);
    ($this->handOver)($thread, $this->jane, $this->priya);

    // A private teleport to a computer makes its person the owner without a handover.
    $thread->refresh()->update(['owner_user_id' => $this->jane->id]);

    expect(changeOwnerMine($this->jane))->toBe([$thread->public_id])->and(ThreadList::ownerIds($thread->refresh()))->toBe([$this->jane->id]);

    $thread->update(['owner_user_id' => $this->priya->id]);
    $this->priya->delete();

    expect(changeOwnerMine($this->jane))->toBe([$thread->public_id])->and(ThreadList::ownerIds($thread->refresh()))->toBe([$this->jane->id]);
});

it('keeps the thread with a starter who did not hand it on', function () {
    $thread = changeOwnerThread($this->jane, ['owner_user_id' => $this->priya->id]);

    ($this->handOver)($thread, $this->priya, $this->sam)->assertRedirect();

    expect($thread->refresh()->former_owner_ids)->toBe([$this->priya->id])
        ->and([changeOwnerMine($this->jane), changeOwnerMine($this->priya), changeOwnerMine($this->sam)])->toBe([[$thread->public_id], [], [$thread->public_id]]);
});

it('is for the owner, and for anybody while nobody owns a team thread', function () {
    $thread = changeOwnerThread($this->jane);
    $private = Thread::factory()->private($this->jane)->create();
    // The starter is known, but no owner is stored.
    $unstored = changeOwnerThread($this->jane, ['owner_user_id' => null]);
    $ownerless = Thread::factory()->create(['owner_user_id' => null, 'created_by_user_id' => null]);

    ($this->handOver)($thread, $this->sam, $this->priya)->assertForbidden();
    ($this->handOver)($private, $this->sam, $this->priya)->assertNotFound();
    ($this->handOver)($unstored, $this->sam, $this->priya)->assertForbidden();
    $this->actingAs($this->sam)->get(route('threads.show', $unstored))->assertInertia(fn (AssertableInertia $page) => $page->where('thread.canAssignOwner', false));
    $this->actingAs($this->jane)->get(route('threads.show', $unstored))->assertInertia(fn (AssertableInertia $page) => $page->missing('thread.canAssignOwner'));
    ($this->handOver)($unstored, $this->jane, $this->priya)->assertRedirect();
    ($this->handOver)($ownerless, $this->sam, $this->priya)->assertRedirect();

    expect([$thread->refresh()->owner_user_id, $private->refresh()->owner_user_id, $unstored->refresh()->owner_user_id, $ownerless->refresh()->owner_user_id])->toBe([$this->jane->id, $this->jane->id, $this->priya->id, $this->priya->id]);
});

it('keeps a co-owner who took on the change as the responsible person', function () {
    $thread = changeOwnerThread($this->jane);
    $thread->tasks()->firstOrFail()->update(['responsible_user_id' => $this->sam->id, 'responsible_name' => 'Sam Lee']);

    ($this->handOver)($thread, $this->jane, $this->priya);

    expect($thread->tasks()->firstOrFail()->responsible_user_id)->toBe($this->sam->id);
});

it('makes the new owner responsible for a thread that Yak started, unless a co-owner took it on', function () {
    $defaultPerson = User::factory()->create();
    $start = function (User $responsible): Thread {
        $thread = Thread::factory()->create(['owner_user_id' => null, 'created_by_user_id' => null]);
        YakTask::factory()->create(['thread_id' => $thread->id, 'source' => 'sentry', 'started_by_user_id' => null, 'responsible_user_id' => $responsible->id]);

        return $thread;
    };
    [$alert, $approved, $continued] = [$start($defaultPerson), $start($this->sam), $start($this->sam)];
    // A cleared thread goes on in a new one, and the approval stays on the task of the old one.
    $continued->update(['continued_from_thread_id' => $approved->id]);
    CoOwnerRequest::factory()->create(['task_id' => $approved->tasks()->firstOrFail()->id, 'status' => CoOwnerRequestStatus::Approved, 'decided_by_user_id' => $this->sam->id]);

    ($this->handOver)($alert, $this->jane, $this->priya);
    ($this->handOver)($approved, $this->jane, $this->priya);
    ($this->handOver)($continued, $this->jane, $this->priya);

    expect($alert->tasks()->firstOrFail()->responsible_user_id)->toBe($this->priya->id)
        ->and($approved->tasks()->firstOrFail()->responsible_user_id)->toBe($this->sam->id)
        ->and($continued->tasks()->firstOrFail()->responsible_user_id)->toBe($this->sam->id);
});

it('refuses a person who may not use the sensitive connection that a private thread read', function () {
    $private = Thread::factory()->private($this->jane)->create();
    $connection = Connection::factory()->sensitive()->create(['name' => 'Metabase', 'access' => ConnectionAccess::Chosen]);
    $connection->users()->attach([$this->jane->id, $this->sam->id]);
    ThreadConnectionUse::factory()->create(['root_thread_id' => $private->id, 'connection_id' => $connection->id]);

    expect(fn () => app(ThreadSharing::class)->assignOwner($private, $this->jane, $this->priya))->toThrow(ThreadActionRefused::class, 'This thread read Metabase')
        ->and($private->refresh()->owner_user_id)->toBe($this->jane->id)
        ->and(app(ThreadSharing::class)->assignOwner($private, $this->jane, $this->sam))->toBeTrue();
});

it('keeps a private thread private and shares it with the earlier owner', function () {
    $private = Thread::factory()->private($this->jane)->create();
    ThreadShare::factory()->create(['thread_id' => $private->id, 'user_id' => $this->priya->id]);

    ($this->handOver)($private, $this->jane, $this->priya)->assertRedirect();

    expect($private->refresh()->visibility)->toBe(ThreadVisibility::Private)
        ->and($private->owner_user_id)->toBe($this->priya->id)
        ->and(ThreadShare::query()->where('thread_id', $private->id)->pluck('user_id')->all())->toBe([$this->jane->id]);
});

it('refuses a person who cannot open the repository of the thread', function () {
    askGitHubWhoOpensRepositories();
    $this->jane->forceFill(['github_id' => 101, 'github_login' => 'jane'])->save();
    $repository = Repository::factory()->create(['slug' => 'acme/notes', 'github_full_name' => 'acme/notes']);
    letOpen($repository, RepositoryPermission::Write, $this->jane);
    $thread = changeOwnerThread($this->jane, ['repo' => 'acme/notes']);

    ($this->handOver)($thread, $this->jane, $this->priya)->assertSessionHasErrors(['user_id' => 'Priya Shah cannot open the repository of this thread on GitHub, so they cannot own it.']);

    expect($thread->refresh()->owner_user_id)->toBe($this->jane->id);
});

it('sends direct messages and the alerts of sub-threads and plans to the new owner', function () {
    $thread = changeOwnerThread($this->jane);
    $thread->tasks()->firstOrFail()->update(['source' => 'linear']);
    $child = Thread::factory()->child($thread)->create(['owner_user_id' => $this->jane->id, 'created_by_user_id' => $this->jane->id, 'brief_by_user_id' => $this->jane->id]);
    $plan = ThreadPlan::factory()->create(['thread_id' => $thread->id, 'requested_by_user_id' => $this->jane->id]);

    ($this->handOver)($thread, $this->jane, $this->priya);

    $people = app(PushRecipients::class);
    $child = Thread::query()->findOrFail($child->id);
    $ids = fn (array $users): array => array_column($users, 'id');

    expect($ids(app(DirectMessageRecipients::class)->for($thread->tasks()->firstOrFail(), NotificationType::Clarification)))->toBe([$this->priya->id])
        ->and($ids(app(DirectMessageRecipients::class)->for($thread->tasks()->firstOrFail(), NotificationType::Error)))->toBe([$this->priya->id])
        ->and($ids($people->forChildEscalation($child)))->toBe([$this->priya->id])
        ->and($ids($people->forChildEscalation($child, $this->jane)))->toBe([$this->priya->id])
        ->and($ids($people->forChildEscalation($child, $this->sam)))->toBe([$this->sam->id])
        ->and($ids($people->forClarification($child)))->toBe([$this->priya->id])
        ->and($ids($people->forPlan($plan->fresh())))->toBe([$this->priya->id]);
});

it('waits for the new owner with everything that waited for the old one, but not with a sign-in', function () {
    $waits = function (Closure $open): array {
        $thread = Thread::factory()->create(['created_by_user_id' => $this->jane->id, 'owner_user_id' => $this->jane->id]);
        YakTask::factory()->create(['thread_id' => $thread->id, 'started_by_user_id' => $this->jane->id, 'status' => TaskStatus::Success]);
        $open($thread);
        ($this->handOver)($thread, $this->jane, $this->priya);
        $thread = Thread::query()->findOrFail($thread->id);
        $wait = ThreadWaits::for(collect([$thread]), $this->priya)[$thread->id];

        return [$wait['reason'], $wait['isForViewer'], ThreadWaits::for(collect([$thread]), $this->jane)[$thread->id]['isForViewer']];
    };
    $connection = fn (string $kind): Closure => fn (Thread $thread) => ThreadConnectionRequest::factory()->create(['thread_id' => $thread->id, 'user_id' => $this->jane->id, 'kind' => $kind]);

    expect($waits(function (Thread $thread): void {
        Artifact::factory()->count(2)->shared()->create(['yak_task_id' => $thread->tasks()->firstOrFail()->id]);
        ThreadDecision::factory()->create(['thread_id' => $thread->id, 'kind' => 'choice', 'state' => DecisionState::Variants, 'raised_by_user_id' => $this->jane->id]);
    }))->toBe([NeedsYouReason::Choice, true, false])
        ->and($waits(function (Thread $thread): void {
            $plan = ThreadPlan::factory()->create(['thread_id' => $thread->id, 'started_at' => null, 'requested_by_user_id' => $this->jane->id]);
            ThreadPlanPart::factory()->create(['thread_plan_id' => $plan->id]);
        }))->toBe([NeedsYouReason::Plan, true, false])
        ->and($waits(function (Thread $thread): void {
            Repository::factory()->create(['slug' => 'acme/web']);
            $thread->update(['repo' => Thread::UNKNOWN_REPOSITORY]);
            $thread->tasks()->firstOrFail()->update(['clarification_options' => ['acme/web']]);
        }))->toBe([NeedsYouReason::RepositoryQuestion, true, false])
        ->and($waits($connection('sensitive')))->toBe([NeedsYouReason::Connection, true, false])
        ->and($waits($connection('sign_in')))->toBe([NeedsYouReason::Connection, false, true]);
});

it('says in the list that the thread waits on the new owner', function () {
    $thread = Thread::factory()->create(['created_by_user_id' => $this->jane->id, 'owner_user_id' => $this->jane->id, 'last_activity_at' => now()]);

    expect(ThreadList::rowFor($this->sam, $thread)['stateLine'])->toBe('Waiting on Jane Cooper');

    ($this->handOver)($thread, $this->jane, $this->priya);

    expect(ThreadList::rowFor($this->sam, Thread::query()->findOrFail($thread->id))['stateLine'])->toBe('Waiting on Priya Shah');
});
