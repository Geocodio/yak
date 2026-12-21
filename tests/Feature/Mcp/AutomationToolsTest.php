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

beforeEach(function () {
    $this->ana = User::factory()->create(['name' => 'Ana Example']);
    $this->ben = User::factory()->create(['name' => 'Ben Example']);
    $this->admin = User::factory()->admin()->create();
});

it('lists team automations and own private ones, and hides the private ones of others', function () {
    $team = Automation::factory()->active()->create(['name' => 'weekly-report', 'created_by_user_id' => $this->ben->id]);
    $own = Automation::factory()->active()->create(['name' => 'my-private', 'is_private' => true, 'created_by_user_id' => $this->ana->id]);
    $other = Automation::factory()->active()->create(['name' => 'ben-private', 'is_private' => true, 'created_by_user_id' => $this->ben->id]);

    [$isError, $text] = automationTool(ListAutomations::class, [], $this->ana);

    expect($isError)->toBeFalse()
        ->and($text)->toContain($team->public_id, $own->public_id, $team->fresh()->revision())
        ->and($text)->not->toContain($other->public_id, 'ben-private');
});

it('shows an admin only the name of a private automation of someone else', function () {
    $other = Automation::factory()->active()->create(['name' => 'ben-private', 'is_private' => true, 'created_by_user_id' => $this->ben->id, 'prompt' => 'secret prompt']);

    [, $text] = automationTool(ListAutomations::class, [], $this->admin);

    expect($text)->toContain('ben-private', 'details are hidden')->not->toContain($other->revision());

    [$isError, $runs] = automationTool(AutomationRuns::class, ['automation' => $other->public_id], $this->admin);
    expect($isError)->toBeTrue()->and($runs)->toContain('private');
});

it('lists the runs of an automation with a thread only when the person may open it', function () {
    $automation = Automation::factory()->active()->create(['created_by_user_id' => $this->ben->id]);
    $open = Thread::factory()->create();
    $closed = Thread::factory()->private($this->ben)->create();
    AutomationRun::factory()->create(['automation_id' => $automation->id, 'state' => AutomationRunState::Result, 'headline' => 'Report is ready', 'thread_id' => $open->id]);
    AutomationRun::factory()->create(['automation_id' => $automation->id, 'state' => AutomationRunState::Result, 'headline' => 'Hidden finding', 'thread_id' => $closed->id]);

    [$isError, $text] = automationTool(AutomationRuns::class, ['automation' => $automation->public_id, 'limit' => 5], $this->ana);

    expect($isError)->toBeFalse()->and($text)->toContain('Report is ready', $open->public_id)->not->toContain('Hidden finding', $closed->public_id);
});

it('does not find an automation the person may not see', function () {
    $other = Automation::factory()->active()->create(['is_private' => true, 'created_by_user_id' => $this->ben->id]);

    [$isError, $text] = automationTool(AutomationRuns::class, ['automation' => $other->public_id], $this->ana);

    expect($isError)->toBeTrue()->and($text)->toContain('list_automations');
});

it('refuses all three tools when no person is behind the turn', function (string $tool, array $arguments) {
    [$isError, $text] = automationTool($tool, $arguments, null, Thread::factory()->create());

    expect($isError)->toBeTrue()->and($text)->toContain('No person');
})->with([
    'list' => [ListAutomations::class, []],
    'runs' => [AutomationRuns::class, ['automation' => 'x']],
    'run' => [RunAutomation::class, ['automation' => 'x', 'revision' => 'y']],
]);

it('runs an automation the person may run and answers with the thread', function () {
    $automation = Automation::factory()->active()->create(['created_by_user_id' => $this->ana->id, 'is_private' => true]);
    $thread = Thread::factory()->create();
    app(ThreadParticipants::class)->record($thread, $this->ben);
    $this->mock(AutomationRunner::class, fn ($mock) => $mock->shouldReceive('tryRepository')->andReturnNull())->shouldReceive('start')->once()->withArgs(fn (...$arguments) => $arguments[0]->is($automation) && $arguments[1] === AutomationRunReason::Manual && $arguments[6]->is($this->ana) && $arguments[11] === true)
        ->andReturn(AutomationRun::factory()->create(['automation_id' => $automation->id, 'state' => AutomationRunState::Running, 'thread_id' => $thread->id]));

    [$isError, $text] = automationTool(RunAutomation::class, ['automation' => $automation->public_id, 'revision' => $automation->fresh()->revision()], $this->ana);

    expect($text)->toContain($thread->public_id)->and($isError)->toBeFalse();
    expect(ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'action')->latest('sequence')->first()->payload)
        ->toMatchArray(['kind' => 'automation.run', 'text' => $automation->name]);
});

it('refuses a stale revision and starts nothing', function () {
    $automation = Automation::factory()->active()->create(['created_by_user_id' => $this->ana->id]);
    $this->mock(AutomationRunner::class)->shouldNotReceive('start');

    [$isError, $text] = automationTool(RunAutomation::class, ['automation' => $automation->public_id, 'revision' => 'old'], $this->ana);

    expect($isError)->toBeTrue()->and($text)->toBe('The automation changed. Call list_automations for the current revision.');
});

it('refuses to run an automation of another person that is turned off', function () {
    $automation = Automation::factory()->create(['created_by_user_id' => $this->ben->id, 'is_draft' => false, 'is_active' => false]);
    $this->mock(AutomationRunner::class)->shouldNotReceive('start');

    [$isError] = automationTool(RunAutomation::class, ['automation' => $automation->public_id, 'revision' => $automation->fresh()->revision()], $this->ana);

    expect($isError)->toBeTrue();
});

it('does not run a private automation of someone else', function () {
    $automation = Automation::factory()->active()->create(['is_private' => true, 'created_by_user_id' => $this->ben->id]);
    $this->mock(AutomationRunner::class)->shouldNotReceive('start');

    [$isError, $text] = automationTool(RunAutomation::class, ['automation' => $automation->public_id, 'revision' => $automation->fresh()->revision()], $this->admin);

    expect($isError)->toBeTrue()->and($text)->toContain('may not run');
});

it('names the thread of a run only to a person who may open it', function () {
    $automation = Automation::factory()->active()->create(['created_by_user_id' => $this->ana->id, 'is_private' => true]);
    $closed = Thread::factory()->private($this->ben)->create();
    $this->mock(AutomationRunner::class, fn ($mock) => $mock->shouldReceive('tryRepository')->andReturnNull())->shouldReceive('start')->once()
        ->andReturn(AutomationRun::factory()->create(['automation_id' => $automation->id, 'state' => AutomationRunState::Running, 'thread_id' => $closed->id]));

    [$isError, $text] = automationTool(RunAutomation::class, ['automation' => $automation->public_id, 'revision' => $automation->fresh()->revision()], $this->ana);

    expect($isError)->toBeFalse()->and($text)->toStartWith('Started run')->not->toContain($closed->public_id);
});

it('answers a skipped run as an error', function () {
    $automation = Automation::factory()->active()->create(['created_by_user_id' => $this->ana->id, 'is_private' => true]);
    $this->mock(AutomationRunner::class, fn ($mock) => $mock->shouldReceive('tryRepository')->andReturnNull())->shouldReceive('start')->once()
        ->andReturn(AutomationRun::factory()->create(['automation_id' => $automation->id, 'state' => AutomationRunState::Skipped, 'headline' => 'It changed a moment ago.']));

    [$isError, $text] = automationTool(RunAutomation::class, ['automation' => $automation->public_id, 'revision' => $automation->fresh()->revision()], $this->ana);

    expect($isError)->toBeTrue()->and($text)->toBe('It changed a moment ago.');
});

it('answers a run whose steps go first as started', function () {
    $automation = Automation::factory()->active()->create(['created_by_user_id' => $this->ana->id, 'is_private' => true]);
    $this->mock(AutomationRunner::class, fn ($mock) => $mock->shouldReceive('tryRepository')->andReturnNull())->shouldReceive('start')->once()
        ->andReturn($run = AutomationRun::factory()->create(['automation_id' => $automation->id, 'state' => AutomationRunState::Waiting]));

    [$isError, $text] = automationTool(RunAutomation::class, ['automation' => $automation->public_id, 'revision' => $automation->fresh()->revision()], $this->ana);

    expect($isError)->toBeFalse()->and($text)->toBe("Started run {$run->id} of {$automation->name}. Its steps run first, then its thread opens.");
});

it('gives the dashboard link to the thread of a run only to a person who may open it', function () {
    $automation = Automation::factory()->active()->create(['created_by_user_id' => $this->ana->id, 'is_private' => true]);
    $closed = Thread::factory()->private($this->ben)->create();
    $this->mock(AutomationRunner::class, fn ($mock) => $mock->shouldReceive('tryRepository')->andReturnNull())->shouldReceive('start')->once()
        ->andReturn(AutomationRun::factory()->create(['automation_id' => $automation->id, 'state' => AutomationRunState::Running, 'thread_id' => $closed->id]));

    $this->actingAs($this->ana)->post(route('automations.run-now', $automation), ['revision' => $automation->fresh()->revision()])
        ->assertSessionHas('success')->assertSessionMissing('flashLink');
});

it('hides the headline and thread of a run from a calling thread that may not read that thread', function () {
    $automation = Automation::factory()->active()->create(['created_by_user_id' => $this->ben->id]);
    $mine = Thread::factory()->private($this->ana)->create();
    AutomationRun::factory()->create(['automation_id' => $automation->id, 'state' => AutomationRunState::Result, 'headline' => 'Private finding', 'thread_id' => $mine->id]);
    $caller = Thread::factory()->create();

    [, $fromDevice] = automationTool(AutomationRuns::class, ['automation' => $automation->public_id], $this->ana);
    [, $fromThread] = automationTool(AutomationRuns::class, ['automation' => $automation->public_id], $this->ana, $caller);
    [, $listed] = automationTool(ListAutomations::class, [], $this->ana, $caller);

    expect($fromDevice)->toContain('Private finding', $mine->public_id)
        ->and($fromThread)->not->toContain('Private finding', $mine->public_id)
        ->and($listed)->not->toContain('Private finding', $mine->public_id);
});
