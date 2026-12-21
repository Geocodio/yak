<?php

use App\Enums\AutomationTrigger;
use App\Enums\BuiltInAutomation;
use App\Enums\RepositoryMode;
use App\Enums\StartMode;
use App\Models\Automation;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\Setting;
use App\Models\User;
use App\Services\Automations\AutomationVersions;
use App\Services\Automations\BuiltInAutomations;
use App\Services\Automations\Guardrails;
use App\Services\Automations\Steps\AutomationSteps;
use Illuminate\Support\Facades\Queue;

it('makes one automation row for each built-in job, holding Yak\'s version of it', function () {
    $rows = app(BuiltInAutomations::class)->ensureRows();

    expect($rows)->toHaveCount(5)
        ->and(Automation::query()->whereNotNull('built_in')->count())->toBe(5);

    foreach (BuiltInAutomation::cases() as $builtIn) {
        $row = Automation::query()->where('built_in', $builtIn->value)->sole();

        expect($row->name)->toBe($builtIn->label())
            ->and($row->prompt)->toBe($builtIn->defaultPrompt())
            ->and($row->trigger)->toBe($builtIn->trigger())
            ->and($row->is_active)->toBeTrue()
            ->and($row->is_draft)->toBeFalse()
            ->and($row->repository_mode)->toBe(RepositoryMode::All)
            ->and($row->start_mode)->toBe(StartMode::ByItself)
            ->and($row->schedule)->toBeNull()
            ->and($row->next_run_at)->toBeNull()
            ->and($row->created_by_user_id)->toBeNull()
            ->and(collect($row->steps)->pluck('step')->every(fn (string $step): bool => AutomationSteps::exists($step)))->toBeTrue();
    }

    expect(Automation::query()->where('built_in', 'ci-failure')->sole()->guardrails)->toBe(['open_at_once' => 3])
        ->and(Automation::query()->where('built_in', 'preview-repair')->sole()->guardrails)->toBe(['runs_per_day' => 3]);
});

it('makes the rows once, whoever asks first', function () {
    app(BuiltInAutomations::class)->isOn(BuiltInAutomation::FlakyTests);
    app(BuiltInAutomations::class)->ensureRows();
    app(BuiltInAutomations::class)->ensureRows();

    expect(Automation::query()->whereNotNull('built_in')->count())->toBe(5);
});

it('keeps the switch and the left-out repositories in the row', function () {
    $builtIns = app(BuiltInAutomations::class);
    $kept = Repository::factory()->create(['slug' => 'acme/kept']);
    $left = Repository::factory()->create(['slug' => 'acme/left']);

    expect($builtIns->allows(BuiltInAutomation::FlakyTests, $kept))->toBeTrue();

    $builtIns->exclude(BuiltInAutomation::FlakyTests, ['acme/left']);

    $row = Automation::query()->where('built_in', 'flaky-test')->sole();
    expect($row->excluded_repository_ids)->toBe([$left->id])
        ->and($builtIns->allows(BuiltInAutomation::FlakyTests, $left))->toBeFalse()
        ->and($builtIns->allows(BuiltInAutomation::FlakyTests, $kept))->toBeTrue()
        ->and($builtIns->allowedSlugs(BuiltInAutomation::FlakyTests))->toBe(['acme/kept']);

    $builtIns->switch(BuiltInAutomation::FlakyTests, false);

    expect($row->fresh()->is_active)->toBeFalse()
        ->and($builtIns->isOn(BuiltInAutomation::FlakyTests))->toBeFalse()
        ->and($builtIns->allows(BuiltInAutomation::FlakyTests, $kept))->toBeFalse();

    // A repository made later is on, as it always was.
    $later = Repository::factory()->create(['slug' => 'acme/later']);
    $builtIns->switch(BuiltInAutomation::FlakyTests, true);

    expect($builtIns->allows(BuiltInAutomation::FlakyTests, $later))->toBeTrue();
});

it('keeps the repositories of preview repair in the settings of the repository', function () {
    $builtIns = app(BuiltInAutomations::class);
    $repository = Repository::factory()->create(['slug' => 'acme/web', 'deployments_enabled' => true, 'preview_repair_enabled' => true]);

    $builtIns->exclude(BuiltInAutomation::PreviewRepairs, ['acme/web']);

    expect($repository->fresh()->preview_repair_enabled)->toBeFalse()
        ->and($builtIns->allows(BuiltInAutomation::PreviewRepairs, $repository->fresh()))->toBeFalse();
});

it('takes the switch and the left-out repositories of an install from what the previous release stored', function () {
    $left = Repository::factory()->create(['slug' => 'acme/left']);
    Setting::query()->create(['key' => 'built_in_automations.sentry', 'value' => ['isOn' => false, 'excludedRepositoryIds' => [$left->id]]]);

    $row = app(BuiltInAutomations::class)->row(BuiltInAutomation::SentryIssues);

    expect($row->is_active)->toBeFalse()
        ->and($row->excluded_repository_ids)->toBe([$left->id]);
});

it('makes the rows when it migrates an install that has people', function () {
    $migration = require database_path('migrations/2027_01_06_000006_create_built_in_automations.php');

    $migration->up();
    expect(Automation::query()->whereNotNull('built_in')->count())->toBe(0);

    User::factory()->create();
    $migration->up();
    expect(Automation::query()->whereNotNull('built_in')->count())->toBe(5);
});

it('never lets the schedule command start a built-in row as a plain run', function () {
    app(BuiltInAutomations::class)->ensureRows();

    $due = Automation::query()->whereNotNull('built_in')->where('is_active', true)
        ->whereIn('trigger', [AutomationTrigger::Time->value, AutomationTrigger::Check->value])->where('next_run_at', '<=', now())->count();

    expect($due)->toBe(0);
});

it('still lists the automations of people with the built-in rows present', function () {
    $admin = User::factory()->admin()->create();
    app(BuiltInAutomations::class)->ensureRows();

    $this->actingAs($admin)->get(route('automations.index'))->assertOk();
});

it('reads the caps of the built-in jobs through the guardrails: Yak value, repository override, team ceiling', function () {
    $builtIns = app(BuiltInAutomations::class);
    $repository = Repository::factory()->create(['slug' => 'acme/api']);
    $other = Repository::factory()->create(['slug' => 'acme/web']);

    expect($builtIns->cap(BuiltInAutomation::CiFailures, 'open_at_once', 3, $repository))->toBe(3)
        ->and($builtIns->cap(BuiltInAutomation::PreviewRepairs, 'runs_per_day', 3, $repository))->toBe(3);

    $builtIns->row(BuiltInAutomation::CiFailures)->update(['guardrails' => ['open_at_once' => 4, 'repositories' => ['acme/api' => ['open_at_once' => 99]]]]);

    expect($builtIns->cap(BuiltInAutomation::CiFailures, 'open_at_once', 3, $repository))->toBe(Guardrails::CEILINGS['open_at_once'])
        ->and($builtIns->cap(BuiltInAutomation::CiFailures, 'open_at_once', 3, $other))->toBe(4);

    app(Guardrails::class)->saveTeam([], ['open_at_once' => 2]);

    expect($builtIns->cap(BuiltInAutomation::CiFailures, 'open_at_once', 3, $other))->toBe(2);
});

it('takes the Sentry daily limit from the guardrails, and from the saved Sentry settings when there are none', function () {
    $builtIns = app(BuiltInAutomations::class);
    $repository = Repository::factory()->create(['slug' => 'acme/api', 'sentry_policy' => ['dailyLimit' => 7]]);

    expect($builtIns->sentryDailyLimit($repository))->toBe(7);

    $builtIns->row(BuiltInAutomation::SentryIssues)->update(['guardrails' => ['runs_per_day' => 2, 'repositories' => ['acme/api' => ['runs_per_day' => 9]]]]);

    expect($builtIns->sentryDailyLimit($repository))->toBe(9)
        ->and($builtIns->sentryDailyLimit(Repository::factory()->create()))->toBe(2);
});

it('keeps a repository\'s runs a day on the Sentry board and its Sentry limit on the settings page as one number', function () {
    linkGitHubPerson();
    Queue::fake();
    $builtIns = app(BuiltInAutomations::class);
    $admin = User::factory()->admin()->create();
    $repository = Repository::factory()->create(['slug' => 'acme/api']);
    ClaudeAccount::factory()->system()->create(['is_default' => true]);
    $row = $builtIns->row(BuiltInAutomation::SentryIssues);

    app(AutomationVersions::class)->save($row, ['guardrails' => ['repositories' => ['acme/api' => ['runs_per_day' => 9]]]], $admin);

    expect($repository->fresh()->sentry_policy)->toBe(['dailyLimit' => 9]);

    $this->actingAs($admin)->patch(route('repos.update', $repository), ['sentry_policy' => ['dailyLimit' => 3]])->assertRedirect();

    expect($row->fresh()->guardrails['repositories']['acme/api']['runs_per_day'])->toBe(3)
        ->and($builtIns->sentryDailyLimit($repository->fresh()))->toBe(3);
});

it('keeps a repository Sentry limit above the board ceiling in full, also when the board is saved again', function () {
    linkGitHubPerson();
    Queue::fake();
    $builtIns = app(BuiltInAutomations::class);
    $admin = User::factory()->admin()->create();
    $repository = Repository::factory()->create(['slug' => 'acme/api']);
    ClaudeAccount::factory()->system()->create(['is_default' => true]);
    $row = $builtIns->row(BuiltInAutomation::SentryIssues);

    $this->actingAs($admin)->patch(route('repos.update', $repository), ['sentry_policy' => ['dailyLimit' => 200]])->assertRedirect();
    expect($builtIns->sentryDailyLimit($repository->fresh()))->toBe(200);

    // The board shows the limit as its ceiling of 48 and sends it back with another change.
    app(AutomationVersions::class)->save($row->fresh(), ['guardrails' => ['open_at_once' => 2, 'repositories' => ['acme/api' => ['runs_per_day' => 48]]]], $admin);

    expect($repository->fresh()->sentry_policy['dailyLimit'])->toBe(200)
        ->and($builtIns->sentryDailyLimit($repository->fresh()))->toBe(200);

    app(AutomationVersions::class)->save($row->fresh(), ['guardrails' => ['open_at_once' => 2, 'repositories' => ['acme/api' => ['runs_per_day' => 10]]]], $admin);

    expect($repository->fresh()->sentry_policy['dailyLimit'])->toBe(10)
        ->and($builtIns->sentryDailyLimit($repository->fresh()))->toBe(10);
});

it('limits runs a day by the daily limit of the card held under the team ceiling, and the board value of a built-in', function () {
    $builtIns = app(BuiltInAutomations::class);
    $guardrails = app(Guardrails::class);
    $repository = Repository::factory()->create(['slug' => 'acme/api']);
    $row = $builtIns->row(BuiltInAutomation::PreviewRepairs);

    expect($row->daily_limit)->toBe(BuiltInAutomation::PREVIEW_INVESTIGATIONS_PER_DAY);

    $row->update(['daily_limit' => 20]);
    $guardrails->saveTeam([], ['runs_per_day' => 6]);

    expect($guardrails->dailyLimit($row->refresh()))->toBe(6)
        ->and($builtIns->cap(BuiltInAutomation::PreviewRepairs, 'runs_per_day', 3, $repository))->toBe(6);

    $row->update(['daily_limit' => 2]);

    expect($builtIns->cap(BuiltInAutomation::PreviewRepairs, 'runs_per_day', 3, $repository))->toBe(2);
});

it('caps a built-in at the team default when its own limit equals it, as the board shows', function () {
    $builtIns = app(BuiltInAutomations::class);
    $repository = Repository::factory()->create(['slug' => 'acme/api']);
    $builtIns->row(BuiltInAutomation::CiFailures)->update(['guardrails' => null]);
    app(Guardrails::class)->saveTeam(['open_at_once' => 7], []);

    expect($builtIns->cap(BuiltInAutomation::CiFailures, 'open_at_once', 3, $repository))->toBe(7);
});
