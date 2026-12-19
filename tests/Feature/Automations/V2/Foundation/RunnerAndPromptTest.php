<?php

use App\Enums\AutomationRunReason;
use App\Enums\RepositoryMode;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\Repository;
use App\Models\User;
use App\Services\Automations\AutomationRunner;
use App\Services\Automations\Prompt\HandOffSection;

it('prints the run prompt exactly as before while the sections are empty', function () {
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

    expect($text)->toBe(<<<'TEXT'
This is a run of the automation "Weekly look". Yak started it; nobody is watching. In this run:

- Ask no questions and raise no decisions. Make the sensible choice, and put what a person must decide in the headline of the result.
- Do the work in this thread and propose no plan. For a repository this thread does not have, call `add_repository`.
- You may read, change code (Yak opens the pull request) and tell people. Do not change anything in another system.

## Task

Look at the report.

## How to end

Commit any code you changed. Then call `finish_run` once, as your last tool call:

- `outcome: "nothing"` when nothing needs a person. The thread closes quietly and nobody is told.
- `outcome: "result"` with a one-line `headline` when there is something to report, such as a pull request. Yak tells the people who asked to hear about it.

TEXT);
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

it('starts a run for every active repository in mode all', function () {
    Repository::factory()->count(2)->create();
    $expected = Repository::query()->selectable()->where('is_active', true)->count();
    $automation = Automation::factory()->active()->create(['created_by_user_id' => User::factory()->create()->id, 'repository_mode' => RepositoryMode::All, 'daily_limit' => 10]);

    expect(app(AutomationRunner::class)->startFor($automation, AutomationRunReason::Manual))->toHaveCount($expected);
});
