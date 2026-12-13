<?php

use App\Enums\RunnerState;
use App\Enums\TaskStatus;
use App\Enums\ThreadLockHolder;
use App\Enums\TurnState;
use App\Models\Artifact;
use App\Models\ClaudeAccount;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\FakeBrokerStreams;
use App\Services\Threads\ThreadArtifacts;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\Support\SavedPage;

require_once __DIR__ . '/../../Support/LiveQuestionHelpers.php';

/*
 * The thread pages with a question of Claude or Yak open. UPDATE_PAGE_FIXTURES=1 saves them again.
 */
beforeEach(function (): void {
    SavedPage::start();
    app()->singleton(BrokerStreams::class, FakeBrokerStreams::class);
    $this->jane = User::factory()->create(['name' => 'Jane Cooper', 'email' => 'jane@example.com']);
    $account = ClaudeAccount::factory()->create();
    $this->thread = Thread::factory()->create(['public_id' => 'thread01', 'created_by_user_id' => $this->jane->id, 'owner_user_id' => $this->jane->id, 'claude_account_id' => $account->id, 'title' => 'Plan the contacts screens', 'repo' => 'acme/app']);
    $this->actingAs($this->jane);
});

/** A turn that runs now, so that a question of Claude is live. */
function questionTurnOn(Thread $thread, User $person): YakTask
{
    $thread->forceFill(['runner_generation' => 1, 'runner_state' => RunnerState::Busy, 'lock_holder' => ThreadLockHolder::Sandbox, 'lock_turn_id' => 'turn-1'])->save();
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/app', 'status' => TaskStatus::Running, 'started_by_user_id' => $person->id, 'source' => 'manual', 'external_id' => 'manual-1', 'external_url' => null]);
    TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'claude_account_id' => $thread->claude_account_id, 'turn_state' => TurnState::Running, 'driver_user_id' => $person->id, 'started_at' => now(), 'agent_started_at' => null, 'finished_at' => null]);

    return $task;
}

it('saves a thread that waits for the answers to some questions of Yak', function (): void {
    YakTask::factory()->withClarificationQuestions([
        ['id' => 'scope', 'header' => 'Scope', 'question' => 'Which scope?', 'options' => [['label' => 'Small', 'description' => 'Just pay as you go'], ['label' => 'Large', 'description' => 'Everyone']], 'multi_select' => false],
        ['id' => 'data', 'header' => 'Data', 'question' => 'Which data?', 'options' => [['label' => 'Live', 'description' => ''], ['label' => 'Sample', 'description' => '']], 'multi_select' => false],
        ['id' => 'demo', 'header' => 'Demo', 'question' => 'Demo accounts?', 'options' => [['label' => 'Leave out', 'description' => ''], ['label' => 'Include', 'description' => '']], 'multi_select' => false],
    ])->create(['thread_id' => $this->thread->id, 'repo' => 'acme/app', 'started_by_user_id' => $this->jane->id, 'source' => 'manual', 'external_id' => 'manual-1', 'external_url' => null]);

    SavedPage::thread('thread/questions/clarification', $this->thread);
});

it('saves a turn that waits for the answers to two questions of Claude', function (): void {
    questionTurnOn($this->thread, $this->jane);
    questionLineFor($this->thread, [colourQuestion(), widthQuestion()]);

    SavedPage::thread('thread/questions/live', $this->thread);
});

it('saves a live question with a picture and options that show a file', function (): void {
    Storage::fake('artifacts');
    app()->instance(ThreadArtifacts::class, Mockery::spy(ThreadArtifacts::class));
    $task = questionTurnOn($this->thread, $this->jane);
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFBQIAX8jx0gAAAABJRU5ErkJggg==');

    foreach (['flow.png', 'b.html', 'c.png'] as $name) {
        Storage::disk('artifacts')->put("shared/{$name}", str_ends_with($name, '.html') ? '<!doctype html><p>Mockup</p>' : $png);
        Artifact::factory()->shared($name)->create(['yak_task_id' => $task->id]);
    }

    questionLineFor($this->thread, [[
        'question' => "Which flow?\n\n![Flow today](flow.png)",
        'header' => 'Flow',
        'options' => [
            ['label' => 'Alpha', 'description' => 'No picture'],
            ['label' => 'Bravo', 'description' => 'A mockup', 'preview' => '![Bravo mockup](b.html)'],
            ['label' => 'Charlie', 'description' => 'A chart', 'preview' => '![Charlie chart](c.png)'],
        ],
        'multiSelect' => false,
    ]]);

    URL::forceRootUrl('http://yak.test');
    SavedPage::thread('thread/questions/attachments', $this->thread);
});

it('saves a thread where Jane cancelled the questions of Claude', function (): void {
    questionTurnOn($this->thread, $this->jane);
    questionLineFor($this->thread, [colourQuestion(), widthQuestion()]);
    $this->post(route('threads.clarification-answers.store', $this->thread), ['cancel' => true])->assertRedirect();

    SavedPage::thread('thread/questions/cancelled', $this->thread);
});
