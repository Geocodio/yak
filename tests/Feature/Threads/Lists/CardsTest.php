<?php

use App\DataTransferObjects\ClarificationQuestion;
use App\DataTransferObjects\ThreadMessageInput;
use App\Enums\CoOwnerRequestStatus;
use App\Enums\MessageDelivery;
use App\Enums\StopKind;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Enums\ThreadBlockReason;
use App\Exceptions\ThreadActionRefused;
use App\Http\Resources\TaskDetailData;
use App\Http\Resources\ThreadCardsData;
use App\Http\Resources\ThreadNoticeData;
use App\Http\Resources\ThreadWalkthroughData;
use App\Jobs\RunYakJob;
use App\Models\Artifact;
use App\Models\CoOwnerRequest;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\ThreadShare;
use App\Models\User;
use App\Models\VideoMetric;
use App\Models\YakTask;
use App\Services\Tasks\StoppedTaskReplies;
use App\Services\Threads\ThreadFactory;
use App\Services\Threads\ThreadMessageSender;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__ . '/../../../Support/AppApiHelpers.php';

beforeEach(function () {
    $this->withoutVite();
    Queue::fake();
    $this->web = Repository::factory()->create(['slug' => 'web', 'is_active' => true]);
    Repository::factory()->create(['slug' => 'api', 'is_active' => true]);
    $this->requester = User::factory()->create();
});

function listsCardsThread(YakTask $task): Thread
{
    return Thread::query()->findOrFail($task->thread_id);
}

function listsCardsFor(Thread $thread, User $viewer): array
{
    return ThreadCardsData::for($thread, $viewer);
}

function listsQuestionThread(User $requester): array
{
    $task = YakTask::factory()->create([
        'repo' => 'unknown',
        'status' => TaskStatus::AwaitingClarification,
        'started_by_user_id' => $requester->id,
        'clarification_options' => ['web', 'api'],
    ]);

    return [app(ThreadFactory::class)->forRequestWithoutRepository($task), $task];
}

function listsOfferingThread(User $requester, ?array $options): array
{
    $task = YakTask::factory()->create(['repo' => 'unknown', 'status' => TaskStatus::AwaitingClarification, 'started_by_user_id' => $requester->id, 'clarification_options' => $options, 'session_id' => null]);

    return [app(ThreadFactory::class)->forRequestWithoutRepository($task), $task];
}

it('shows the repository question to a thread without a repository', function () {
    [$thread] = listsQuestionThread($this->requester);

    $cards = listsCardsFor($thread, $this->requester);

    expect($cards['card'])->toBe('repository_question')
        ->and($cards['repositoryQuestion'])->toBe(['prompt' => 'Which repository is this for?', 'options' => ['web', 'api'], 'selected' => null, 'canAnswer' => true]);
});

it('preselects an offered repository named by ?repo=, and sends the card keys as page props', function () {
    [$thread] = listsQuestionThread($this->requester);

    $this->actingAs($this->requester)->get("/threads/{$thread->public_id}?repo=api")->assertInertia(fn (Assert $page) => $page
        ->where('card', 'repository_question')
        ->where('repositoryQuestion.selected', 'api'));
    $this->get("/threads/{$thread->public_id}?repo=nope")->assertInertia(fn (Assert $page) => $page->where('repositoryQuestion.selected', null));

    $stopped = YakTask::factory()->failed()->create(['repo' => 'web', 'stop_kind' => StopKind::YakStopped, 'stop_summary' => 'Stopped.']);

    $this->actingAs($this->requester)->get('/threads/' . listsCardsThread($stopped)->public_id)->assertInertia(fn (Assert $page) => $page
        ->where('card', 'stopped')
        ->where('stopped.summary', 'Stopped.')
        ->where('actions.canRetry', true)
        ->has('repositoryQuestion')->has('earlyWarning')->has('coOwner'));
});

it('shows the question form before anything else', function () {
    [$thread, $task] = listsQuestionThread($this->requester);
    $task->recordClarificationRound([ClarificationQuestion::fromArray([
        'id' => 'on_failure', 'header' => 'On failure', 'question' => 'What now?',
        'options' => [['label' => 'A', 'description' => 'a'], ['label' => 'B', 'description' => 'b']], 'multi_select' => false,
    ])], 'One decision.');

    expect(listsCardsFor($thread, $this->requester)['card'])->toBe('question');
});

it('shows the early warning card to the requester only', function () {
    $task = YakTask::factory()->create(['repo' => 'web', 'started_by_user_id' => $this->requester->id, 'early_warning' => ['areas' => [['name' => 'Billing', 'risk' => 'high']], 'state' => 'shown']]);
    $thread = listsCardsThread($task);

    $own = listsCardsFor($thread, $this->requester);

    expect($own['card'])->toBe('early_warning')
        ->and($own['earlyWarning']['canPick'])->toBeTrue()
        ->and(listsCardsFor($thread, User::factory()->create())['card'])->toBeNull();
});

it('gives the co-owner card to a pending request only, with the panel for the viewer', function () {
    $coOwner = User::factory()->withGitHub()->create();
    $task = YakTask::factory()->awaitingCoOwner()->create(['repo' => 'web', 'started_by_user_id' => $this->requester->id]);
    CoOwnerRequest::factory()->create(['task_id' => $task->id, 'repository_id' => $this->web->id, 'asked_user_ids' => [$coOwner->id]]);
    $thread = listsCardsThread($task);

    $cards = listsCardsFor($thread, $this->requester);

    expect($cards['card'])->toBe('co_owner')
        ->and($cards['coOwner']['viewer']['isRequester'])->toBeTrue()
        ->and($cards['coOwner']['asked'])->toBe([$coOwner->name])
        ->and($cards['coOwner']['connectUrl'])->toContain(urlencode("/threads/{$thread->public_id}"));

    $decided = YakTask::factory()->create(['repo' => 'web', 'started_by_user_id' => $this->requester->id]);
    CoOwnerRequest::factory()->create(['task_id' => $decided->id, 'repository_id' => $this->web->id, 'status' => CoOwnerRequestStatus::Approved]);

    $decidedCards = listsCardsFor(listsCardsThread($decided), $this->requester);

    expect($decidedCards['card'])->toBeNull()->and($decidedCards['coOwner']['status'])->toBe('approved');
});

it('shows the stop card for a failed task with a stop block and for a cancelled one', function () {
    $failed = YakTask::factory()->failed()->create(['repo' => 'web', 'stop_kind' => StopKind::YakStopped, 'stop_summary' => 'Tests kept failing.']);
    $cancelled = YakTask::factory()->create(['repo' => 'web', 'status' => TaskStatus::Cancelled]);

    $stopped = listsCardsFor(listsCardsThread($failed), $this->requester);
    $cancelledCards = listsCardsFor(listsCardsThread($cancelled), $this->requester);

    expect($stopped['card'])->toBe('stopped')
        ->and($stopped['stopped'])->toMatchArray(['kind' => 'yak_stopped', 'summary' => 'Tests kept failing.'])
        ->and($cancelledCards['card'])->toBe('stopped')
        ->and($cancelledCards['stopped']['kind'])->toBe('cancelled');
});

it('gives the card by priority when two apply', function () {
    $coOwner = User::factory()->withGitHub()->create();
    $task = YakTask::factory()->failed()->create(['repo' => 'web', 'stop_kind' => StopKind::YakStopped, 'stop_summary' => 'Stopped.', 'started_by_user_id' => $this->requester->id, 'early_warning' => ['areas' => [['name' => 'Billing', 'risk' => 'high']], 'state' => 'shown']]);
    $thread = listsCardsThread($task);

    expect(listsCardsFor($thread, $this->requester)['card'])->toBe('early_warning');

    $task->update(['early_warning' => null]);
    $request = CoOwnerRequest::factory()->create(['task_id' => $task->id, 'repository_id' => $this->web->id, 'asked_user_ids' => [$coOwner->id]]);

    expect(listsCardsFor($thread, $this->requester)['card'])->toBe('co_owner');

    $request->update(['status' => CoOwnerRequestStatus::Withdrawn]);

    expect(listsCardsFor($thread, $this->requester)['card'])->toBe('stopped');
});

it('computes the action flags like the task page for the same task', function () {
    $task = YakTask::factory()->failed()->create(['repo' => 'web', 'pr_url' => null]);
    $thread = listsCardsThread($task);

    $expected = TaskDetailData::actions($task, $task, null, false);
    $actions = listsCardsFor($thread, $this->requester)['actions'];

    expect($actions)->toMatchArray([
        'canRetry' => $expected['canRetry'],
        'canCancel' => $expected['canCancel'],
        'canMove' => $expected['canReroute'],
        'moveTargets' => $expected['rerouteTargets'],
        'canRequestReview' => false,
        'canRetryRender' => false,
        'canStop' => false,
    ])->and($actions['canRetry'])->toBeTrue()->and($actions['moveTargets'])->toBe(['api']);
});

it('shows a person who cannot see the thread the card with no actions, and a person it is shared with the actions', function () {
    $task = YakTask::factory()->failed()->create(['repo' => 'web', 'stop_kind' => StopKind::YakStopped, 'stop_summary' => 'Stopped.']);
    $thread = listsCardsThread($task);
    $thread->forceFill(['visibility' => 'private', 'owner_user_id' => User::factory()->create()->id])->save();
    $viewer = User::factory()->create();
    ThreadShare::query()->create(['thread_id' => $thread->id, 'user_id' => $viewer->id]);

    $cards = listsCardsFor($thread->fresh(), User::factory()->create());

    expect($cards['card'])->toBe('stopped')
        ->and(array_filter($cards['actions']))->toBe([])
        ->and(array_filter(listsCardsFor($thread->fresh(), $viewer)['actions']))->not->toBe([]);
});

it('gives no card and no actions on a closed, a moved or a legacy thread', function (array $state) {
    $task = YakTask::factory()->failed()->create(['repo' => 'web', 'stop_kind' => StopKind::YakStopped, 'stop_summary' => 'Stopped.']);
    $thread = listsCardsThread($task);
    $thread->update($state);

    $cards = listsCardsFor($thread->fresh(), $this->requester);

    expect($cards['card'])->toBeNull()->and($cards['stopped'])->toBeNull()->and(array_filter($cards['actions']))->toBe([]);
})->with([
    'closed' => [['status' => 'closed', 'closed_at' => now(), 'close_reason' => 'merged']],
    'moved' => [['status' => 'closed', 'closed_at' => now(), 'close_reason' => 'moved']],
    'legacy' => [['is_legacy' => true]],
]);

it('attaches the chosen repository and starts the run', function () {
    [$thread, $task] = listsQuestionThread($this->requester);

    $this->actingAs($this->requester)->post(route('threads.repository-answer.store', $thread), ['repo' => 'api'])
        ->assertRedirect(route('threads.show', $thread))
        ->assertSessionHas('success', 'Starting in api.');

    expect($thread->fresh()->repo)->toBe('api')
        ->and($task->fresh()->repo)->toBe('api')
        ->and($task->fresh()->status)->toBe(TaskStatus::Pending);
    Queue::assertPushed(RunYakJob::class);
});

it('attaches a chosen active repository when the task offered no options, and shows the same options on the card', function () {
    [$thread, $task] = listsOfferingThread($this->requester, null);

    expect(ThreadCardsData::for($thread, $this->requester)['repositoryQuestion']['options'])->toBe(['api', 'web']);

    $this->actingAs($this->requester)->post(route('threads.repository-answer.store', $thread), ['repo' => 'web'])
        ->assertSessionHas('success', 'Starting in web.');

    expect($thread->fresh()->repo)->toBe('web')->and($task->fresh()->status)->toBe(TaskStatus::Pending);
    Queue::assertPushed(RunYakJob::class, 1);
});

it('attaches only an offered and active repository, once', function () {
    Repository::factory()->create(['slug' => 'old', 'is_active' => false]);
    [$thread, $task] = listsOfferingThread($this->requester, ['old', 'web']);

    expect(ThreadCardsData::for($thread, $this->requester)['repositoryQuestion']['options'])->toBe(['web']);

    $this->actingAs($this->requester)->post(route('threads.repository-answer.store', $thread), ['repo' => 'old'])
        ->assertSessionHas('error', 'Yak could not start in that repository. Pick another one.')
        ->assertSessionMissing('success');

    expect($thread->fresh()->hasRepository())->toBeFalse();
    Queue::assertNothingPushed();

    [$other, $otherTask] = listsQuestionThread($this->requester);

    $this->actingAs($this->requester)->post(route('threads.repository-answer.store', $other), ['repo' => 'elsewhere'])
        ->assertSessionHas('error', 'Yak could not start in that repository. Pick another one.');
    $this->post(route('threads.repository-answer.store', $other))->assertSessionHasErrors('repo');
    expect($other->fresh()->hasRepository())->toBeFalse();

    $this->post(route('threads.repository-answer.store', $other), ['repo' => 'web']);
    $this->post(route('threads.repository-answer.store', $other->fresh()), ['repo' => 'api'])
        ->assertSessionHas('error', 'This thread already has a repository.');
    expect($other->fresh()->repo)->toBe('web');
});

it('masks the early warning pick and the co-owner decision for a person who cannot see the thread, and shows them to a person it is shared with', function () {
    $owner = User::factory()->create();
    $task = YakTask::factory()->create(['repo' => 'web', 'started_by_user_id' => $this->requester->id, 'early_warning' => ['areas' => [['name' => 'Billing', 'risk' => 'high']], 'state' => 'shown']]);
    $thread = Thread::query()->findOrFail($task->thread_id);
    $thread->forceFill(['visibility' => 'private', 'owner_user_id' => $owner->id])->save();
    ThreadShare::query()->create(['thread_id' => $thread->id, 'user_id' => $this->requester->id]);

    expect(ThreadCardsData::for($thread->fresh(), $this->requester)['earlyWarning']['canPick'])->toBeTrue()
        ->and(ThreadCardsData::for($thread->fresh(), User::factory()->create())['earlyWarning']['canPick'])->toBeFalse();

    $held = YakTask::factory()->awaitingCoOwner()->create(['started_by_user_id' => $this->requester->id]);
    CoOwnerRequest::factory()->create(['task_id' => $held->id]);
    $heldThread = Thread::query()->findOrFail($held->thread_id);

    expect(ThreadCardsData::for($heldThread, $this->requester)['coOwner']['canDecide'])->toBeTrue();

    $heldThread->forceFill(['visibility' => 'private', 'owner_user_id' => $owner->id])->save();
    ThreadShare::query()->create(['thread_id' => $heldThread->id, 'user_id' => $this->requester->id]);

    expect(ThreadCardsData::for($heldThread->fresh(), $this->requester)['coOwner']['canDecide'])->toBeTrue()
        ->and(ThreadCardsData::for($heldThread->fresh(), User::factory()->create())['coOwner']['canDecide'])->toBeFalse();
});

it('lets a person a private thread is shared with answer the repository question and hides it from a stranger', function () {
    [$thread] = listsQuestionThread($this->requester);
    $thread->forceFill(['visibility' => 'private', 'owner_user_id' => $this->requester->id])->save();
    $viewer = User::factory()->create();
    ThreadShare::query()->create(['thread_id' => $thread->id, 'user_id' => $viewer->id]);

    expect(ThreadCardsData::for($thread, User::factory()->create())['repositoryQuestion']['canAnswer'])->toBeFalse()
        ->and(ThreadCardsData::for($thread, $viewer)['repositoryQuestion']['canAnswer'])->toBeTrue();

    $this->actingAs(User::factory()->create())->post(route('threads.repository-answer.store', $thread), ['repo' => 'api'])->assertNotFound();

    expect($thread->fresh()->hasRepository())->toBeFalse();
    Queue::assertNothingPushed();

    $this->actingAs($viewer)->post(route('threads.repository-answer.store', $thread), ['repo' => 'api'])->assertSessionHas('success', 'Starting in api.');
});

it('refuses a message from a person who cannot see the thread, including the stopped reply path, creating nothing', function () {
    $owner = User::factory()->create();
    $viewer = User::factory()->create();
    $task = YakTask::factory()->failed()->create(['repo' => 'web', 'pr_url' => null, 'mode' => TaskMode::Fix, 'stop_kind' => StopKind::YakStopped, 'stop_summary' => 'Stopped.', 'started_by_user_id' => $owner->id]);
    $thread = Thread::query()->findOrFail($task->thread_id);
    $thread->forceFill(['visibility' => 'private', 'owner_user_id' => $owner->id])->save();

    expect(fn () => app(ThreadMessageSender::class)->send($thread->fresh(), $viewer, new ThreadMessageInput('hello', null, null, null, MessageDelivery::Steer, null)))
        ->toThrow(ThreadActionRefused::class, 'You cannot send messages to this thread.');

    $this->withHeaders(phoneHeadersFor($viewer))->postJson(appThreadPath($thread, '/messages'), ['message' => 'hello', 'send_key' => '6f1d7c0e-5b7a-4a52-9c1e-0d2f3a4b5c6d'])->assertNotFound();

    expect(PendingSteeringMessage::query()->count())->toBe(0)->and($task->fresh()->status)->toBe(TaskStatus::Failed);
    Queue::assertNothingPushed();
});

it('shows a failed walkthrough render with its error and the retry flag', function () {
    $task = YakTask::factory()->create(['repo' => 'web']);
    $thread = listsCardsThread($task);
    Artifact::factory()->video()->create(['yak_task_id' => $task->id]);
    VideoMetric::factory()->failed()->create(['yak_task_id' => $task->id, 'error' => 'ffmpeg exited with 1']);

    $walkthrough = ThreadWalkthroughData::for($thread);

    expect($walkthrough)->toMatchArray(['isRenderFailed' => true, 'renderError' => 'ffmpeg exited with 1', 'canRetryRender' => true, 'video' => null]);
});

it('offers continuing after setup and the failed setup run on the repository notice', function () {
    $setupTask = YakTask::factory()->create(['repo' => 'web', 'mode' => TaskMode::Setup]);
    $repository = Repository::factory()->create(['slug' => 'fresh', 'is_active' => true, 'setup_status' => 'failed', 'setup_task_id' => $setupTask->id, 'sandbox_snapshot' => null]);
    $task = YakTask::factory()->failed()->create(['repo' => $repository->slug, 'started_by_user_id' => $this->requester->id]);
    $thread = listsCardsThread($task);
    $thread->forceFill(['blocked_reason' => ThreadBlockReason::RepositorySetupFailed])->save();

    $notice = ThreadNoticeData::for($thread->fresh(), $this->requester);

    expect($notice)->toMatchArray(['kind' => 'repository_setup_failed', 'canContinueAfterSetup' => true, 'failedSetupRunUrl' => route('repos.runs.show', [$repository, $setupTask])]);

    $task->update(['resume_after_setup_at' => now()]);

    expect(ThreadNoticeData::for($thread->fresh(), $this->requester)['canContinueAfterSetup'])->toBeFalse();
});

it('shows the stopped composer and retries the task with the note, but not for a thread with a pull request', function () {
    $task = YakTask::factory()->failed()->create(['repo' => 'web', 'stop_kind' => StopKind::YakStopped, 'stop_summary' => 'Stopped.', 'started_by_user_id' => $this->requester->id]);
    $thread = listsCardsThread($task);

    $this->actingAs($this->requester)->get("/threads/{$thread->public_id}")->assertInertia(fn (Assert $page) => $page->where('composer.state', 'stopped'));

    $this->post(route('threads.messages.store', $thread), ['message' => 'use the helper'])
        ->assertRedirect()
        ->assertSessionHas('success', 'Trying again with your note.');

    expect($task->fresh()->status)->toBe(TaskStatus::Pending)
        ->and($task->fresh()->description)->toContain('use the helper');
    Queue::assertPushed(RunYakJob::class, 1);

    $withPullRequest = YakTask::factory()->failed()->create(['repo' => 'web', 'pr_url' => 'https://github.com/o/r/pull/9']);

    $this->actingAs($this->requester)->get('/threads/' . listsCardsThread($withPullRequest)->public_id)->assertInertia(fn (Assert $page) => $page->where('composer.state', 'idle'));
});

it('keeps the starter of a stopped task and passes the author to the note', function () {
    $other = User::factory()->create();
    $task = YakTask::factory()->failed()->create(['repo' => 'web', 'pr_url' => null, 'stop_kind' => StopKind::YakStopped, 'stop_summary' => 'Stopped.', 'started_by_user_id' => $this->requester->id]);
    $thread = Thread::query()->findOrFail($task->thread_id);

    $this->mock(StoppedTaskReplies::class)->shouldReceive('handle')->once()
        ->withArgs(fn (YakTask $head, string $message, string $source, ?string $authorName, $afterNoteQueued, ?int $authorUserId) => $head->is($task) && $authorUserId === $other->id)
        ->andReturn('Trying again with your note.');

    $this->actingAs($other)->post(route('threads.messages.store', $thread), ['message' => 'use the helper'])->assertRedirect();

    expect($task->fresh()->started_by_user_id)->toBe($this->requester->id);
});

it('titles the stop as an expired co-owner request only when the head task expired with its own request', function () {
    $first = YakTask::factory()->create(['repo' => 'web', 'status' => TaskStatus::Expired]);
    CoOwnerRequest::factory()->create(['task_id' => $first->id, 'repository_id' => $this->web->id, 'status' => CoOwnerRequestStatus::Expired, 'decided_at' => now()]);
    $thread = listsCardsThread($first);

    $this->actingAs($this->requester)->get("/threads/{$thread->public_id}")->assertInertia(fn (Assert $page) => $page->where('isExpiredCoOwnerStop', true));

    YakTask::factory()->failed()->create(['repo' => 'web', 'thread_id' => $thread->id, 'parent_task_id' => $first->id, 'stop_kind' => StopKind::YakStopped, 'stop_summary' => 'Tests kept failing.']);

    $this->actingAs($this->requester)->get("/threads/{$thread->public_id}")->assertInertia(fn (Assert $page) => $page
        ->where('isExpiredCoOwnerStop', false)
        ->where('stopped.summary', 'Tests kept failing.'));
});

it('offers a review when only the primary row records the pull request', function () {
    $this->web->update(['pr_review_enabled' => true]);
    $task = YakTask::factory()->success()->create(['repo' => 'web', 'branch_name' => 'yak/web', 'pr_url' => null, 'pr_number' => null]);
    $thread = listsCardsThread($task);

    expect(listsCardsFor($thread, $this->requester)['actions']['canRequestReview'])->toBeFalse();

    $thread->primaryRepository()->first()?->delete();
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => 'web', 'role' => 'primary', 'pull_request_url' => 'https://github.com/acme/web/pull/7', 'pull_request_number' => 7]);

    expect(listsCardsFor($thread->fresh(), $this->requester)['actions']['canRequestReview'])->toBeTrue()
        ->and($task->fresh()->pr_url)->toBeNull();
});

it('answers a JSON request on a thread route and on an app API route with the JSON refusal', function () {
    Route::middleware('web')->post('/round-one/threads', fn () => throw ThreadActionRefused::because(ThreadActionRefused::THREAD_CLOSED, 'Closed.'))->name('threads.round-one');

    $this->actingAs($this->requester)->postJson('/round-one/threads')->assertStatus(409)->assertJsonPath('message', 'Closed.');

    $owner = User::factory()->create();
    $thread = Thread::factory()->create(['status' => 'closed', 'closed_at' => now(), 'close_reason' => 'merged', 'owner_user_id' => $owner->id, 'created_by_user_id' => $owner->id]);
    YakTask::factory()->create(['thread_id' => $thread->id]);

    $this->withHeaders(phoneHeadersFor($owner))->postJson(appThreadPath($thread, '/messages'), ['message' => 'hi', 'send_key' => '6f1d7c0e-5b7a-4a52-9c1e-0d2f3a4b5c6e'])
        ->assertStatus(409)->assertJsonPath('error', ThreadActionRefused::THREAD_CLOSED);
});
