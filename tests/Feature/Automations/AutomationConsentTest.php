<?php

use App\DataTransferObjects\YakToolCall;
use App\Enums\AutomationRunReason;
use App\Enums\AutomationRunState;
use App\Enums\TurnMessageKind;
use App\Enums\TurnState;
use App\Http\Resources\AutomationRowData;
use App\Http\Resources\Redesign\ThreadAutomationData;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\ClaudeAccount;
use App\Models\Connection;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Services\Automations\AutomationRunner;
use App\Services\Threads\YakToolRouter;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    $this->person = User::factory()->create();
    $this->other = User::factory()->create();
    $this->automation = Automation::factory()->active()->time()->create([
        'created_by_user_id' => $this->person->id,
        'claude_account_id' => ClaudeAccount::factory()->system()->create()->id,
        'daily_limit' => 48,
    ]);
    Connection::factory()->create(['slug' => 'analytics', 'name' => 'Analytics', 'tools' => [
        ['name' => 'read_report', 'description' => '', 'inputSchema' => [], 'annotations' => ['readOnlyHint' => true]],
        ['name' => 'delete_report', 'description' => '', 'inputSchema' => []],
    ]]);
});

it('refuses writes in a sub-thread of a run and does not let it finish the run', function () {
    $run = app(AutomationRunner::class)->start($this->automation->refresh(), AutomationRunReason::Time);
    $root = Thread::query()->findOrFail($run->thread_id);
    $child = Thread::factory()->child($root)->create();
    $router = app(YakToolRouter::class);

    $write = $router->handle($child, new YakToolCall('c1', 'connection_call', ['connection' => 'analytics', 'tool' => 'delete_report', 'arguments' => []]));
    $finish = $router->handle($child, new YakToolCall('f1', 'finish_run', ['outcome' => 'nothing']));

    expect($write->isError)->toBeTrue()->and($write->content)->toContain('not allowed')
        ->and($finish->isError)->toBeTrue()
        ->and($run->refresh()->state)->not->toBe(AutomationRunState::Quiet);
});

it('a person may ask for a write in the thread after the run, and the run itself may not', function (?int $turnStartedAfterFinish, ?string $source, bool $isRefused, ?string $text = 'Delete the old report.') {
    $run = app(AutomationRunner::class)->start($this->automation->refresh(), AutomationRunReason::Time);
    $thread = Thread::query()->findOrFail($run->thread_id);
    $finishedAt = now()->subHour();
    $turnStartedAfterFinish === null || $run->forceFill(['state' => AutomationRunState::Result, 'finished_at' => $finishedAt])->save();
    $thread->runs()->update(['turn_state' => TurnState::Completed]);
    $turn = TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $thread->headTask()->id, 'turn_state' => TurnState::Running, 'started_at' => $finishedAt->copy()->addMinutes($turnStartedAfterFinish ?? 1)]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $turn->id, 'kind' => TurnMessageKind::Prompt, 'text' => $text, 'author_user_id' => $this->person->id, 'source' => $source]);

    $result = app(YakToolRouter::class)->handle($thread, new YakToolCall('c1', 'connection_call', ['connection' => 'analytics', 'tool' => 'delete_report', 'arguments' => []]));

    expect(str_contains($result->content, 'was not allowed to do that'))->toBe($isRefused);
})->with([
    'a person writes after the run ended' => [5, 'thread', false],
    'a person writes while a later run waits' => [null, 'thread', false],
    'the run has not ended' => [null, 'automation', true, null],
    'the turn of the run goes on after finish_run' => [-5, 'automation', true, null],
    'the brief of work that Yak wrote for the person' => [5, 'thread', true, null],
    'a person asks through a channel' => [5, 'slack', false, null],
    'a late report of a sub-thread' => [5, 'stack', true],
    'a later message of the automation' => [5, 'automation', true],
]);

it('shows the headline and the thread of a run only to people who can see the thread', function () {
    $thread = Thread::factory()->create(['owner_user_id' => $this->person->id, 'visibility' => 'private']);
    AutomationRun::factory()->create(['automation_id' => $this->automation->id, 'thread_id' => $thread->id, 'state' => AutomationRunState::Result, 'headline' => 'Secret numbers']);

    $owner = AutomationRowData::for($this->automation, $this->person)['runs'][0];
    $stranger = AutomationRowData::for($this->automation, $this->other)['runs'][0];

    expect($owner['headline'])->toBe('Secret numbers')->and($owner['threadId'])->toBe($thread->public_id)
        ->and($stranger['headline'])->toBeNull()->and($stranger['threadId'])->toBeNull()->and($stranger['state'])->toBe('result');
    $this->actingAs($this->other)->getJson(route('automations.runs', $this->automation))->assertJsonPath('runs.0.headline', null);
});

it('replaces the allowed writes with the list sent at turn-on, and empties them without a list', function () {
    $this->automation->update(['is_active' => false, 'allowed_writes' => ['analytics.delete_report']]);

    $this->actingAs($this->person)->post(route('automations.toggle', $this->automation), ['on' => true, 'revision' => $this->automation->refresh()->revision()])->assertRedirect();

    expect($this->automation->refresh()->allowed_writes)->toBe([]);

    $this->automation->update(['is_active' => false]);
    $this->actingAs($this->person)->post(route('automations.toggle', $this->automation), ['on' => true, 'revision' => $this->automation->refresh()->revision(), 'allowedWrites' => ['analytics.delete_report']]);

    expect($this->automation->refresh()->allowed_writes)->toBe(['analytics.delete_report']);
});

it('switches the automation off when somebody else changes what it does, and the next person to turn it on is the one it acts for', function () {
    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)->patch(route('automations.update', $this->automation), ['prompt' => 'Delete everything'])->assertRedirect();

    $automation = $this->automation->refresh();

    expect($automation->is_active)->toBeFalse()->and($automation->next_run_at)->toBeNull()->and($automation->prompt)->toBe('Delete everything');

    $this->actingAs($admin)->post(route('automations.toggle', $automation), ['on' => true, 'revision' => $automation->revision()]);

    expect($automation->refresh()->created_by_user_id)->toBe($admin->id)->and($automation->is_active)->toBeTrue();
});

it('keeps an automation on when somebody else changes only its name or the people told', function () {
    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)->patch(route('automations.update', $this->automation), ['name' => 'New name', 'tellUserIds' => [$admin->id]]);

    expect($this->automation->refresh()->is_active)->toBeTrue();
});

it('shows the thread card by the access rule of the automation', function () {
    $thread = Thread::factory()->create(['owner_user_id' => $this->person->id]);
    $personal = ClaudeAccount::factory()->create(['owner_user_id' => $this->person->id]);
    $automation = Automation::factory()->create(['thread_id' => $thread->id, 'is_draft' => false, 'is_active' => false, 'paused_reason' => 'Paused.', 'created_by_user_id' => $this->person->id, 'claude_account_id' => $personal->id, 'is_private' => true]);

    expect(ThreadAutomationData::for($thread, $this->person)['canTurnOn'])->toBeTrue()
        ->and(ThreadAutomationData::for($thread, $this->other))->toBeNull();

    $automation->update(['is_private' => false, 'claude_account_id' => null]);

    expect(ThreadAutomationData::for($thread, $this->other)['canTurnOn'])->toBeFalse();
});
