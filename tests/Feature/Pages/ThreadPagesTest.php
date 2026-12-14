<?php

use App\Enums\TurnMessageState;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\ThreadEventPublisher;
use Tests\Support\SavedPage;

/*
 * The thread pages that the page tests (tests/Pages) open. UPDATE_PAGE_FIXTURES=1 saves them again.
 */
beforeEach(function (): void {
    SavedPage::start();
    $this->jane = User::factory()->create(['name' => 'Jane Cooper', 'email' => 'jane@example.com']);
    $this->thread = Thread::factory()->create(['public_id' => 'thread01', 'created_by_user_id' => $this->jane->id, 'title' => 'Fix the login redirect', 'repo' => 'acme/app']);
    $this->task = YakTask::factory()->create(['thread_id' => $this->thread->id, 'description' => 'Fix the login redirect', 'repo' => 'acme/app']);
    $this->actingAs($this->jane);
});

it('saves a thread that works', function (): void {
    $run = TaskRun::factory()->create(['yak_task_id' => $this->task->id, 'thread_id' => $this->thread->id]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'state' => TurnMessageState::Started, 'text' => 'Fix the login redirect', 'author_user_id' => $this->jane->id]);
    $publisher = app(ThreadEventPublisher::class);
    $publisher->append($this->thread->id, 'entry', ['role' => 'system', 'subtype' => 'init', 'model' => 'claude-sonnet-5-5']);
    $publisher->append($this->thread->id, 'entry', ['role' => 'assistant', 'messageId' => 'm1', 'blocks' => [['type' => 'tool_use', 'id' => 't1', 'name' => 'Read', 'input' => ['file_path' => 'app/Login.php']], ['type' => 'text', 'text' => 'The redirect is fixed.']]]);
    $publisher->append($this->thread->id, 'entry', ['role' => 'tool_result', 'toolUseId' => 't1', 'isError' => false, 'text' => 'file']);

    SavedPage::thread('thread/working', $this->thread);
});
