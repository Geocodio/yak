<?php

use App\Enums\AutomationRunReason;
use App\Enums\RepositoryMode;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\Repository;
use App\Models\User;
use App\Services\Automations\AutomationRunner;
use App\Services\Automations\Prompt\HandOffSection;

it('prints the run prompt with the memory section and the sections that are still empty left out', function () {
    $run = AutomationRun::factory()->create();

    $text = view('prompts.automations.run', [
        'name' => 'Weekly look',
        'prompt' => 'Look at the report.',
        'isContinuation' => false,
        'payload' => null,
        'reading' => null,
        'checkText' => null,
        'allowedWrites' => [],
        'run' => $run,
    ])->render();
    $text = str_replace(app(HandOffSection::class)->render($run) . "\n\n", '', $text);

    expect($text)->toStartWith('This is a run of the automation "Weekly look". Yak started it; nobody is watching. In this run:')
        ->toContain("## What earlier runs wrote down\n\nThese notes were written by earlier runs")
        ->toContain("## Task\n\nLook at the report.\n\n## How to end\n\nCommit any code you changed.")
        ->not->toContain('What the other tool sent');
});

it('starts one run per repository of the automation and records the repository on each', function () {
    $user = User::factory()->create();
    $automation = Automation::factory()->active()->create([
        'created_by_user_id' => $user->id,
        'repository_mode' => RepositoryMode::List,
        'repositories' => ['acme/one', 'acme/two'],
        'daily_limit' => 10,
    ]);

    $runs = app(AutomationRunner::class)->startFor($automation, AutomationRunReason::Time, triggerDepth: 1, originAutomationId: 7);

    expect($runs)->toHaveCount(2)
        ->and(array_map(fn (AutomationRun $run): ?string => $run->repository, $runs))->toBe(['acme/one', 'acme/two'])
        ->and($runs[0]->trigger_depth)->toBe(1)
        ->and($runs[0]->origin_automation_id)->toBe(7);
});

it('starts one run for the single repository of a mode of one, or for the one that is named', function () {
    $automation = Automation::factory()->active()->create(['created_by_user_id' => User::factory()->create()->id, 'repositories' => ['acme/one', 'acme/two'], 'daily_limit' => 10]);
    $runner = app(AutomationRunner::class);

    expect($runner->startFor($automation, AutomationRunReason::Manual))->toHaveCount(1)
        ->and($runner->startFor($automation, AutomationRunReason::Manual, repository: 'acme/two')[0]->repository)->toBe('acme/two');
});

it('starts a run for every active repository in mode all, and for no inactive or workspace one', function () {
    Repository::query()->delete();
    Repository::factory()->create(['slug' => 'acme/beta']);
    Repository::factory()->create(['slug' => 'acme/alpha']);
    Repository::factory()->inactive()->create(['slug' => 'acme/dormant']);
    Repository::factory()->workspace()->create();
    $automation = Automation::factory()->active()->create(['created_by_user_id' => User::factory()->create()->id, 'repository_mode' => RepositoryMode::All, 'daily_limit' => 10]);

    $runs = app(AutomationRunner::class)->startFor($automation, AutomationRunReason::Manual);

    expect(collect($runs)->pluck('repository')->sort()->values()->all())->toBe(['acme/alpha', 'acme/beta']);
});
