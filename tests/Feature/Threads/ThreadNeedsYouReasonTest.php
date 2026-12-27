<?php

use App\Enums\CoOwnerRequestStatus;
use App\Enums\DecisionState;
use App\Enums\NeedsYouReason;
use App\Enums\TaskStatus;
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
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/../../Support/LiveQuestionHelpers.php';
require_once __DIR__ . '/../../Support/WaitHelpers.php';

function needsYouThread(User $requester, array $attributes = []): Thread
{
    $task = YakTask::factory()->create(['started_by_user_id' => $requester->id, ...$attributes]);

    return Thread::query()->findOrFail($task->thread_id);
}

function heldThreadFor(User $requester, array $askedUserIds, CoOwnerRequestStatus $status = CoOwnerRequestStatus::Pending): Thread
{
    $task = YakTask::factory()->awaitingCoOwner()->create(['started_by_user_id' => $requester->id]);
    CoOwnerRequest::factory()->create(['task_id' => $task->id, 'asked_user_ids' => $askedUserIds, 'status' => $status]);

    return Thread::query()->findOrFail($task->thread_id);
}

function threadWithoutRepositoryFor(User $requester): Thread
{
    $task = YakTask::factory()->create(['repo' => 'unknown', 'started_by_user_id' => $requester->id]);

    return app(ThreadFactory::class)->forRequestWithoutRepository($task);
}

/** Offers two shared pages, as Claude does with its offer_choice tool. */
function offerTwoPages(Thread $thread): ThreadDecision
{
    $task = $thread->tasks()->firstOrFail();
    Artifact::factory()->shared('a.html')->create(['yak_task_id' => $task->id]);
    Artifact::factory()->shared('b.html')->create(['yak_task_id' => $task->id]);

    return app(ChoiceOffers::class)->offer($thread, ['question' => 'Which page?', 'first' => ['title' => 'Table', 'path' => 'a.html'], 'second' => ['title' => 'Cards', 'path' => 'b.html']]);
}

function listRowOf(Thread $thread, User $viewer): array
{
    return ThreadList::rowFor($viewer, $thread->fresh());
}

beforeEach(function () {
    Repository::factory()->create(['slug' => 'web', 'is_active' => true]);
    $this->requester = User::factory()->create();
    $this->coOwner = User::factory()->create();
    $this->other = User::factory()->create();
});

it('says co_owner for a person who was asked and for nobody else', function () {
    $thread = heldThreadFor($this->requester, [$this->coOwner->id]);

    expect(waitReason($thread, $this->coOwner))->toBe('co_owner')
        ->and(waitReason($thread, $this->other))->toBeNull()
        ->and(waitReason($thread, $this->requester))->toBeNull();
});

it('stops saying co_owner once the request is decided', function () {
    $thread = heldThreadFor($this->requester, [$this->coOwner->id], CoOwnerRequestStatus::Approved);

    expect(waitReason($thread, $this->coOwner))->toBeNull();
});

it('says early_warning to the requester while the warning is shown', function () {
    $thread = needsYouThread($this->requester, ['early_warning' => ['areas' => [['name' => 'Billing', 'risk' => 'high']], 'state' => 'shown']]);

    expect(waitReason($thread, $this->requester))->toBe('early_warning')
        ->and(waitReason($thread, $this->other))->toBeNull();
});

it('does not say early_warning once the requester tagged or declined', function (string $state) {
    $thread = needsYouThread($this->requester, ['early_warning' => ['areas' => [['name' => 'Billing', 'risk' => 'high']], 'state' => $state], 'tagged_co_owner_user_id' => $this->coOwner->id]);

    expect(waitReason($thread, $this->requester))->toBeNull();
})->with(['tagged', 'declined']);

it('says repository_question to the requester of a thread without a repository', function () {
    $thread = threadWithoutRepositoryFor($this->requester);

    expect(waitReason($thread, $this->requester))->toBe('repository_question')
        ->and(waitReason($thread, $this->other))->toBeNull();
});

it('says repository_question to a person who can drive a thread that has no requester', function () {
    $task = YakTask::factory()->create(['repo' => 'unknown', 'started_by_user_id' => null, 'slack_user_id' => null]);
    $thread = app(ThreadFactory::class)->forRequestWithoutRepository($task);
    $thread->forceFill(['created_by_user_id' => null])->save();

    expect(waitReason($thread->fresh(), $this->other))->toBe('repository_question');
});

it('gives no reason for a closed thread', function () {
    $thread = threadWithoutRepositoryFor($this->requester);
    $thread->forceFill(['status' => 'closed'])->save();

    expect(waitReason($thread->fresh(), $this->requester))->toBeNull();
});

it('prefers the co-owner decision over a repository question', function () {
    $thread = heldThreadFor($this->requester, [$this->requester->id]);

    expect(waitReason($thread, $this->requester))->toBe('co_owner');
});

it('answers one thread in at most five queries', function () {
    $thread = heldThreadFor($this->requester, [$this->coOwner->id]);

    DB::enableQueryLog();
    waitReason($thread, $this->coOwner);

    expect(DB::getQueryLog())->toHaveCount(6);
});

it('answers many threads in the same queries, keyed by thread id', function () {
    $held = heldThreadFor($this->requester, [$this->coOwner->id]);
    $unknown = threadWithoutRepositoryFor($this->coOwner);
    $warned = needsYouThread($this->coOwner, ['early_warning' => ['areas' => [['name' => 'Billing', 'risk' => 'high']], 'state' => 'shown']]);
    $quiet = needsYouThread($this->coOwner);
    $more = collect(range(1, 5))->map(fn () => needsYouThread($this->coOwner));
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

it('says connection to the person who has to sign in, and names that person to the others', function () {
    $thread = needsYouThread($this->requester);
    $this->requester->update(['name' => 'Jane Cooper']);
    ThreadConnectionRequest::factory()->create(['thread_id' => $thread->id, 'connection_id' => Connection::factory()->create(['name' => 'Tracker'])->id, 'user_id' => $this->requester->id, 'kind' => 'sign_in', 'state' => 'open']);

    $wait = fn (User $viewer): ?array => ThreadWaits::for(collect([$thread]), $viewer)[$thread->id];

    expect($wait($this->requester))->toMatchArray(['reason' => NeedsYouReason::Connection, 'isForViewer' => true, 'label' => 'Sign in to Tracker', 'text' => 'Sign in to Tracker'])
        ->and($wait($this->other))->toMatchArray(['isForViewer' => false, 'text' => 'Waits for Jane to sign in to Tracker'])
        ->and(listRowOf($thread, $this->requester))->toMatchArray(['needsYouReason' => 'connection', 'needsYouLabel' => 'Sign in to Tracker'])
        ->and(listRowOf($thread, $this->other)['needsYouReason'])->toBeNull();

    ThreadConnectionRequest::query()->update(['state' => 'done']);

    expect($wait($this->requester))->toBeNull();
});

it('says connection to the person whose request wants to read sensitive data', function () {
    $thread = needsYouThread($this->requester);
    ThreadConnectionRequest::factory()->create(['thread_id' => $thread->id, 'connection_id' => Connection::factory()->create(['name' => 'Billing'])->id, 'user_id' => $this->requester->id, 'kind' => 'sensitive', 'state' => 'open']);

    expect(listRowOf($thread, $this->requester))->toMatchArray(['needsYouReason' => 'connection', 'needsYouLabel' => 'Decide about Billing']);
});

it('says choice while two pages wait for a pick', function () {
    $thread = needsYouThread($this->requester);
    $decision = offerTwoPages($thread);

    expect(listRowOf($thread, $this->requester))->toMatchArray(['needsYouReason' => 'choice', 'needsYouLabel' => 'Pick a page'])
        ->and(listRowOf($thread, $this->other)['needsYouReason'])->toBeNull();

    $decision->update(['state' => DecisionState::Settled]);

    expect(listRowOf($thread, $this->requester)['needsYouReason'])->toBeNull();
});

it('says plan while a plan waits for its start', function () {
    $thread = needsYouThread($this->requester);
    $plan = ThreadPlan::factory()->create(['thread_id' => $thread->id, 'started_at' => null, 'waits_for_approval' => true, 'requested_by_user_id' => $this->requester->id]);
    ThreadPlanPart::factory()->create(['thread_plan_id' => $plan->id]);

    expect(listRowOf($thread, $this->requester))->toMatchArray(['needsYouReason' => 'plan', 'needsYouLabel' => 'Plan waits for Start'])
        ->and(listRowOf($thread, $this->other)['needsYouReason'])->toBeNull();

    $plan->update(['started_at' => now()]);

    expect(listRowOf($thread, $this->requester)['needsYouReason'])->toBeNull();
});

it('counts a thread that waits for a sign-in, a start or a pick in the number beside Needs you', function () {
    $thread = needsYouThread($this->requester);
    $thread->update(['created_by_user_id' => $this->requester->id]);

    expect(NeedsYouCount::for($this->requester))->toBe(0);

    offerTwoPages($thread);

    expect(NeedsYouCount::for($this->requester))->toBe(1);
});

it('asks the person who wrote the brief of a sub-thread anew, and tells that person of its failure', function () {
    $parent = needsYouThread($this->requester);
    $child = Thread::factory()->child($parent)->create(['failure_retries' => 2, 'brief_by_user_id' => $this->other->id]);
    $task = YakTask::factory()->create(['thread_id' => $child->id, 'started_by_user_id' => $this->requester->id, 'status' => TaskStatus::AwaitingClarification]);
    $this->other->update(['name' => 'Priya Shah']);

    expect(waitReason($child, $this->other))->toBe('question')
        ->and(waitReason($child, $this->requester))->toBeNull()
        ->and(ThreadWaits::for(collect([$child]), $this->requester)[$child->id]['text'])->toBe('Asks Priya');

    $task->update(['status' => TaskStatus::Running]);
    $task->update(['status' => TaskStatus::Failed]);

    expect(listRowOf($parent, $this->other)['children'][0])->toMatchArray(['needsYouReason' => 'blocked', 'needsYouLabel' => 'Failed'])
        ->and(listRowOf($parent, $this->requester)['children'][0]['needsYouReason'])->toBeNull()
        ->and(NeedsYouCount::for($this->other))->toBe(1)
        ->and(NeedsYouCount::for($this->requester))->toBe(0);
});

it('puts the words of the question on the row of the person who answers it', function () {
    $options = [['label' => 'Small', 'description' => ''], ['label' => 'Large', 'description' => '']];
    $task = YakTask::factory()->withClarificationQuestions([['id' => 'scope', 'header' => 'Scope', 'question' => "Which **scope** fits?\n\n![Both](both.png)", 'options' => $options]])->create(['started_by_user_id' => $this->requester->id]);
    $thread = Thread::query()->findOrFail($task->thread_id);

    expect(listRowOf($thread, $this->requester))->toMatchArray(['needsYouLabel' => 'Asked you a question', 'needsYouDetail' => 'Which scope fits?'])
        ->and(listRowOf($thread, $this->other)['needsYouDetail'])->toBeNull();
});

it('puts the question of the one sub-thread that asks on the row of its main thread', function () {
    $parent = needsYouThread($this->requester);
    $ask = fn (string $title, string $question) => Thread::factory()->child($parent)->create(['title' => $title, 'open_questions' => [['id' => $title, 'userId' => $this->requester->id, 'runId' => null, 'questions' => [['text' => $question]]]]]);
    $ask('Website', 'Which form?');

    expect(listRowOf($parent, $this->requester))->toMatchArray(['needsYouLabel' => 'Website asks you', 'needsYouDetail' => 'Which form?']);

    $ask('Docs', 'Which page?');

    expect(listRowOf($parent, $this->requester))->toMatchArray(['needsYouLabel' => '2 sub-threads need you', 'needsYouDetail' => null]);
});

it('leaves out the question of a sub-thread that is merged', function () {
    $parent = needsYouThread($this->requester);
    $child = Thread::factory()->child($parent)->create(['open_questions' => [['id' => 'form', 'userId' => $this->requester->id, 'runId' => null, 'questions' => [['text' => 'Which form?']]]]]);
    ThreadRepository::factory()->create(['thread_id' => $child->id, 'pull_request_number' => 7, 'pull_request_url' => 'https://github.com/acme/widgets/pull/7', 'pull_request_state' => 'merged']);

    expect(listRowOf($parent, $this->requester)['children'][0])->toMatchArray(['state' => 'merged', 'needsYouReason' => null, 'needsYouLabel' => null, 'needsYouDetail' => null]);
});

it('shows the question that a later turn of a finished sub-thread holds open, until it is answered', function () {
    [$child, , $task] = threadWithRunningTurn();
    $parent = needsYouThread($this->requester);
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
        ->and(listRowOf($parent, $this->requester)['needsYouReason'])->toBe('question')
        ->and($keyWhileOpen)->not->toBe($keyBefore)
        ->and(DB::table('thread_events')->where('thread_id', $parent->id)->where('type', 'thread')->where('payload', 'like', "%{$keyWhileOpen}%")->exists())->toBeTrue();

    app(ThreadLiveQuestions::class)->decide($task->fresh(), 'Priya', $this->requester);

    expect(waitReason($child->fresh(), $this->requester))->toBeNull()
        ->and($stateFor($this->requester)['state'])->toBe('working')
        ->and(ThreadShowChanged::key($parent->id))->not->toBe($keyWhileOpen);
});
