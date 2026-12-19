<?php

use App\DataTransferObjects\YakToolCall;
use App\Enums\AutomationDraftState;
use App\Enums\AutomationRunReason;
use App\Enums\TurnState;
use App\Events\TurnCompleted;
use App\Models\Automation;
use App\Models\AutomationDraft;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Services\Automations\AutomationOutcomes;
use App\Services\Automations\AutomationRunner;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\YakToolRouter;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FilesystemSandboxManager;

require_once __DIR__ . '/../Helpers/BrowserHelpers.php';

test('a person describes a problem, turns the proposal on, and starts the thread a run drafted', function () {
    Queue::fake();
    $sandbox = new FilesystemSandboxManager;
    $this->app->instance(SandboxManager::class, $sandbox);
    $person = User::factory()->create(['name' => 'Jane Cooper']);
    ClaudeAccount::factory()->system()->create();
    Repository::factory()->create(['slug' => 'acme/app', 'is_active' => true]);
    $this->actingAs($person);

    // The person describes the problem and presses Draw it: a setup thread opens.
    $page = visit(route('automations.index'));
    waitUntilPresent($page, '[data-testid=automation-text]');
    $page->fill('[data-testid=automation-text]', 'CI takes too long and nobody knows why')
        ->click('[data-testid=automation-set-up]');

    $page->script("(async () => { for (let attempt = 0; attempt < 200 && !location.pathname.startsWith('/threads/'); attempt++) { await new Promise((resolve) => setTimeout(resolve, 50)); } })()");
    $setup = Thread::query()->withoutGlobalScopes()->where('is_automation_setup', true)->sole();
    expect($setup->owner_user_id)->toBe($person->id);

    // The setup run's answer: the real tool handler records the proposal, no Claude call.
    $result = app(YakToolRouter::class)->handle($setup, new YakToolCall('c1', 'propose_automation', [
        'name' => 'Slow CI', 'what' => 'Find the slowest CI job and say what to change.', 'trigger' => 'time', 'timezone' => 'UTC',
        'schedule' => ['every' => 'week', 'at' => '07:00', 'days_of_week' => [1]],
        'repos' => ['mode' => 'one', 'slugs' => ['acme/app'], 'reason' => 'It has the CI.'],
        'outcomes' => [['level' => 'inside_yak', 'kind' => 'threads', 'mode' => 'draft', 'reason' => 'A person reads it first.']],
        'memory' => ['text' => 'Baseline: CI takes 14 minutes.', 'reason' => 'So the next run can compare.'],
    ]));
    expect($result->isError)->toBeFalse($result->content ?? '');
    $automation = Automation::query()->where('thread_id', $setup->id)->sole();
    expect($automation->is_active)->toBeFalse();

    $page = visit(route('threads.show', $setup));
    waitUntilPresent($page, '[data-testid=thread-automation-turn-on]');
    $page->click('[data-testid=thread-automation-turn-on]');
    waitUntilPresent($page, '[data-testid=thread-automation-on]');
    $page->assertSeeIn('[data-testid=thread-automation-on]', 'Slow CI');
    expect($automation->fresh()->is_active)->toBeTrue();

    // A run: it writes memory and records a draft thread through the real tools.
    $run = app(AutomationRunner::class)->start($automation->fresh(), AutomationRunReason::Time);
    $thread = Thread::query()->findOrFail($run->thread_id);
    $turn = TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $thread->tasks()->first()->id, 'source' => 'automation']);
    app(AutomationOutcomes::class)->turnStarting($thread, $turn);
    $sandbox->disks[$thread->id]['/home/yak/automation-memory/acme__app.md'] = "Baseline: CI takes 14 minutes.\nThe lint job runs alone for 6 minutes.\n";
    $started = app(YakToolRouter::class)->handle($thread, new YakToolCall('c2', 'start_thread', ['title' => 'Split the lint job', 'what' => 'Run lint beside the tests.', 'kind' => 'fix', 'key' => 'split-lint']));
    expect($started->isError)->toBeFalse($started->content ?? '');
    app(YakToolRouter::class)->handle($thread, new YakToolCall('c3', 'finish_run', ['outcome' => 'result', 'headline' => 'Lint runs alone']));
    $turn->update(['turn_state' => TurnState::Completed, 'finished_at' => now()]);
    event(new TurnCompleted($turn));

    $draft = AutomationDraft::query()->sole();
    expect($draft->state)->toBe(AutomationDraftState::Waiting);

    // The board shows the memory and the draft in Needs you; Start starts the thread.
    $page = visit(route('automations.show', $automation));
    waitUntilPresent($page, '[data-testid=need-draft]');
    $page->assertSeeIn('[data-testid=need-draft]', 'Split the lint job');
    waitUntilSeen($page, 'The lint job runs alone for 6 minutes.');
    $page->assertSeeIn('[data-testid=memory-section]', 'The lint job runs alone for 6 minutes.');
    $page->click('[data-testid=draft-start]');
    waitUntilPresent($page, '[data-testid=need-draft]', false);
    $page->assertNoJavaScriptErrors();

    $started = Thread::query()->where('automation_key', 'split-lint')->sole();
    expect($draft->fresh()->state)->toBe(AutomationDraftState::Started)->and($draft->fresh()->thread_id)->toBe($started->id);
});
