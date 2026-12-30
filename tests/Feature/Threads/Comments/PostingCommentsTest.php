<?php

use App\Enums\SteeringMode;
use App\Enums\TaskStatus;
use App\Enums\ThreadSandboxState;
use App\Events\ThreadEventBroadcast;
use App\Http\Resources\ThreadQueuedMessagesData;
use App\Models\PendingSteeringMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadComment;
use App\Models\ThreadEvent;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\ThreadAccess;
use App\Services\Threads\ThreadComments;
use App\Services\Threads\ThreadDeleter;
use App\Services\Threads\ThreadParticipants;
use App\Services\Threads\ThreadSandbox;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Facades\Event;

require_once __DIR__ . '/../../../Support/ThreadTurnsHelpers.php';
require_once __DIR__ . '/../../../Support/LiveQuestionHelpers.php';

it('stores each comment with its event, marks the first one and counts a second person as shared work', function (): void {
    $thread = Thread::factory()->create();
    [$priya, $jonas] = [User::factory()->create(['name' => 'Priya Nair']), User::factory()->create(['name' => 'Jonas Lund'])];
    app(ThreadParticipants::class)->record($thread, $priya);

    app(ThreadComments::class)->add($thread, $priya, 'A note to myself');

    expect($thread->refresh()->shared_work_started_at)->toBeNull();
    $firstAt = $thread->first_comment_at;
    expect($firstAt)->not->toBeNull();

    $this->travel(5)->minutes();
    Event::fake([ThreadEventBroadcast::class]);
    $this->actingAs($jonas)->postJson(route('threads.comments.store', $thread), ['body' => 'The Won column is the one to rename'])
        ->assertOk()->assertExactJson(['status' => 'sent']);

    $comment = ThreadComment::query()->latest('id')->first();
    [$first, $second] = ThreadEvent::query()->where('type', 'comment')->orderBy('sequence')->get()->all();

    expect([$comment->author_user_id, $comment->author_name, $comment->body, $comment->event_sequence])
        ->toBe([$jonas->id, 'Jonas Lund', 'The Won column is the one to rename', $second->sequence])
        ->and(array_keys($second->payload))->toBe(['id', 'author', 'html', 'mentions', 'isFirst'])
        ->and($second->payload['id'])->toBe($comment->id)
        ->and($second->payload['author']['name'])->toBe('Jonas Lund')
        ->and($second->payload['html'])->toContain('The Won column')
        ->and($second->payload['mentions'])->toBe([])
        ->and([$first->payload['isFirst'], $second->payload['isFirst']])->toBe([true, false])
        ->and($first->payload['author']['colour'])->toBeNull()
        ->and($second->payload['author']['colour'])->not->toBeNull()
        ->and($thread->refresh()->first_comment_at->equalTo($firstAt))->toBeTrue()
        ->and($thread->shared_work_started_at)->not->toBeNull()
        ->and(app(ThreadParticipants::class)->positionOf($thread, $jonas))->toBe(2);
    Event::assertDispatchedTimes(ThreadEventBroadcast::class, 2);
    Event::assertDispatched(ThreadEventBroadcast::class, fn (ThreadEventBroadcast $broadcast): bool => $broadcast->type === 'comment');
    Event::assertDispatched(ThreadEventBroadcast::class, fn (ThreadEventBroadcast $broadcast): bool => $broadcast->type === 'thread' && isset($broadcast->data['showKey']));
});

it('never starts, steers or queues a turn, whether Claude is idle or working', function (): void {
    [$thread, $task] = threadWithTask();
    $jonas = User::factory()->create();
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'setModel', 'setEffort');
    $fakes['commands']->shouldReceive('turn')->once();
    $fakes['commands']->shouldNotReceive('steer');
    $counts = fn (): array => [TaskRun::query()->count(), ThreadTurnMessage::query()->count(), PendingSteeringMessage::query()->count()];

    app(ThreadComments::class)->add($thread, $jonas, 'Idle comment');

    expect($counts())->toBe([0, 0, 0]);

    app(ThreadTurns::class)->start($task, 'Rename it', $jonas, null);
    $running = $counts();
    app(ThreadComments::class)->add($thread, $jonas, 'Running comment');

    expect($counts())->toBe($running);
});

it("does not answer Claude's open question", function (): void {
    [$thread, , $task] = threadWithRunningTurn();
    questionLineFor($thread, [widthQuestion()]);

    app(ThreadComments::class)->add($thread, User::factory()->create(), 'Laptop, I think');

    expect($task->refresh()->status)->toBe(TaskStatus::AwaitingClarification)
        ->and($task->liveClarificationRound()['runner_question_id'])->toBe('rq-1')
        ->and($task->clarificationRounds()[0]['answers'] ?? [])->toBe([]);
});

it('refuses a comment from a person who may not send it, and input that is not a comment', function (): void {
    $thread = Thread::factory()->create();
    $hidden = Thread::factory()->private()->create();
    $jonas = User::factory()->create();
    $post = fn (Thread $to, array $input) => $this->postJson(route('threads.comments.store', $to), $input);

    $post($thread, ['body' => 'Signed out'])->assertUnauthorized();

    $this->actingAs($jonas);
    $post($hidden, ['body' => 'Let me in'])->assertNotFound();
    $post($thread, ['body' => '   '])->assertUnprocessable()->assertJsonValidationErrors('body');
    $post($thread, ['body' => str_repeat('a', 20001)])->assertUnprocessable()->assertJsonValidationErrors('body');
    $post($thread, ['body' => 'Hi', 'send_key' => 'not-a-uuid'])->assertUnprocessable()->assertJsonValidationErrors('send_key');
    expect(ThreadComment::query()->count())->toBe(0);

    $post($thread, ['body' => str_repeat('a', 20000)])->assertOk();

    $this->partialMock(ThreadAccess::class, fn ($mock) => $mock->shouldReceive('canDrive')->andReturnFalse());
    $post($thread, ['body' => 'Only looking'])->assertForbidden();

    expect(ThreadComment::query()->count())->toBe(1);
});

it('keeps a comment when its author is deleted and removes it with the thread', function (): void {
    $jonas = User::factory()->create(['name' => 'Jonas Lund']);
    $thread = Thread::factory()->create(['sandbox_state' => ThreadSandboxState::None]);
    ThreadComment::factory()->create(['thread_id' => $thread->id, 'author_user_id' => $jonas->id, 'author_name' => 'Jonas Lund']);

    $jonas->delete();
    $comment = ThreadComment::query()->sole();

    expect($comment->author_user_id)->toBeNull()->and($comment->author_name)->toBe('Jonas Lund');

    $this->mock(ThreadSandbox::class)->shouldReceive('destroy');
    app(ThreadDeleter::class)->delete($thread);

    expect(ThreadComment::query()->count())->toBe(0);
});

it('lets a person change their waiting message only while they may drive the thread', function (): void {
    $author = User::factory()->create();
    $thread = Thread::factory()->create();
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    PendingSteeringMessage::query()->create(['root_task_id' => $task->id, 'text' => 'Then update the docs', 'author_user_id' => $author->id, 'source' => 'thread', 'mode' => SteeringMode::Queue]);
    $canEdit = fn (): bool => ThreadQueuedMessagesData::for($thread->fresh(), $author)[0]['canEditText'];

    expect($canEdit())->toBeTrue();

    $this->partialMock(ThreadAccess::class, fn ($mock) => $mock->shouldReceive('canDrive')->andReturnFalse());

    expect($canEdit())->toBeFalse();
});
