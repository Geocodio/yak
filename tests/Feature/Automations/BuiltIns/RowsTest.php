<?php

use App\Channels\Sentry\SentryPolicy;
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
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/cases.php';

it('keeps one row for each built-in job with its switch, repositories and limits', function (): void {
    builtInsAreaCases($this, [
        'makes one automation row for each job, once, holding the version of Yak' => [function (): void {
            $this->builtIns->isOn(BuiltInAutomation::FlakyTests);
            $rows = $this->builtIns->ensureRows();
            $this->builtIns->ensureRows();

            expect($rows)->toHaveCount(5)->and(Automation::query()->whereNotNull('built_in')->count())->toBe(5);

            foreach ($rows as $row) {
                $builtIn = BuiltInAutomation::from($row->built_in);
                $row = $row->fresh();

                expect($row)->name->toBe($builtIn->label())->prompt->toBe($builtIn->defaultPrompt())->trigger->toBe($builtIn->trigger())
                    ->is_active->toBeTrue()->is_draft->toBeFalse()->repository_mode->toBe(RepositoryMode::All)->start_mode->toBe(StartMode::ByItself)
                    ->schedule->toBeNull()->next_run_at->toBeNull()->created_by_user_id->toBeNull()->tell_user_ids->toBe([])->allowed_writes->toBe([])
                    ->and(AutomationSteps::exists($row->steps[0]['step']))->toBeTrue();
            }

            expect($this->builtIns->row(BuiltInAutomation::CiFailures)->guardrails)->toBe(['open_at_once' => 3])
                ->and($this->builtIns->row(BuiltInAutomation::PreviewRepairs)->guardrails)->toBe(['runs_per_day' => 3])
                ->and($this->builtIns->row(BuiltInAutomation::PreviewRepairs)->daily_limit)->toBe(3)
                ->and($this->builtIns->row(BuiltInAutomation::FlakyTests)->daily_limit)->toBe(4);
        }],

        'never lets the schedule command start a built-in row' => [function (): void {
            Queue::fake();
            $this->builtIns->ensureRows();
            $this->travel(8)->days();

            expect(Artisan::call('yak:run-automations'))->toBe(0);

            expect(Automation::query()->whereHas('runs')->count())->toBe(0);
            Queue::assertNothingPushed();
        }],

        'keeps the switch and the left-out repositories in the row' => [function (): void {
            $kept = Repository::factory()->create(['slug' => 'acme/kept']);
            $left = Repository::factory()->create(['slug' => 'acme/left']);

            $this->builtIns->exclude(BuiltInAutomation::FlakyTests, ['acme/left']);
            $row = $this->builtIns->row(BuiltInAutomation::FlakyTests);

            expect($row->excluded_repository_ids)->toBe([$left->id])
                ->and($this->builtIns->allows(BuiltInAutomation::FlakyTests, $left))->toBeFalse()
                ->and($this->builtIns->allows(BuiltInAutomation::FlakyTests, $kept))->toBeTrue()
                ->and($this->builtIns->allowedSlugs(BuiltInAutomation::FlakyTests))->toBe(['acme/kept']);

            $this->builtIns->switch(BuiltInAutomation::FlakyTests, false);

            expect($row->fresh()->is_active)->toBeFalse()
                ->and($this->builtIns->allows(BuiltInAutomation::FlakyTests, $kept))->toBeFalse();
        }],

        'takes the switch and the left-out repositories from what the previous release stored' => [function (): void {
            $left = Repository::factory()->create();
            Setting::query()->create(['key' => 'built_in_automations.sentry', 'value' => ['isOn' => false, 'excludedRepositoryIds' => [$left->id]]]);

            expect($this->builtIns->row(BuiltInAutomation::SentryIssues))->is_active->toBeFalse()->excluded_repository_ids->toBe([$left->id]);
        }],

        'makes the rows when it migrates an install that has people' => [function (): void {
            $migration = require database_path('migrations/2027_01_06_000006_create_built_in_automations.php');

            $migration->up();
            expect(Automation::query()->whereNotNull('built_in')->count())->toBe(0);

            User::factory()->create();
            $migration->up();
            expect(Automation::query()->whereNotNull('built_in')->count())->toBe(5);
        }],

        'reads a cap as the value of Yak, then the repository, held under the team ceiling' => [function (): void {
            $repository = Repository::factory()->create(['slug' => 'acme/api']);
            $other = Repository::factory()->create(['slug' => 'acme/web']);

            expect($this->builtIns->cap(BuiltInAutomation::CiFailures, 'open_at_once', 3, $repository))->toBe(3)
                ->and($this->builtIns->cap(BuiltInAutomation::PreviewRepairs, 'runs_per_day', 99, $repository))->toBe(3);

            $this->builtIns->row(BuiltInAutomation::CiFailures)->update(['guardrails' => ['open_at_once' => 4, 'repositories' => ['acme/api' => ['open_at_once' => 99]]]]);

            expect($this->builtIns->cap(BuiltInAutomation::CiFailures, 'open_at_once', 3, $repository))->toBe(15)
                ->and($this->builtIns->cap(BuiltInAutomation::CiFailures, 'open_at_once', 3, $other))->toBe(4);

            app(Guardrails::class)->saveTeam([], ['open_at_once' => 2]);
            expect($this->builtIns->cap(BuiltInAutomation::CiFailures, 'open_at_once', 3, $other))->toBe(2);
        }],

        'takes the team default when a job has no limit of its own' => [function (): void {
            $this->builtIns->row(BuiltInAutomation::CiFailures)->update(['guardrails' => null]);
            app(Guardrails::class)->saveTeam(['open_at_once' => 7], []);

            expect($this->builtIns->cap(BuiltInAutomation::CiFailures, 'open_at_once', 3, Repository::factory()->create()))->toBe(7);
        }],

        'limits the runs a day of a job by its daily limit held under the team ceiling' => [function (): void {
            $repository = Repository::factory()->create();
            $row = $this->builtIns->row(BuiltInAutomation::PreviewRepairs);
            $row->update(['daily_limit' => 20]);
            app(Guardrails::class)->saveTeam([], ['runs_per_day' => 6]);

            expect(app(Guardrails::class)->dailyLimit($row->refresh()))->toBe(6)
                ->and($this->builtIns->cap(BuiltInAutomation::PreviewRepairs, 'runs_per_day', 3, $repository))->toBe(6);

            $row->update(['daily_limit' => 2]);
            expect($this->builtIns->cap(BuiltInAutomation::PreviewRepairs, 'runs_per_day', 3, $repository))->toBe(2);
        }],

        'takes the Sentry daily limit from the board, and from the saved Sentry settings when it has none' => [function (): void {
            $repository = Repository::factory()->create(['slug' => 'acme/api', 'sentry_policy' => ['dailyLimit' => 7]]);

            expect($this->builtIns->sentryDailyLimit($repository))->toBe(7);

            $this->builtIns->row(BuiltInAutomation::SentryIssues)->update(['guardrails' => ['runs_per_day' => 2, 'repositories' => ['acme/api' => ['runs_per_day' => 9]]]]);

            expect($this->builtIns->sentryDailyLimit($repository))->toBe(9)
                ->and($this->builtIns->sentryDailyLimit(Repository::factory()->create()))->toBe(2);
        }],

        'keeps the runs a day on the Sentry board and the Sentry limits of the settings as one number' => [function (): void {
            linkGitHubPerson();
            Queue::fake();
            ClaudeAccount::factory()->system()->create(['is_default' => true]);
            $admin = User::factory()->admin()->create();
            $repository = Repository::factory()->create(['slug' => 'acme/api']);
            $row = $this->builtIns->row(BuiltInAutomation::SentryIssues);
            $save = fn (array $changes) => app(AutomationVersions::class)->save($row->fresh(), $changes, $admin);
            $board = fn (int $runs): array => ['guardrails' => ['open_at_once' => 2, 'repositories' => ['acme/api' => ['runs_per_day' => $runs]]]];
            $repositoryLimit = fn (int $limit) => $this->actingAs($admin)->patch(route('repos.update', $repository), ['sentry_policy' => ['dailyLimit' => $limit]])->assertRedirect();

            $save(['daily_limit' => 2]);
            expect($this->builtIns->sentryDailyLimit($repository))->toBe(2)
                ->and(SentryPolicy::global()->values['dailyLimit'])->toBe(2);

            $this->actingAs($admin)->put(route('automations.built-in.sentry-policy.update'), [...SentryPolicy::global()->values, 'dailyLimit' => 7])->assertRedirect();
            expect($this->builtIns->sentryDailyLimit($repository))->toBe(7)
                ->and($row->fresh()->daily_limit)->toBe(7);

            $save($board(9));
            expect($repository->fresh()->sentry_policy)->toBe(['dailyLimit' => 9]);

            $repositoryLimit(3);
            expect($row->fresh()->guardrails['repositories']['acme/api']['runs_per_day'])->toBe(3)
                ->and($this->builtIns->sentryDailyLimit($repository->fresh()))->toBe(3);

            // A limit above the ceiling of 48 shows as 48; saving the shown value again keeps the limit.
            $repositoryLimit(200);
            expect($this->builtIns->sentryDailyLimit($repository->fresh()))->toBe(200);

            $save($board(48));
            expect($repository->fresh()->sentry_policy['dailyLimit'])->toBe(200)
                ->and($this->builtIns->sentryDailyLimit($repository->fresh()))->toBe(200);

            $save($board(10));
            expect($repository->fresh()->sentry_policy['dailyLimit'])->toBe(10)
                ->and($this->builtIns->sentryDailyLimit($repository->fresh()))->toBe(10);
        }],
    ], function (): void {
        $this->builtIns = app(BuiltInAutomations::class);
    });
});
