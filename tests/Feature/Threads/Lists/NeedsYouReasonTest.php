<?php

use App\Enums\CoOwnerRequestStatus;
use App\Enums\DecisionState;
use App\Enums\NeedsYouReason;
use App\Enums\TaskStatus;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadLockHolder;
use App\Enums\TurnState;
use App\Http\Resources\ThreadCardsData;
use App\Models\Artifact;
use App\Models\Connection;
use App\Models\CoOwnerRequest;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadConnectionRequest;
use App\Models\ThreadDecision;
use App\Models\ThreadPlan;
use App\Models\ThreadPlanPart;
use App\Models\ThreadRepository;
use App\Models\ThreadShare;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Plans\ChoiceOffers;
use App\Services\Stacks\SubThreadState;
use App\Services\Threads\NeedsYouCount;
use App\Services\Threads\ThreadFactory;
use App\Services\Threads\ThreadList;
use App\Services\Threads\ThreadLiveQuestions;
use App\Services\Threads\ThreadShowChanged;
use App\Services\Threads\ThreadWaits;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/../../../Support/LiveQuestionHelpers.php';
require_once __DIR__ . '/../../../Support/WaitHelpers.php';

function listsWaitThread(User $requester, array $attributes = []): Thread
{
    $task = YakTask::factory()->create(['started_by_user_id' => $requester->id, ...$attributes]);

    return Thread::query()->findOrFail($task->thread_id);
}

function listsHeldThread(User $requester, array $askedUserIds, CoOwnerRequestStatus $status = CoOwnerRequestStatus::Pending): Thread
{
    $task = YakTask::factory()->awaitingCoOwner()->create(['started_by_user_id' => $requester->id]);
    CoOwnerRequest::factory()->create(['task_id' => $task->id, 'asked_user_ids' => $askedUserIds, 'status' => $status]);

    return Thread::query()->findOrFail($task->thread_id);
}

function listsUnknownRepositoryThread(User $requester): Thread
{
    $task = YakTask::factory()->create(['repo' => 'unknown', 'started_by_user_id' => $requester->id]);

    return app(ThreadFactory::class)->forRequestWithoutRepository($task);
}

/** Offers two shared pages, as Claude does with its offer_choice tool. */
function listsOfferTwoPages(Thread $thread): ThreadDecision
{
    $task = $thread->tasks()->firstOrFail();
    Artifact::factory()->shared('a.html')->create(['yak_task_id' => $task->id]);
    Artifact::factory()->shared('b.html')->create(['yak_task_id' => $task->id]);

    return app(ChoiceOffers::class)->offer($thread, ['question' => 'Which page?', 'first' => ['title' => 'Table', 'path' => 'a.html'], 'second' => ['title' => 'Cards', 'path' => 'b.html']]);
}

function listsRowOf(Thread $thread, User $viewer): array
{
    return ThreadList::rowFor($viewer, $thread->fresh());
}

function listsWithoutRepository(User $requester, ?array $options): array
{
    $task = YakTask::factory()->create(['repo' => 'unknown', 'status' => TaskStatus::AwaitingClarification, 'started_by_user_id' => $requester->id, 'clarification_options' => $options, 'session_id' => null]);

    return [app(ThreadFactory::class)->forRequestWithoutRepository($task), $task];
}

beforeEach(function () {
    Repository::factory()->create(['slug' => 'web', 'is_active' => true]);
    $this->requester = User::factory()->create();
    $this->coOwner = User::factory()->create();
    $this->other = User::factory()->create();
});

it('says co_owner only to a person who was asked, and only until the request is decided', function () {
    $thread = listsHeldThread($this->requester, [$this->coOwner->id]);

    expect(waitReason($thread, $this->coOwner))->toBe('co_owner')
        ->and(waitReason($thread, $this->other))->toBeNull()
        ->and(waitReason($thread, $this->requester))->toBeNull();

    $decided = listsHeldThread($this->requester, [$this->coOwner->id], CoOwnerRequestStatus::Approved);

    expect(waitReason($decided, $this->coOwner))->toBeNull();

    $own = listsHeldThread($this->requester, [$this->requester->id]);

    expect(waitReason($own, $this->requester))->toBe('co_owner');
});

it('says early_warning to the requester while the warning is shown', function () {
    $thread = listsWaitThread($this->requester, ['early_warning' => ['areas' => [['name' => 'Billing', 'risk' => 'high']], 'state' => 'shown']]);

    expect(waitReason($thread, $this->requester))->toBe('early_warning')
        ->and(waitReason($thread, $this->other))->toBeNull();
});

it('does not say early_warning once the requester tagged or declined', function (string $state) {
    $thread = listsWaitThread($this->requester, ['early_warning' => ['areas' => [['name' => 'Billing', 'risk' => 'high']], 'state' => $state], 'tagged_co_owner_user_id' => $this->coOwner->id]);

    expect(waitReason($thread, $this->requester))->toBeNull();
})->with(['tagged', 'declined']);

it('says repository_question to the requester, or to anyone who can drive when nobody asked, until the thread closes', function () {
    $thread = listsUnknownRepositoryThread($this->requester);

    expect(waitReason($thread, $this->requester))->toBe('repository_question')
        ->and(waitReason($thread, $this->other))->toBeNull();

    $thread = listsUnknownRepositoryThread($this->requester);
    $thread->forceFill(['status' => 'closed'])->save();

    expect(waitReason($thread->fresh(), $this->requester))->toBeNull();

    $task = YakTask::factory()->create(['repo' => 'unknown', 'started_by_user_id' => null, 'slack_user_id' => null]);
    $thread = app(ThreadFactory::class)->forRequestWithoutRepository($task);
    $thread->forceFill(['created_by_user_id' => null])->save();

    expect(waitReason($thread->fresh(), $this->other))->toBe('repository_question');
});

it('answers one thread in six queries', function () {
    $thread = listsHeldThread($this->requester, [$this->coOwner->id]);

    DB::enableQueryLog();
    waitReason($thread, $this->coOwner);

    expect(DB::getQueryLog())->toHaveCount(6);
});

it('answers many threads in the same queries, keyed by thread id', function () {
    $held = listsHeldThread($this->requester, [$this->coOwner->id]);
    $unknown = listsUnknownRepositoryThread($this->coOwner);
    $warned = listsWaitThread($this->coOwner, ['early_warning' => ['areas' => [['name' => 'Billing', 'risk' => 'high']], 'state' => 'shown']]);
    $quiet = listsWaitThread($this->coOwner);
    $more = collect(range(1, 5))->map(fn () => listsWaitThread($this->coOwner));
    $threads = collect([$held, $unknown, $warned, $quiet])->concat($more);

    DB::enableQueryLog();
    $waits = ThreadWaits::for($threads, $this->coOwner);

    expect(count(DB::getQueryLog()))->toBe(7)
        ->and($waits[$held->id]['reason'])->toBe(NeedsYouReason::CoOwner)
        ->and($waits[$unknown->id]['reason'])->toBe(NeedsYouReason::RepositoryQuestion)
        ->and($waits[$warned->id]['reason'])->toBe(NeedsYouReason::EarlyWarning)
        ->and($waits[$quiet->id])->toBeNull()
        ->and($waits)->toHaveCount(9);
});

it('answers many handed over requests from Slack in the same queries, for their new owner', function () {
    $this->requester->update(['slack_user_id' => 'U1']);
    $threads = collect(range(1, 4))->map(function (int $number): Thread {
        $asked = ['started_by_user_id' => null, 'slack_user_id' => 'U1'];
        $thread = $number % 2 === 0 ? listsUnknownRepositoryThread($this->requester) : listsWaitThread($this->requester, ['early_warning' => ['areas' => [['name' => 'Billing', 'risk' => 'high']], 'state' => 'shown']]);
        $thread->tasks()->update($asked);
        $thread->forceFill(['created_by_user_id' => null, 'owner_user_id' => $this->other->id, 'former_owner_ids' => [$this->requester->id]])->save();

        return $thread->fresh();
    });
    $count = function (Collection $some): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        ThreadWaits::for($some, $this->other);

        return count(DB::getQueryLog());
    };

    expect(array_column(ThreadWaits::for($threads, $this->other), 'isForViewer'))->toBe([true, true, true, true])
        ->and(array_column(ThreadWaits::for($threads, $this->requester), 'isForViewer'))->toBe([false, false, false, false])
        ->and($count($threads))->toBe($count($threads->take(2)));
});

it('says connection to the person who has to sign in, and names that person to the others', function () {
    $thread = listsWaitThread($this->requester);
    $this->requester->update(['name' => 'Jane Cooper']);
    ThreadConnectionRequest::factory()->create(['thread_id' => $thread->id, 'connection_id' => Connection::factory()->create(['name' => 'Tracker'])->id, 'user_id' => $this->requester->id, 'kind' => 'sign_in', 'state' => 'open']);

    $wait = fn (User $viewer): ?array => ThreadWaits::for(collect([$thread]), $viewer)[$thread->id];

    expect($wait($this->requester))->toMatchArray(['reason' => NeedsYouReason::Connection, 'isForViewer' => true, 'label' => 'Sign in to Tracker', 'text' => 'Sign in to Tracker'])
        ->and($wait($this->other))->toMatchArray(['isForViewer' => false, 'text' => 'Waits for Jane to sign in to Tracker'])
        ->and(listsRowOf($thread, $this->requester))->toMatchArray(['needsYouReason' => 'connection', 'needsYouLabel' => 'Sign in to Tracker'])
        ->and(listsRowOf($thread, $this->other)['needsYouReason'])->toBeNull();

    ThreadConnectionRequest::query()->update(['state' => 'done']);

    expect($wait($this->requester))->toBeNull();
});

it('says connection to the person whose request wants to read sensitive data', function () {
    $thread = listsWaitThread($this->requester);
    ThreadConnectionRequest::factory()->create(['thread_id' => $thread->id, 'connection_id' => Connection::factory()->create(['name' => 'Billing'])->id, 'user_id' => $this->requester->id, 'kind' => 'sensitive', 'state' => 'open']);

    expect(listsRowOf($thread, $this->requester))->toMatchArray(['needsYouReason' => 'connection', 'needsYouLabel' => 'Decide about Billing']);
});

it('says choice while two pages wait for a pick', function () {
    $thread = listsWaitThread($this->requester);
    $decision = listsOfferTwoPages($thread);

    expect(listsRowOf($thread, $this->requester))->toMatchArray(['needsYouReason' => 'choice', 'needsYouLabel' => 'Pick a page'])
        ->and(listsRowOf($thread, $this->other)['needsYouReason'])->toBeNull();

    $decision->update(['state' => DecisionState::Settled]);

    expect(listsRowOf($thread, $this->requester)['needsYouReason'])->toBeNull();
});

it('says plan while a plan waits for its start', function () {
    $thread = listsWaitThread($this->requester);
    $plan = ThreadPlan::factory()->create(['thread_id' => $thread->id, 'started_at' => null, 'waits_for_approval' => true, 'requested_by_user_id' => $this->requester->id]);
    ThreadPlanPart::factory()->create(['thread_plan_id' => $plan->id]);

    expect(listsRowOf($thread, $this->requester))->toMatchArray(['needsYouReason' => 'plan', 'needsYouLabel' => 'Plan waits for Start'])
        ->and(listsRowOf($thread, $this->other)['needsYouReason'])->toBeNull();

    $plan->update(['started_at' => now()]);

    expect(listsRowOf($thread, $this->requester)['needsYouReason'])->toBeNull();
});

it('counts a thread that waits for a sign-in, a start or a pick in the number beside Needs you', function () {
    $thread = listsWaitThread($this->requester);
    $thread->update(['created_by_user_id' => $this->requester->id]);

    expect(NeedsYouCount::for($this->requester))->toBe(0);

    listsOfferTwoPages($thread);

    expect(NeedsYouCount::for($this->requester))->toBe(1);
});

it('asks the person who wrote the brief of a sub-thread anew, and tells that person of its failure', function () {
    $parent = listsWaitThread($this->requester);
    $child = Thread::factory()->child($parent)->create(['failure_retries' => 2, 'brief_by_user_id' => $this->other->id]);
    $task = YakTask::factory()->create(['thread_id' => $child->id, 'started_by_user_id' => $this->requester->id, 'status' => TaskStatus::AwaitingClarification]);
    $this->other->update(['name' => 'Priya Shah']);

    expect(waitReason($child, $this->other))->toBe('question')
        ->and(waitReason($child, $this->requester))->toBeNull()
        ->and(ThreadWaits::for(collect([$child]), $this->requester)[$child->id]['text'])->toBe('Asks Priya');

    $task->update(['status' => TaskStatus::Running]);
    $task->update(['status' => TaskStatus::Failed]);

    expect(listsRowOf($parent, $this->other)['children'][0])->toMatchArray(['needsYouReason' => 'blocked', 'needsYouLabel' => 'Failed'])
        ->and(listsRowOf($parent, $this->requester)['children'][0]['needsYouReason'])->toBeNull()
        ->and(NeedsYouCount::for($this->other))->toBe(1)
        ->and(NeedsYouCount::for($this->requester))->toBe(0);
});

it('puts the words of the question on the row of the person who answers it', function () {
    $options = [['label' => 'Small', 'description' => ''], ['label' => 'Large', 'description' => '']];
    $task = YakTask::factory()->withClarificationQuestions([['id' => 'scope', 'header' => 'Scope', 'question' => "Which **scope** fits?\n\n![Both](both.png)", 'options' => $options]])->create(['started_by_user_id' => $this->requester->id]);
    $thread = Thread::query()->findOrFail($task->thread_id);

    expect(listsRowOf($thread, $this->requester))->toMatchArray(['needsYouLabel' => 'Asked you a question', 'needsYouDetail' => 'Which scope fits?'])
        ->and(listsRowOf($thread, $this->other)['needsYouDetail'])->toBeNull();
});

it('puts the question of the one sub-thread that asks on the row of its main thread', function () {
    $parent = listsWaitThread($this->requester);
    $ask = fn (string $title, string $question) => Thread::factory()->child($parent)->create(['title' => $title, 'open_questions' => [['id' => $title, 'userId' => $this->requester->id, 'runId' => null, 'questions' => [['text' => $question]]]]]);
    $ask('Website', 'Which form?');

    expect(listsRowOf($parent, $this->requester))->toMatchArray(['needsYouLabel' => 'Website asks you', 'needsYouDetail' => 'Which form?']);

    $ask('Docs', 'Which page?');

    expect(listsRowOf($parent, $this->requester))->toMatchArray(['needsYouLabel' => '2 sub-threads need you', 'needsYouDetail' => null]);
});

it('leaves out the question of a sub-thread that is merged', function () {
    $parent = listsWaitThread($this->requester);
    $child = Thread::factory()->child($parent)->create(['open_questions' => [['id' => 'form', 'userId' => $this->requester->id, 'runId' => null, 'questions' => [['text' => 'Which form?']]]]]);
    ThreadRepository::factory()->create(['thread_id' => $child->id, 'pull_request_number' => 7, 'pull_request_url' => 'https://github.com/acme/widgets/pull/7', 'pull_request_state' => 'merged']);

    expect(listsRowOf($parent, $this->requester)['children'][0])->toMatchArray(['state' => 'merged', 'needsYouReason' => null, 'needsYouLabel' => null, 'needsYouDetail' => null]);
});

it('says that a sub-thread waits for its server, and not that it failed', function () {
    // Its first task is done, and a message to it waits for the server.
    [$child, , $task] = threadWithRunningTurn();
    $child->runs()->update(['turn_state' => TurnState::Completed, 'finished_at' => now()]);
    $child->update(['lock_holder' => ThreadLockHolder::None, 'lock_turn_id' => null]);
    $task->update(['status' => TaskStatus::Success]);
    $child->update(['parent_thread_id' => listsWaitThread($this->requester)->id, 'blocked_reason' => ThreadBlockReason::ServerUnreachable, 'blocked_at' => now()]);

    expect(SubThreadState::for(collect([$child->fresh()]), $this->requester)[$child->id])->toMatchArray(['state' => 'waiting', 'text' => 'Waits for its server']);
});

it('shows the question that a later turn of a finished sub-thread holds open, until it is answered', function () {
    [$child, , $task] = threadWithRunningTurn();
    $parent = listsWaitThread($this->requester);
    $child->update(['parent_thread_id' => $parent->id, 'root_thread_id' => $parent->id, 'brief_by_user_id' => $this->requester->id, 'result_summary' => 'Done before.']);
    $task->update(['status' => TaskStatus::Success]);
    $this->requester->update(['name' => 'Priya Shah']);
    $stateFor = fn (User $viewer): array => array_intersect_key(SubThreadState::for(collect([$child->fresh()]), $viewer)[$child->id], ['state' => 0, 'text' => 0]);
    $keyBefore = ThreadShowChanged::key($parent->id);

    questionLineFor($child, [colourQuestion()]);

    $keyWhileOpen = ThreadShowChanged::key($parent->id);
    expect($task->fresh()->status)->toBe(TaskStatus::Success)
        ->and(waitReason($child->fresh(), $this->requester))->toBe('question')
        ->and($stateFor($this->requester))->toBe(['state' => 'needs_you', 'text' => 'Asks you'])
        ->and($stateFor($this->other))->toBe(['state' => 'waiting', 'text' => 'Asks Priya'])
        ->and(listsRowOf($parent, $this->requester)['needsYouReason'])->toBe('question')
        ->and($keyWhileOpen)->not->toBe($keyBefore)
        ->and(DB::table('thread_events')->where('thread_id', $parent->id)->where('type', 'thread')->where('payload', 'like', "%{$keyWhileOpen}%")->exists())->toBeTrue();

    app(ThreadLiveQuestions::class)->decide($task->fresh(), 'Priya', $this->requester);

    expect(waitReason($child->fresh(), $this->requester))->toBeNull()
        ->and($stateFor($this->requester)['state'])->toBe('working')
        ->and(ThreadShowChanged::key($parent->id))->not->toBe($keyWhileOpen);
});

/**
 * @param  list<Thread>  $threads
 */
function listsWaitQueryCount(array $threads, User $viewer): int
{
    DB::enableQueryLog();
    DB::flushQueryLog();
    ThreadWaits::for(collect($threads)->map(fn (Thread $thread): Thread => Thread::query()->withoutGlobalScopes()->findOrFail($thread->id)), $viewer);
    $count = count(DB::getQueryLog()) - count($threads);
    DB::disableQueryLog();

    return $count;
}

it('keeps the query count the same for sub-threads and private threads however many there are', function () {
    $viewer = User::factory()->create();
    $owner = User::factory()->create();
    $make = function () use ($viewer, $owner): array {
        $root = Thread::factory()->create(['visibility' => 'private', 'owner_user_id' => $owner->id, 'created_by_user_id' => $owner->id]);
        ThreadShare::query()->create(['thread_id' => $root->id, 'user_id' => $viewer->id]);
        $child = Thread::factory()->create(['root_thread_id' => $root->id, 'parent_thread_id' => $root->id, 'visibility' => 'private', 'owner_user_id' => $owner->id]);
        YakTask::factory()->create(['thread_id' => $child->id, 'started_by_user_id' => $owner->id]);

        return [$root, $child];
    };
    $few = [...$make()];
    $many = [...$few, ...$make(), ...$make(), ...$make()];

    expect(listsWaitQueryCount($many, $viewer))->toBe(listsWaitQueryCount($few, $viewer));
});

it('gives null for a thread the viewer cannot see, and the single and batch forms agree', function () {
    $coOwner = User::factory()->create();
    $owner = User::factory()->create();
    $task = YakTask::factory()->awaitingCoOwner()->create(['started_by_user_id' => $owner->id]);
    $thread = Thread::query()->findOrFail($task->thread_id);
    $thread->forceFill(['visibility' => 'private', 'owner_user_id' => $owner->id])->save();
    CoOwnerRequest::factory()->create(['task_id' => $task->id, 'asked_user_ids' => [$coOwner->id]]);
    $thread = $thread->fresh();

    expect(waitReason($thread, $coOwner))->toBeNull();

    ThreadShare::query()->create(['thread_id' => $thread->id, 'user_id' => $coOwner->id]);

    expect(waitReason($thread->fresh(), $coOwner))->toBe('co_owner');
});

it('only counts the latest co-owner request of the thread', function () {
    $coOwner = User::factory()->create();
    $task = YakTask::factory()->awaitingCoOwner()->create();
    CoOwnerRequest::factory()->create(['task_id' => $task->id, 'asked_user_ids' => [$coOwner->id]]);
    CoOwnerRequest::factory()->create(['task_id' => $task->id, 'asked_user_ids' => [], 'status' => CoOwnerRequestStatus::Pending]);
    $thread = Thread::query()->findOrFail($task->thread_id);

    expect(waitReason($thread, $coOwner))->toBeNull();
});

it('gives repository_question only when the page would show the card', function () {
    $task = YakTask::factory()->create(['repo' => 'unknown', 'status' => TaskStatus::Pending, 'started_by_user_id' => $this->requester->id, 'session_id' => 'abc', 'clarification_options' => null]);
    $thread = app(ThreadFactory::class)->forRequestWithoutRepository($task);

    expect(ThreadCardsData::for($thread, $this->requester)['repositoryQuestion'])->toBeNull()
        ->and(waitReason($thread, $this->requester))->toBeNull();

    [$offering] = listsWithoutRepository($this->requester, ['web']);

    expect(waitReason($offering, $this->requester))->toBe('repository_question');
});
