<?php

use App\Enums\AutomationRunReason;
use App\Enums\AutomationRunState;
use App\Enums\ToolSource;
use App\Mcp\ToolCaller;
use App\Mcp\Tools\AutomationRuns;
use App\Mcp\Tools\ListAutomations;
use App\Mcp\Tools\RunAutomation;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\User;
use App\Services\Automations\AutomationRunner;
use App\Services\Threads\ThreadParticipants;
use Laravel\Mcp\Request;

function automationTool(string $tool, array $arguments, ?User $person, ?Thread $from = null): array
{
    $response = app($tool)->handle(new Request($arguments), new ToolCaller($person, $from, $from === null ? ToolSource::Device : ToolSource::Thread));

    return [$response->isError(), (string) $response->content()];
}

it('keeps a private automation of someone else hidden, and runs nothing the person may not run', function () {
    [$ana, $ben] = User::factory()->count(2)->create();
    $admin = User::factory()->admin()->create();
    $team = Automation::factory()->active()->create(['name' => 'weekly-report', 'created_by_user_id' => $ben->id]);
    $own = Automation::factory()->active()->create(['name' => 'my-private', 'is_private' => true, 'created_by_user_id' => $ana->id]);
    $other = Automation::factory()->active()->create(['name' => 'ben-private', 'is_private' => true, 'created_by_user_id' => $ben->id, 'prompt' => 'secret prompt']);
    $off = Automation::factory()->create(['created_by_user_id' => $ben->id, 'is_draft' => false, 'is_active' => false]);
    $this->mock(AutomationRunner::class)->shouldNotReceive('start');
    $run = fn (Automation $automation, User $person, ?string $revision = null): array => automationTool(RunAutomation::class, ['automation' => $automation->public_id, 'revision' => $revision ?? $automation->fresh()->revision()], $person);

    [$isError, $text] = automationTool(ListAutomations::class, [], $ana);

    expect($isError)->toBeFalse()
        ->and($text)->toContain($team->public_id, $own->public_id, $team->fresh()->revision())
        ->and($text)->not->toContain($other->public_id)->not->toContain('ben-private')->not->toContain('secret prompt');

    [$isError, $text] = automationTool(AutomationRuns::class, ['automation' => $other->public_id], $ana);

    expect($isError)->toBeTrue()->and($text)->toContain('list_automations');

    [, $text] = automationTool(ListAutomations::class, [], $admin);

    expect($text)->toContain('ben-private', 'details are hidden')->not->toContain($other->fresh()->revision())->not->toContain('secret prompt');

    [$isError, $text] = automationTool(AutomationRuns::class, ['automation' => $other->public_id], $admin);

    expect($isError)->toBeTrue()->and($text)->toContain('private');

    [$isError, $text] = $run($other, $admin);

    expect($isError)->toBeTrue()->and($text)->toContain('may not run');

    [$isError, $text] = $run($off, $ana);

    expect($isError)->toBeTrue()->and($text)->toContain('may not run');

    [$isError, $text] = $run($own, $ana, 'old');

    expect($isError)->toBeTrue()->and($text)->toBe('The automation changed. Call list_automations for the current revision.');
});

it('gives the headline and thread of a run only to a caller that may read that thread', function () {
    [$ana, $ben] = User::factory()->count(2)->create();
    $automation = Automation::factory()->active()->create(['created_by_user_id' => $ben->id]);
    $open = Thread::factory()->create();
    $closed = Thread::factory()->private($ben)->create();
    $mine = Thread::factory()->private($ana)->create();

    // The run of the own private thread is the last one, which list_automations shows.
    foreach (['Report is ready' => $open, 'Hidden finding' => $closed, 'Private finding' => $mine] as $headline => $thread) {
        AutomationRun::factory()->create(['automation_id' => $automation->id, 'state' => AutomationRunState::Result, 'headline' => $headline, 'thread_id' => $thread->id]);
    }

    $caller = Thread::factory()->create();

    [$isError, $fromDevice] = automationTool(AutomationRuns::class, ['automation' => $automation->public_id, 'limit' => 5], $ana);
    [, $fromThread] = automationTool(AutomationRuns::class, ['automation' => $automation->public_id], $ana, $caller);
    [, $listed] = automationTool(ListAutomations::class, [], $ana, $caller);

    expect($isError)->toBeFalse()
        ->and($fromDevice)->toContain('Report is ready', $open->public_id, 'Private finding', $mine->public_id)->not->toContain('Hidden finding')->not->toContain($closed->public_id)
        ->and($fromThread)->toContain('Report is ready', $open->public_id)->not->toContain('Private finding')->not->toContain($mine->public_id)->not->toContain('Hidden finding')->not->toContain($closed->public_id)
        ->and($listed)->toContain($automation->public_id)->not->toContain('Private finding')->not->toContain($mine->public_id);
});

it('refuses all three tools when no person is behind the turn', function () {
    $from = Thread::factory()->create();

    foreach ([ListAutomations::class => [], AutomationRuns::class => ['automation' => 'x'], RunAutomation::class => ['automation' => 'x', 'revision' => 'y']] as $tool => $arguments) {
        [$isError, $text] = automationTool($tool, $arguments, null, $from);

        expect($isError)->toBeTrue($tool)->and($text)->toContain('No person');
    }
});

it('runs an automation the person may run and names its thread only to a person who may open it', function () {
    [$ana, $ben] = User::factory()->count(2)->create();
    $automation = Automation::factory()->active()->create(['created_by_user_id' => $ana->id, 'is_private' => true]);
    $thread = Thread::factory()->create();
    app(ThreadParticipants::class)->record($thread, $ben);
    $closed = Thread::factory()->private($ben)->create();
    $result = fn (AutomationRunState $state, array $attributes = []): AutomationRun => AutomationRun::factory()->create(['automation_id' => $automation->id, 'state' => $state, ...$attributes]);
    $running = $result(AutomationRunState::Running, ['thread_id' => $thread->id]);
    $unseen = $result(AutomationRunState::Running, ['thread_id' => $closed->id]);
    $skipped = $result(AutomationRunState::Skipped, ['headline' => 'It changed a moment ago.']);
    $waiting = $result(AutomationRunState::Waiting);
    $runner = $this->mock(AutomationRunner::class);
    $runner->shouldReceive('tryRepository')->andReturnNull();
    $runner->shouldReceive('start')->times(5)
        ->withArgs(fn (...$arguments) => $arguments[0]->is($automation) && $arguments[1] === AutomationRunReason::Manual && $arguments[6]->is($ana) && $arguments[11] === true)
        ->andReturn($running, $unseen, $skipped, $waiting, $unseen);
    $arguments = ['automation' => $automation->public_id, 'revision' => $automation->fresh()->revision()];

    [$isError, $text] = automationTool(RunAutomation::class, $arguments, $ana);

    expect($isError)->toBeFalse()->and($text)->toContain($thread->public_id);
    expect(ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'action')->latest('sequence')->first()->payload)
        ->toMatchArray(['kind' => 'automation.run', 'text' => $automation->name]);

    [$isError, $text] = automationTool(RunAutomation::class, $arguments, $ana);

    expect($isError)->toBeFalse()->and($text)->toStartWith('Started run')->not->toContain($closed->public_id);

    [$isError, $text] = automationTool(RunAutomation::class, $arguments, $ana);

    expect($isError)->toBeTrue()->and($text)->toBe('It changed a moment ago.');

    [$isError, $text] = automationTool(RunAutomation::class, $arguments, $ana);

    expect($isError)->toBeFalse()->and($text)->toBe("Started run {$waiting->id} of {$automation->name}. Its steps run first, then its thread opens.");

    $this->actingAs($ana)->post(route('automations.run-now', $automation), ['revision' => $arguments['revision']])
        ->assertSessionHas('success')->assertSessionMissing('flashLink');
});
