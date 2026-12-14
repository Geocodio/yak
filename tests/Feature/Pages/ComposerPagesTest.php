<?php

use App\Enums\RunnerState;
use App\Enums\SteeringMode;
use App\Enums\TaskStatus;
use App\Enums\TurnMessageState;
use App\Enums\TurnState;
use App\Models\ClaudeAccount;
use App\Models\PendingSteeringMessage;
use App\Models\TaskAttachment;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\ClaudeAccounts\ClaudeModelCatalog;
use App\Services\Threads\SlashCommands;
use App\Services\Threads\ThreadParticipants;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Tests\Support\SavedPage;

require_once __DIR__ . '/../../Support/ThreadTurnHelpers.php';

/*
 * The thread pages of the composer, the queue above it, and the questions and decisions that sit beside it.
 * UPDATE_PAGE_FIXTURES=1 saves them again.
 */
beforeEach(function (): void {
    SavedPage::start();
    $this->jane = User::factory()->create(['name' => 'Jane Cooper', 'email' => 'jane@example.com']);
    $this->thread = Thread::factory()->create(['public_id' => 'thread01', 'created_by_user_id' => $this->jane->id, 'owner_user_id' => $this->jane->id, 'title' => 'Fix the login redirect', 'repo' => 'acme/app']);
    $this->task = YakTask::factory()->create(['thread_id' => $this->thread->id, 'description' => 'Fix the login redirect', 'repo' => 'acme/app', 'status' => TaskStatus::Success, 'pr_url' => null, 'source' => 'manual', 'external_id' => 'manual-1', 'external_url' => null]);
    $this->actingAs($this->jane);
});

it('saves an idle thread with its composer', function (): void {
    Cache::forever(ClaudeModelCatalog::CACHE_KEY, [
        ['id' => 'claude-opus-5-5', 'family' => 'opus', 'label' => 'Opus 5.5', 'createdAt' => '2026-05-01T00:00:00Z'],
        ['id' => 'claude-opus-5', 'family' => 'opus', 'label' => 'Opus 5', 'createdAt' => '2026-02-01T00:00:00Z'],
        ['id' => 'claude-sonnet-5-5', 'family' => 'sonnet', 'label' => 'Sonnet 5.5', 'createdAt' => '2026-05-01T00:00:00Z'],
        ['id' => 'claude-sonnet-5', 'family' => 'sonnet', 'label' => 'Sonnet 5', 'createdAt' => '2026-02-01T00:00:00Z'],
    ]);
    app(SlashCommands::class)->capture($this->thread, [
        'commands' => [
            ['name' => 'grilling', 'description' => 'Grill you about a plan', 'argumentHint' => '<topic>', 'builtin' => false],
            ['name' => 'regrill', 'description' => 'Grill again', 'argumentHint' => null, 'builtin' => false],
            ['name' => 'green-ci', 'description' => 'Fix CI until it passes', 'argumentHint' => null, 'builtin' => false],
        ],
        'skills' => ['grilling', 'regrill'],
        'terminal' => [],
    ]);

    SavedPage::thread('thread/composer/idle', $this->thread);
});

it('saves a closed thread', function (): void {
    $this->thread->update(['status' => 'closed']);

    SavedPage::thread('thread/composer/closed', $this->thread);
});

it('saves a thread that waits for an account', function (): void {
    $this->thread->update(['blocked_reason' => 'waiting_for_account']);
    TaskRun::factory()->create(['yak_task_id' => $this->task->id, 'thread_id' => $this->thread->id, 'turn_state' => TurnState::WaitingForAccount]);

    SavedPage::thread('thread/composer/waiting', $this->thread);
});

it('saves a running turn that two people work on', function (): void {
    $sam = User::factory()->create(['name' => 'Sam Lee']);
    app(ThreadParticipants::class)->record($this->thread, $this->jane);
    app(ThreadParticipants::class)->record($this->thread, $sam);
    YakTask::query()->whereKey($this->task->id)->update(['status' => TaskStatus::Running->value, 'started_by_user_id' => $this->jane->id]);
    $run = TaskRun::factory()->create(['yak_task_id' => $this->task->id, 'thread_id' => $this->thread->id, 'turn_state' => TurnState::Running]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'author_user_id' => $sam->id, 'author_name' => 'Sam Lee']);
    ThreadEvent::factory()->create(['thread_id' => $this->thread->id, 'sequence' => 1, 'type' => 'turn', 'payload' => ['turnId' => $run->id, 'state' => 'running']]);

    SavedPage::thread('thread/composer/running', $this->thread);
});

/**
 * A running turn and the messages that wait for the next one, written by the signed-in person.
 */
function queueThread(Thread $thread, User $author, SteeringMode $mode = SteeringMode::Queue): PendingSteeringMessage
{
    $account = ClaudeAccount::factory()->create();
    $thread->forceFill(['claude_account_id' => $account->id, 'model' => 'sonnet', 'runner_state' => RunnerState::Starting, 'runner_generation' => 1])->save();
    TaskRun::factory()->create(['yak_task_id' => $thread->headTask()->id, 'thread_id' => $thread->id, 'claude_account_id' => $account->id, 'turn_state' => TurnState::Running, 'started_at' => now()]);
    $message = app(ThreadTurns::class)->steer($thread, 'add docs afterwards', $author, null, source: 'thread', isQueueOnly: true);
    $message->update(['mode' => $mode]);

    return $message;
}

it('saves a thread with a message waiting for the next turn', function (): void {
    queueThread($this->thread, $this->jane);

    SavedPage::thread('thread/queue/waiting', $this->thread);
});

it('saves a thread with the files of a sent message', function (): void {
    $run = TaskRun::factory()->create(['yak_task_id' => $this->task->id, 'thread_id' => $this->thread->id, 'turn_state' => TurnState::Completed]);
    $message = ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'state' => TurnMessageState::Completed, 'text' => 'It breaks like [Image #1], see [File #2] and [File #3]', 'author_user_id' => $this->jane->id, 'author_name' => 'Jane Cooper']);
    TaskAttachment::factory()->create(['yak_task_id' => $this->task->id, 'thread_turn_message_id' => $message->id, 'original_name' => 'bug.png', 'reference' => 'Image #1']);
    TaskAttachment::factory()->file('worker.log')->create(['yak_task_id' => $this->task->id, 'thread_turn_message_id' => $message->id, 'reference' => 'File #2']);
    TaskAttachment::factory()->file('Invoice.php', 'text/x-php')->create(['yak_task_id' => $this->task->id, 'thread_turn_message_id' => $message->id, 'reference' => 'File #3']);

    URL::forceRootUrl('http://yak.test');
    SavedPage::thread('thread/composer/files', $this->thread);
});

it('saves a shared thread with two comments of a teammate', function (): void {
    $priya = User::factory()->create(['name' => 'Priya Shah', 'email' => 'priya@example.com']);
    app(ThreadParticipants::class)->record($this->thread, $this->jane);

    foreach (['I will look at the vendor side.', 'Second, also for the team.'] as $body) {
        $this->actingAs($priya)->postJson(route('threads.comments.store', $this->thread), ['body' => $body, 'send_key' => (string) Str::uuid()])->assertSuccessful();
    }

    $this->actingAs($this->jane);
    SavedPage::thread('thread/comments/shared', $this->thread);
});
