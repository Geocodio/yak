<?php

use App\DataTransferObjects\ClarificationQuestion;
use App\DataTransferObjects\ResolvedAccount;
use App\Enums\RepositoryPermission;
use App\Enums\StopKind;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Enums\TurnState;
use App\Jobs\RenderVideoJob;
use App\Jobs\RunYakJob;
use App\Jobs\SetupYakJob;
use App\Jobs\Threads\RunThreadTaskActionJob;
use App\Models\ActionRun;
use App\Models\Artifact;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\ThreadShare;
use App\Models\User;
use App\Models\YakTask;
use App\Services\ThreadBuilder;
use App\Services\Threads\QueuedMessages;
use App\Services\Threads\ThreadLiveQuestions;
use App\Services\Threads\ThreadParticipants;
use App\Services\Threads\ThreadTurns;
use App\YakPromptBuilder;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

require_once __DIR__ . '/../../Support/ThreadTurnHelpers.php';
require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';

beforeEach(function (): void {
    $this->withoutVite();
    Queue::fake();
    Process::fake(['*' => Process::result(exitCode: 0)]);
    Repository::factory()->create(['slug' => 'web', 'is_active' => true]);
    $this->user = User::factory()->create();
});

/**
 * @param  array<string, mixed>  $attributes
 */
function threadRuntimeTask(array $attributes = []): YakTask
{
    return YakTask::factory()->create(['mode' => TaskMode::Fix, 'repo' => 'web', 'pr_url' => null, 'status' => TaskStatus::Failed, ...$attributes]);
}

function threadRuntimeThreadOf(YakTask $task): Thread
{
    return Thread::query()->withoutGlobalScopes()->findOrFail($task->thread_id);
}

function threadRuntimeQueuedMessage(YakTask $root, ?User $author = null): PendingSteeringMessage
{
    return PendingSteeringMessage::create(['author_user_id' => $author?->id, 'mode' => 'queue', 'root_task_id' => $root->id, 'text' => 'and the footer', 'source' => 'web', 'uuid' => (string) Str::uuid()]);
}

function threadRuntimeApiRepository(): Repository
{
    return Repository::factory()->create(['slug' => 'api', 'is_active' => true]);
}

function threadRuntimeQuestionRound(YakTask $task): void
{
    $task->recordClarificationRound([ClarificationQuestion::fromArray([
        'id' => 'scope', 'header' => 'Scope', 'question' => 'Which scope?',
        'options' => [['label' => 'Small'], ['label' => 'Large']], 'multi_select' => false,
    ])], 'One decision.');
}

it('hides every action of a private thread from a stranger and lets a person it is shared with reach each one', function (): void {
    threadRuntimeApiRepository();
    [$thread, $run] = runningTurnFor();
    $thread->forceFill(['repo' => 'web', 'visibility' => 'private', 'owner_user_id' => User::factory()->create()->id])->save();
    $task = threadRuntimeTask(['thread_id' => $thread->id]);
    $message = threadRuntimeQueuedMessage($task);
    $viewer = User::factory()->create();
    ThreadShare::query()->create(['thread_id' => $thread->id, 'user_id' => $viewer->id]);
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('interrupt')->once();
    $fakes['sandbox']->shouldReceive('destroy')->byDefault();
    $fakes['resolver']->shouldReceive('forNewThread')->andReturn(new ResolvedAccount(null, 'sonnet'));

    // The order matters for the viewer: the move goes last because it leaves the thread.
    $actions = [
        ['post', 'threads.stop', [$thread]],
        ['patch', 'threads.queued-messages.update', [$thread, $message->id]],
        ['delete', 'threads.queued-messages.destroy', [$thread, $message->id]],
        ['post', 'threads.step-limit.store', [$thread]],
        ['post', 'threads.clarification-answers.store', [$thread]],
        ['post', 'threads.request-review', [$thread]],
        ['post', 'threads.retry-render', [$thread]],
        ['post', 'threads.walkthrough.skip-filming', [$thread]],
        ['post', 'threads.setup-and-continue', [$thread]],
        ['post', 'threads.retry', [$thread]],
        ['delete', 'threads.cancel-retry', [$thread]],
        ['post', 'threads.cancel', [$thread]],
        ['post', 'threads.move', [$thread]],
    ];
    $data = ['repo' => 'api', 'mode' => 'queue', 'text' => 'hijacked', 'answers' => []];

    $this->actingAs(User::factory()->create());
    foreach ($actions as [$method, $name, $parameters]) {
        expect($this->{$method}(route($name, $parameters), $data)->status())->toBe(404, $name);
    }

    expect($task->fresh()->status)->toBe(TaskStatus::Failed)
        ->and($run->fresh()->turn_state)->toBe(TurnState::Running)
        ->and($message->fresh()->text)->toBe('and the footer');
    Queue::assertNothingPushed();

    $this->actingAs($viewer);
    foreach ($actions as [$method, $name, $parameters]) {
        expect($this->{$method}(route($name, $parameters), $data)->status())->not->toBeIn([403, 404, 500], $name);

        if ($name === 'threads.stop') {
            expect($run->fresh()->turn_state)->toBe(TurnState::Interrupted);
        }
    }

    expect(PendingSteeringMessage::query()->whereKey($message->id)->exists())->toBeFalse();
});

it('says what there is nothing to do with on a thread without a task', function (): void {
    $thread = Thread::factory()->create(['repo' => 'web']);
    $this->actingAs($this->user);

    foreach ([
        'threads.retry' => 'retry',
        'threads.setup-and-continue' => 'retry',
        'threads.cancel' => 'cancel',
        'threads.move' => 'move',
        'threads.request-review' => 'review',
        'threads.retry-render' => 'render',
    ] as $name => $verb) {
        $this->postJson(route($name, $thread), ['repo' => 'api'])->assertStatus(422)->assertJsonValidationErrors('thread');
        $this->post(route($name, $thread), ['repo' => 'api'])->assertSessionHas('error', "This thread has nothing to {$verb}.");
        session()->forget('error');
    }

    $this->post(route('threads.clarification-answers.store', $thread), ['answers' => ['x' => ['choices' => ['a']]]])
        ->assertRedirect()->assertSessionHas('error');
    Queue::assertNothingPushed();
});

it('refuses every action on a closed thread and every start without a repository', function (): void {
    $task = threadRuntimeTask(['pr_url' => 'https://github.com/o/r/pull/1']);
    $thread = threadRuntimeThreadOf($task);
    $this->actingAs($this->user);

    $thread->update(['repo' => Thread::UNKNOWN_REPOSITORY]);
    foreach (['threads.retry', 'threads.setup-and-continue', 'threads.request-review', 'threads.retry-render'] as $name) {
        $this->post(route($name, $thread))->assertSessionHas('error', 'Pick a repository first.');
        session()->forget('error');
    }

    $thread->update(['repo' => 'web', 'status' => 'closed', 'closed_at' => now(), 'close_reason' => 'merged']);
    foreach (['threads.retry', 'threads.cancel', 'threads.move', 'threads.setup-and-continue', 'threads.request-review', 'threads.retry-render'] as $name) {
        $this->post(route($name, $thread), ['repo' => 'api'])->assertRedirect(route('threads.show', $thread))->assertSessionHas('error', 'This thread is closed.');
        session()->forget('error');
    }

    $thread->update(['is_legacy' => true]);
    $this->post(route('threads.retry', $thread))->assertSessionHas('error', 'This thread has nothing to retry.');

    expect($task->fresh()->status)->toBe(TaskStatus::Failed);
    Queue::assertNothingPushed();
});

it('retries the head task in a queued job and clears its stop', function (): void {
    $first = threadRuntimeTask(['status' => TaskStatus::Success]);
    $thread = threadRuntimeThreadOf($first);
    $head = threadRuntimeTask(['thread_id' => $thread->id, 'parent_task_id' => $first->id, 'error_log' => 'boom', 'stop_kind' => StopKind::YakStopped, 'stop_summary' => 'Stopped.']);

    $this->actingAs($this->user)->post(route('threads.retry', $thread))->assertRedirect(route('threads.show', $thread));

    Queue::assertPushed(RunThreadTaskActionJob::class);
    Queue::assertNotPushed(RunYakJob::class);
    Http::assertNothingSent();
    runPushedJobs(RunThreadTaskActionJob::class);

    Queue::assertPushed(RunYakJob::class);
    $head->refresh();
    expect($head->status)->toBe(TaskStatus::Pending)
        ->and($head->error_log)->toBeNull()
        ->and($head->stop_kind)->toBeNull()
        ->and($head->stop_summary)->toBeNull()
        ->and($first->fresh()->status)->toBe(TaskStatus::Success);
});

it('stops the running turn, cancels the head task and names who did it', function (): void {
    [$thread, $run] = runningTurnFor();
    $thread->update(['repo' => 'web']);
    $task = threadRuntimeTask(['thread_id' => $thread->id, 'status' => TaskStatus::Running]);
    app(ThreadParticipants::class)->record($thread, User::factory()->create());
    fakeTurnCollaborators()['commands']->shouldReceive('interrupt')->once();

    $this->actingAs($this->user)->post(route('threads.cancel', $thread))->assertRedirect(route('threads.show', $thread));

    expect($run->refresh()->turn_state)->toBe(TurnState::Interrupted)
        ->and($run->stopped_by_user_id)->toBe($this->user->id)
        ->and(ThreadTurns::activeTurn($thread))->toBeNull()
        ->and($task->fresh()->status)->toBe(TaskStatus::Cancelled)
        ->and(ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'action')->sole()->payload['actor']['id'])->toBe($this->user->id);
});

it('sets up a repository, renders a walkthrough again and keeps a finished task when it cannot act', function (): void {
    $this->actingAs($this->user);

    $done = threadRuntimeTask(['status' => TaskStatus::Success]);
    $this->post(route('threads.cancel', threadRuntimeThreadOf($done)))->assertSessionHas('error', 'This task cannot be cancelled right now.');
    expect($done->fresh()->status)->toBe(TaskStatus::Success);
    $this->post(route('threads.request-review', threadRuntimeThreadOf($done)))->assertSessionHas('error', 'This thread has nothing to review.');

    $repository = Repository::factory()->create(['slug' => 'fresh', 'setup_status' => 'failed', 'sandbox_snapshot' => null, 'is_active' => true]);
    $waiting = threadRuntimeTask(['repo' => $repository->slug, 'error_log' => 'not set up']);
    $this->post(route('threads.setup-and-continue', threadRuntimeThreadOf($waiting)))->assertSessionHas('success');
    Queue::assertPushed(SetupYakJob::class, 1);
    expect($waiting->fresh()->resume_after_setup_at)->not->toBeNull()
        ->and($repository->fresh()->setup_status)->toBe('pending');

    $filmed = threadRuntimeTask(['status' => TaskStatus::Success, 'branch_name' => 'yak/x']);
    Artifact::factory()->for($filmed, 'task')->create(['role' => 'raw', 'type' => 'video']);
    $this->post(route('threads.retry-render', threadRuntimeThreadOf($filmed)))
        ->assertRedirect(route('threads.show', threadRuntimeThreadOf($filmed)))
        ->assertSessionHas('success', 'Re-rendering the walkthrough.');
    Queue::assertPushed(RenderVideoJob::class);
});

it('moves the head task to a new thread that stays as private as the old one', function (): void {
    threadRuntimeApiRepository();
    $task = threadRuntimeTask();
    $old = threadRuntimeThreadOf($task);
    $owner = User::factory()->create();
    $old->forceFill(['visibility' => 'private', 'owner_user_id' => $owner->id])->save();
    $sharedWith = User::factory()->create();
    ThreadShare::query()->create(['thread_id' => $old->id, 'user_id' => $sharedWith->id]);

    $this->actingAs($owner)->post(route('threads.move', $old), ['repo' => 'nope'])->assertSessionHas('error', 'Repository not found or inactive.');
    expect($task->fresh()->repo)->toBe('web');

    $response = $this->post(route('threads.move', $old), ['repo' => 'api']);

    $new = threadRuntimeThreadOf($task->fresh());
    $response->assertRedirect(route('threads.show', $new))->assertSessionHas('success', 'Task moved to api.');
    expect($new->id)->not->toBe($old->id)
        ->and($new->repo)->toBe('api')
        ->and($task->fresh()->repo)->toBe('api')
        ->and(Thread::query()->withoutGlobalScopes()->findOrFail($old->id)->isOpen())->toBeFalse()
        ->and($new->visibility->value)->toBe('private')
        ->and($new->owner_user_id)->toBe($owner->id)
        ->and($new->shares()->pluck('user_id')->all())->toBe([$sharedWith->id]);
});

it('does not move a task into a repository that the person cannot open on GitHub', function (): void {
    askGitHubWhoOpensRepositories();
    $api = threadRuntimeApiRepository();
    letOpen(Repository::query()->where('slug', 'web')->sole(), RepositoryPermission::Write, $this->user);
    letOpen($api, RepositoryPermission::Write, User::factory()->create());
    $task = threadRuntimeTask();
    $thread = threadRuntimeThreadOf($task);

    $this->actingAs($this->user->fresh())->post(route('threads.move', $thread), ['repo' => 'api'])->assertSessionHas('error');

    expect($task->fresh()->repo)->toBe('web')
        ->and($task->fresh()->thread_id)->toBe($thread->id);
});

it('stops a running turn before a move and attaches the repository to a thread without one', function (): void {
    threadRuntimeApiRepository();
    [$old, $run] = runningTurnFor();
    $old->update(['repo' => 'web']);
    $running = threadRuntimeTask(['thread_id' => $old->id, 'status' => TaskStatus::Running]);
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('interrupt')->once();
    $fakes['sandbox']->shouldReceive('destroy')->once();
    $fakes['resolver']->shouldReceive('forNewThread')->andReturn(new ResolvedAccount(null, 'sonnet'));
    $this->actingAs($this->user);

    $this->post(route('threads.move', $old), ['repo' => 'api'])->assertRedirect();

    expect($run->refresh()->turn_state)->toBe(TurnState::Interrupted)
        ->and($running->fresh()->thread_id)->not->toBe($old->id)
        ->and($running->fresh()->repo)->toBe('api');

    $bare = threadRuntimeTask(['repo' => Thread::UNKNOWN_REPOSITORY]);
    $thread = threadRuntimeThreadOf($bare);
    $thread->update(['repo' => Thread::UNKNOWN_REPOSITORY]);

    $this->post(route('threads.move', $thread), ['repo' => 'api'])->assertRedirect(route('threads.show', $thread));

    expect($thread->fresh()->repo)->toBe('api')
        ->and($thread->fresh()->isOpen())->toBeTrue();
});

it('edits and withdraws a queued message of its own thread only', function (): void {
    $task = threadRuntimeTask(['status' => TaskStatus::Running]);
    $thread = threadRuntimeThreadOf($task);
    $message = threadRuntimeQueuedMessage($task, $this->user);
    $foreign = threadRuntimeQueuedMessage(threadRuntimeTask(['status' => TaskStatus::Running]));
    $this->actingAs($this->user);

    $this->patch(route('threads.queued-messages.update', [$thread, $message->id]), ['mode' => 'queue', 'text' => 'and the header'])->assertRedirect(route('threads.show', $thread));
    expect($message->fresh()->text)->toBe('and the header');

    $this->delete(route('threads.queued-messages.destroy', [$thread, $message->uuid]))->assertRedirect(route('threads.show', $thread));
    expect(PendingSteeringMessage::query()->whereKey($message->id)->exists())->toBeFalse();

    foreach ([
        ['patch', route('threads.queued-messages.update', [$thread, $foreign->id])],
        ['delete', route('threads.queued-messages.destroy', [$thread, $foreign->uuid])],
        ['delete', route('threads.queued-messages.destroy', [$thread, 999999])],
    ] as [$method, $url]) {
        session()->forget('error');
        $this->{$method}($url, ['mode' => 'queue', 'text' => 'hijacked'])->assertSessionHas('error', QueuedMessages::DELIVERED_SENTENCE);
    }

    expect($foreign->fresh()->text)->toBe('and the footer');
});

it('answers or cancels the open questions of the head task from the thread', function (): void {
    $this->actingAs($this->user);
    $task = threadRuntimeTask(['status' => TaskStatus::AwaitingClarification, 'clarification_expires_at' => now()->addDay()]);
    threadRuntimeQuestionRound($task);
    $url = route('threads.clarification-answers.store', threadRuntimeThreadOf($task));

    $this->post($url, ['answers' => ['scope' => ['choices' => ['Small'], 'other' => null]]])
        ->assertRedirect(route('threads.show', threadRuntimeThreadOf($task)))
        ->assertSessionHas('success', 'Sent to Yak.');
    expect($task->fresh()->status)->toBe(TaskStatus::Pending);
    Queue::assertPushed(RunYakJob::class, 1);
    $this->post($url, ['answers' => ['scope' => ['choices' => ['Large'], 'other' => null]]])->assertRedirect(route('threads.show', threadRuntimeThreadOf($task)));

    $parked = threadRuntimeTask(['status' => TaskStatus::AwaitingClarification]);
    threadRuntimeQuestionRound($parked);
    session()->forget('success');

    $this->post(route('threads.clarification-answers.store', threadRuntimeThreadOf($parked)), ['cancel' => true])
        ->assertRedirect(route('threads.show', threadRuntimeThreadOf($parked)))
        ->assertSessionHas('success', 'Sent to Yak.');

    $parked->refresh();
    expect($parked->status)->toBe(TaskStatus::Pending)
        ->and(YakPromptBuilder::clarificationAnswersPrompt($parked))->toBe(ThreadLiveQuestions::CANCEL_MESSAGE)
        ->and(ThreadBuilder::answeredQuestions($parked->clarificationRounds()[0])['cancelled'])->toBeTrue();
    Queue::assertPushed(RunYakJob::class, 2);
});

it('requests a full review of the pull request and links its thread only for a person who can see it', function (): void {
    useGitHubAppKey();
    config()->set('yak.channels.github.installation_id', 12345);
    $author = linkGitHubPerson();
    $repository = Repository::factory()->create(['slug' => 'acme/api', 'is_active' => true, 'pr_review_enabled' => true, 'git_url' => 'https://github.com/acme/api.git', 'github_full_name' => 'acme/api']);
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response(['token' => 'tok', 'expires_at' => now()->addHour()->toIso8601String()]),
        'api.github.com/repos/acme/api/pulls/77' => Http::response([
            'html_url' => 'https://github.com/acme/api/pull/77', 'number' => 77, 'title' => 'Some PR', 'body' => '', 'state' => 'open', 'draft' => false,
            'user' => ['login' => 'alex', 'id' => TEST_GITHUB_PERSON_ID], 'head' => ['ref' => 'feat/x', 'sha' => 'new-head-sha', 'repo' => ['full_name' => 'acme/api']], 'base' => ['ref' => 'main', 'sha' => 'base-sha'],
        ]),
    ]);
    $task = threadRuntimeTask(['repo' => 'acme/api', 'status' => TaskStatus::Success, 'branch_name' => 'yak/x', 'pr_url' => 'https://github.com/acme/api/pull/77', 'pr_number' => 77]);
    $this->actingAs($this->user)->post(route('threads.request-review', threadRuntimeThreadOf($task)))->assertRedirect();
    Queue::assertPushed(RunThreadTaskActionJob::class);

    // The person loses access to the repository before the job runs.
    askGitHubWhoOpensRepositories();
    letOpen($repository, RepositoryPermission::Write, $author);
    // A worker has no signed-in person.
    auth()->guard()->logout();
    runPushedJobs(RunThreadTaskActionJob::class);

    $run = ActionRun::query()->where('kind', 'task.request-review')->sole();
    $review = YakTask::query()->withoutGlobalScopes()->where('mode', TaskMode::Review)->latest('id')->firstOrFail();
    expect($run->status)->toBe('done')
        ->and($run->result['threadId'] ?? null)->toBeNull()
        ->and(json_decode((string) $review->context, true)['review_scope'])->toBe('full');
});
