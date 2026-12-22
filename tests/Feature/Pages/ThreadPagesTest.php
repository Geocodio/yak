<?php

use App\Enums\ThreadBlockReason;
use App\Enums\ThreadSource;
use App\Enums\TurnMessageState;
use App\Enums\TurnState;
use App\Models\Connection;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadDiff;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\PublicRepos\LimitCardPublisher;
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

it('saves a thread in a public repo with a limit card, ready for its pull request', function (): void {
    Repository::factory()->public()->create(['slug' => 'acme/cli']);
    Connection::factory()->create(['name' => 'Acme Tracker', 'is_active' => true]);
    Connection::factory()->create(['name' => 'Acme Errors', 'is_active' => true]);
    $this->thread->update(['repo' => 'acme/cli', 'title' => 'Add a --timeout flag']);
    $this->task->update(['repo' => 'acme/cli', 'description' => 'Add a --timeout flag', 'branch_name' => 'yak/timeout-flag']);
    ThreadDiff::factory()->for($this->thread)->withFiles(1)->create();
    $run = TaskRun::factory()->create(['yak_task_id' => $this->task->id, 'thread_id' => $this->thread->id, 'turn_state' => TurnState::Completed]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'state' => TurnMessageState::Started, 'text' => 'Add a --timeout flag. The details are in ENG-123.', 'author_user_id' => $this->jane->id]);
    $publisher = app(ThreadEventPublisher::class);
    $publisher->append($this->thread->id, 'entry', ['role' => 'system', 'subtype' => 'init', 'model' => 'claude-sonnet-5-5']);
    $publisher->append($this->thread->id, 'entry', ['role' => 'assistant', 'messageId' => 'm1', 'blocks' => [['type' => 'text', 'text' => 'I found the command. I need the details from the ticket first.']]]);
    app(LimitCardPublisher::class)->publish($this->thread, 'Tracker', 'ENG-123');

    $this->get(route('threads.show', $this->thread))->assertInertia(fn ($page) => $page->where('publicRepoLimits', ['repo' => 'acme/cli', 'activeConnections' => ['Acme Errors', 'Acme Tracker'], 'hasHiddenConnections' => false, 'connectionsOff' => ['text' => 'Turn started by Yak', 'isSentryOn' => false], 'connectionsSwitch' => null]));
    SavedPage::thread('thread/public/limited', $this->thread);
});

it('saves a thread that Yak stopped because its repo became public', function (): void {
    $this->thread->update(['blocked_reason' => ThreadBlockReason::RepositoryBecamePublic, 'blocked_at' => now(), 'repo' => 'acme/app']);

    $this->get(route('threads.show', $this->thread))->assertInertia(fn ($page) => $page->missing('publicRepoLimits')->where('notice.kind', 'repository_became_public')->where('notice.body', 'acme/app is public on GitHub now. This thread had private access, so Yak stopped it. Start a new thread to go on.'));
    SavedPage::thread('thread/public/stopped', $this->thread);
});

it('saves a public repo thread that a Sentry alert started, whose connections other than Sentry are off', function (): void {
    Repository::factory()->public()->create(['slug' => 'acme/storefront']);
    Connection::factory()->create(['name' => 'Sentry', 'is_active' => true, 'tools' => [['name' => 'get_issue', 'description' => 'Reads an issue.', 'inputSchema' => [], 'isReadOnly' => true]]]);
    $this->thread->update(['repo' => 'acme/storefront', 'title' => 'TypeError in cart total', 'source' => ThreadSource::Sentry]);
    $this->task->update(['repo' => 'acme/storefront', 'description' => 'TypeError in cart total']);
    $run = TaskRun::factory()->create(['yak_task_id' => $this->task->id, 'thread_id' => $this->thread->id, 'turn_state' => TurnState::Running]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'state' => TurnMessageState::Started, 'text' => "TypeError: Cannot read properties of undefined (reading 'amount') in cartTotal", 'source' => 'sentry']);
    $publisher = app(ThreadEventPublisher::class);
    $publisher->append($this->thread->id, 'entry', ['role' => 'system', 'subtype' => 'init', 'model' => 'claude-sonnet-5-5']);
    $publisher->append($this->thread->id, 'entry', ['role' => 'assistant', 'messageId' => 'm1', 'blocks' => [['type' => 'text', 'text' => 'Reading the alert and the failing test.']]]);

    $this->get(route('threads.show', $this->thread))->assertInertia(fn ($page) => $page
        ->where('publicRepoLimits.connectionsOff', ['text' => 'Started by a Sentry alert', 'isSentryOn' => true])
        ->where('publicRepoLimits.connectionsSwitch', ['turnedOnBy' => null, 'isFromNextTurn' => false, 'canPress' => false]));
    SavedPage::thread('thread/public/connections-off', $this->thread);
});
