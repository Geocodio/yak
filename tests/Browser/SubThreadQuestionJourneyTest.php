<?php

use App\DataTransferObjects\ThreadMessageResult;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\ThreadEventPublisher;
use App\Services\Threads\ThreadMessageSender;
use Illuminate\Support\Str;

/**
 * @param  list<array{text: string, options: list<string>}>  $questions
 */
function openQuestionOf(Thread $thread, User $user, array $questions): void
{
    $thread->forceFill(['open_questions' => [['id' => (string) Str::ulid(), 'userId' => $user->id, 'runId' => null, 'questions' => $questions]]])->save();
}

it('answers the question of a sub-thread on the main thread', function () {
    $user = User::factory()->create(['name' => 'Jane Cooper']);
    $this->actingAs($user);
    $thread = Thread::factory()->create(['created_by_user_id' => $user->id, 'owner_user_id' => $user->id, 'shared_work_started_at' => now()]);
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'description' => 'Fix the importer', 'started_by_user_id' => $user->id]);
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => 'completed']);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'state' => 'completed', 'text' => 'Fix the importer', 'author_user_id' => $user->id]);
    app(ThreadEventPublisher::class)->append($thread->id, 'entry', ['role' => 'assistant', 'messageId' => 'm1', 'blocks' => [['type' => 'text', 'text' => 'Read the file in chunks.']]]);
    $child = Thread::factory()->child($thread)->create(['title' => 'Replace the invite links', 'name' => 'website', 'created_by_user_id' => $user->id]);
    openQuestionOf($thread, $user, [['text' => 'Should I also change the export?', 'options' => ['Yes', 'No']]]);
    openQuestionOf($child, $user, [['text' => 'Which page replaces it?', 'options' => ['The pricing page', 'The start page']]]);
    $this->mock(ThreadMessageSender::class)->shouldReceive('send')->once()->withArgs(fn (Thread $sent): bool => $sent->is($child))->andReturn(new ThreadMessageResult('sent', null, null));

    $page = visit("/threads/{$thread->public_id}");
    waitUntilPresent($page, '[data-testid="open-question"]');

    $page->assertSeeIn('[data-testid="open-question-position"]', '1 of 2')
        ->click('[data-testid="open-question-next"]')
        ->assertSeeIn('[data-testid="open-question-from"]', 'Website asks. Anyone here can answer.')
        ->assertSeeIn('[data-testid="open-question"]', 'Which page replaces it?')
        ->click('[data-testid="open-question-option"] >> nth=1');
    waitUntilPresent($page, '[data-testid="open-question-position"]', false);

    $page->assertSeeIn('[data-testid="open-question"]', 'Should I also change the export?')->assertNoJavaScriptErrors();
    expect($child->fresh()->open_questions)->toBeNull()
        ->and($thread->fresh()->open_questions)->not->toBeNull();
});
