<?php

use App\Enums\TaskStatus;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadVisibility;
use App\Events\ThreadEventBroadcast;
use App\Models\PendingSteeringMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadComment;
use App\Models\ThreadEvent;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\ThreadDeleter;
use App\Services\Threads\ThreadParticipants;
use App\Services\Threads\ThreadSandbox;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Facades\Event;

require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';
require_once __DIR__ . '/../../Support/LiveQuestionHelpers.php';

/**
 * A thread Priya started through the real start path, idle, with Jonas able to see it.
 *
 * @return array{0: Thread, 1: YakTask, 2: User, 3: User}
 */
function startedByPriya(): array
{
    [$thread, $task] = threadWithTask();
    $priya = User::factory()->create(['name' => 'Priya Nair']);
    $jonas = User::factory()->create(['name' => 'Jonas Lund']);
    app(ThreadParticipants::class)->record($thread, $priya);

    return [$thread, $task, $priya, $jonas];
}

function commentEvents(Thread $thread)
{
    return ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'comment')->orderBy('sequence')->get();
}

function postComment(Thread $thread, User $author, string $body, ?string $sendKey = null)
{
    return test()->actingAs($author)->postJson(route('threads.comments.store', $thread), array_filter(['body' => $body, 'send_key' => $sendKey]));
}

it('stores the comment with its author and a stored comment event', function () {
    [$thread, , , $jonas] = startedByPriya();

    postComment($thread, $jonas, 'The Won column is the one to rename')->assertOk()->assertExactJson(['status' => 'sent']);

    $comment = ThreadComment::query()->sole();
    $event = commentEvents($thread)->sole();

    expect($comment->author_user_id)->toBe($jonas->id)
        ->and($comment->author_name)->toBe('Jonas Lund')
        ->and($comment->body)->toBe('The Won column is the one to rename')
        ->and($comment->event_sequence)->toBe($event->sequence)
        ->and(array_keys($event->payload))->toBe(['id', 'author', 'html', 'mentions', 'isFirst'])
        ->and($event->payload['id'])->toBe($comment->id)
        ->and($event->payload['author']['name'])->toBe('Jonas Lund')
        ->and($event->payload['html'])->toContain('The Won column')
        ->and($event->payload['mentions'])->toBe([])
        ->and($event->payload['isFirst'])->toBeTrue();
});

it('marks only the first comment of a thread as first', function () {
    [$thread, , , $jonas] = startedByPriya();

    postComment($thread, $jonas, 'One');
    $firstAt = $thread->refresh()->first_comment_at;
    $this->travel(5)->minutes();
    postComment($thread, $jonas, 'Two');

    expect(commentEvents($thread)->pluck('payload.isFirst')->all())->toBe([true, false])
        ->and($firstAt)->not->toBeNull()
        ->and($thread->refresh()->first_comment_at->equalTo($firstAt))->toBeTrue();
});

it('never starts or queues anything in an idle thread', function () {
    [$thread, , , $jonas] = startedByPriya();
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldNotReceive('turn');
    $fakes['commands']->shouldNotReceive('startRunner');

    postComment($thread, $jonas, 'Idle comment')->assertOk();

    expect(TaskRun::query()->count())->toBe(0)
        ->and(PendingSteeringMessage::query()->count())->toBe(0)
        ->and(ThreadTurnMessage::query()->count())->toBe(0);
});

it('never steers or queues anything while Claude works', function () {
    [$thread, $task, , $jonas] = startedByPriya();
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'setModel', 'setEffort');
    $fakes['commands']->shouldReceive('turn')->once();
    $fakes['commands']->shouldNotReceive('steer');
    app(ThreadTurns::class)->start($task, 'Rename it', User::factory()->create(), null);
    $runs = TaskRun::query()->count();
    $messages = ThreadTurnMessage::query()->count();

    postComment($thread, $jonas, 'Running comment')->assertOk();

    expect(TaskRun::query()->count())->toBe($runs)
        ->and(ThreadTurnMessage::query()->count())->toBe($messages)
        ->and(PendingSteeringMessage::query()->count())->toBe(0);
});

it("does not answer Claude's open question", function () {
    [$thread, , $task, $priya] = threadWithRunningTurn();
    questionLineFor($thread, [widthQuestion()]);
    $jonas = User::factory()->create(['name' => 'Jonas Lund']);

    postComment($thread, $jonas, 'Laptop, I think')->assertOk();

    expect($task->refresh()->status)->toBe(TaskStatus::AwaitingClarification)
        ->and($task->liveClarificationRound()['runner_question_id'])->toBe('rq-1')
        ->and($task->clarificationRounds()[0]['answers'] ?? [])->toBe([]);
});

it('records a second person as a participant before the event and starts shared work', function () {
    Event::fake([ThreadEventBroadcast::class]);
    [$thread, , $priya, $jonas] = startedByPriya();

    postComment($thread, $jonas, 'I am here too');

    $event = commentEvents($thread)->sole();

    expect(app(ThreadParticipants::class)->positionOf($thread, $jonas))->toBe(2)
        ->and($thread->refresh()->shared_work_started_at)->not->toBeNull()
        ->and($event->payload['author']['colour'])->not->toBeNull();
    Event::assertDispatched(ThreadEventBroadcast::class, fn (ThreadEventBroadcast $broadcast): bool => $broadcast->type === 'comment');
    Event::assertDispatchedTimes(ThreadEventBroadcast::class, 2);
    Event::assertDispatched(ThreadEventBroadcast::class, fn (ThreadEventBroadcast $broadcast): bool => $broadcast->type === 'thread' && isset($broadcast->data['showKey']));
});

it('does not start shared work when the starter comments', function () {
    [$thread, , $priya] = startedByPriya();

    postComment($thread, $priya, 'A note to myself')->assertOk();

    $event = commentEvents($thread)->sole();

    expect($thread->refresh()->shared_work_started_at)->toBeNull()
        ->and($event->payload['author']['colour'])->toBeNull();
});

it('stores a repeated send key once', function () {
    [$thread, , , $jonas] = startedByPriya();
    $key = '0b9c3e0e-6d5c-4d7e-9b7a-2f5d1c6a9e11';

    postComment($thread, $jonas, 'Once', $key)->assertOk()->assertExactJson(['status' => 'sent']);
    postComment($thread, $jonas, 'Once', $key)->assertOk()->assertExactJson(['status' => 'sent']);

    expect(ThreadComment::query()->count())->toBe(1)->and(commentEvents($thread))->toHaveCount(1);
});

it('refuses a person who cannot see the thread', function () {
    [$thread, , , $jonas] = startedByPriya();
    $thread->forceFill(['visibility' => ThreadVisibility::Private, 'owner_user_id' => User::factory()->create()->id])->save();

    postComment($thread, $jonas, 'Let me in')->assertNotFound();

    expect(ThreadComment::query()->count())->toBe(0);
});

it('refuses an empty comment', function () {
    [$thread, , , $jonas] = startedByPriya();

    postComment($thread, $jonas, '   ')->assertUnprocessable()->assertJsonValidationErrors('body');

    expect(ThreadComment::query()->count())->toBe(0);
});

it('keeps a comment when its author is deleted and removes it with the thread', function () {
    [$thread, , , $jonas] = startedByPriya();
    postComment($thread, $jonas, 'Remember this');

    $jonas->delete();
    $comment = ThreadComment::query()->sole();

    expect($comment->author_user_id)->toBeNull()->and($comment->author_name)->toBe('Jonas Lund');

    $this->mock(ThreadSandbox::class)->shouldReceive('destroy');
    $thread->forceFill(['sandbox_state' => ThreadSandboxState::None])->save();
    app(ThreadDeleter::class)->delete($thread);

    expect(ThreadComment::query()->count())->toBe(0);
});
