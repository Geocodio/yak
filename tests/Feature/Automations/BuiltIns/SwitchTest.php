<?php

use App\Enums\BuiltInAutomation;
use App\Enums\TaskStatus;
use App\Enums\ThreadVisibility;
use App\Http\Resources\AutomationRowData;
use App\Http\Resources\BuiltInAutomationData;
use App\Jobs\SyncSentryAlertsJob;
use App\Models\Automation;
use App\Models\Observation;
use App\Models\Repository;
use App\Models\SentryAlert;
use App\Models\Setting;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Automations\BuiltInAutomations;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__ . '/cases.php';

it('shows each built-in job on the page and lets an admin switch it', function (): void {
    builtInsAreaCases($this, [
        'shows every job on in every repository until an admin turns it off' => [function (): void {
            Queue::fake();
            Repository::factory()->create(['slug' => 'acme/api']);
            $admin = User::factory()->admin()->create();
            $member = User::factory()->create();

            $this->actingAs($member)->get(route('automations.index'))->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->has('builtIns', 5)
                    ->where('builtIns.0.id', 'ci-failure')
                    ->where('builtIns.0.name', 'Fix CI failures')
                    ->where('builtIns.0.trigger', 'call')
                    ->where('builtIns.0.isActive', true)
                    ->where('builtIns.0.canEdit', false)
                    ->where('builtIns.0.sentryPolicy', null)
                    ->where('builtIns.0.sentryAlertSummary', null)
                    ->where('builtIns.0.repositories', [['slug' => 'acme/api', 'isExcluded' => false]]));

            $this->patch(route('automations.built-in.update', 'ci-failure'), ['on' => false])->assertForbidden();
            expect($this->builtIns->isOn(BuiltInAutomation::CiFailures))->toBeTrue();

            $this->actingAs($admin)->patch(route('automations.built-in.update', 'ci-failure'), ['on' => false])->assertRedirect();

            expect(BuiltInAutomationData::for(BuiltInAutomation::CiFailures, $admin))->toMatchArray(['isActive' => false, 'canEdit' => true])
                ->and(BuiltInAutomationData::for(BuiltInAutomation::FlakyTests, $admin)['isActive'])->toBeTrue();

            $this->patch(route('automations.built-in.update', 'ci-failure'), ['excludedRepositories' => ['acme/nowhere']])->assertSessionHasErrors('excludedRepositories.0');
            Queue::assertNotPushed(SyncSentryAlertsJob::class);
        }],

        'keeps a job out of the chosen repositories, also after a switch and a rename' => [function (): void {
            $api = Repository::factory()->create(['slug' => 'acme/api']);
            $web = Repository::factory()->create(['slug' => 'acme/web']);
            $admin = User::factory()->admin()->create();

            $this->actingAs($admin)->patch(route('automations.built-in.update', 'flaky-test'), ['excludedRepositories' => ['acme/api']])->assertRedirect();
            $this->patch(route('automations.built-in.update', 'flaky-test'), ['on' => false]);

            expect(Setting::query()->where('key', 'built_in_automations.flaky-test')->sole()->value)->toBe(['isOn' => false, 'excludedRepositoryIds' => [$api->id]]);

            $this->patch(route('automations.built-in.update', 'flaky-test'), ['on' => true]);
            $api->update(['slug' => 'acme/backend']);

            expect($this->builtIns->allows(BuiltInAutomation::FlakyTests, $api->fresh()))->toBeFalse()
                ->and($this->builtIns->allows(BuiltInAutomation::FlakyTests, $web))->toBeTrue()
                ->and($this->builtIns->allows(BuiltInAutomation::FlakyTests, Repository::factory()->create()))->toBeTrue()
                ->and($this->builtIns->allows(BuiltInAutomation::CiFailures, $api->fresh()))->toBeTrue();
        }],

        'keeps the choice of a repository that the page does not offer now' => [function (): void {
            $paused = Repository::factory()->create(['slug' => 'acme/paused']);
            Repository::factory()->create(['slug' => 'acme/web']);
            $this->builtIns->exclude(BuiltInAutomation::CiFailures, ['acme/paused']);
            $paused->update(['is_active' => false]);

            $this->builtIns->exclude(BuiltInAutomation::CiFailures, []);

            expect($this->builtIns->isExcluded(BuiltInAutomation::CiFailures, $paused))->toBeTrue();
        }],

        'keeps the repositories of preview repair in the settings of each repository' => [function (): void {
            $web = Repository::factory()->create(['slug' => 'acme/web', 'deployments_enabled' => true, 'preview_repair_enabled' => true]);
            Repository::factory()->create(['slug' => 'acme/api', 'deployments_enabled' => false]);

            $this->builtIns->exclude(BuiltInAutomation::PreviewRepairs, ['acme/web']);

            expect($web->fresh()->preview_repair_enabled)->toBeFalse()
                ->and($this->builtIns->allows(BuiltInAutomation::PreviewRepairs, $web->fresh()))->toBeFalse()
                ->and(BuiltInAutomationData::for(BuiltInAutomation::PreviewRepairs, User::factory()->create())['repositories'])->toBe([['slug' => 'acme/web', 'isExcluded' => true]]);
        }],

        'lists only repositories that link a Sentry project for the Sentry job, and counts its alerts' => [function (): void {
            $linked = Repository::factory()->create(['slug' => 'acme/linked', 'sentry_projects' => ['yak', 'yak-ios']]);
            Repository::factory()->create(['slug' => 'acme/none', 'sentry_projects' => null]);
            Repository::factory()->create(['slug' => 'acme/empty', 'sentry_projects' => []]);
            SentryAlert::factory()->count(2)->create(['repository_id' => $linked->id]);
            SentryAlert::factory()->create(['repository_id' => $linked->id, 'status' => 'failed']);

            $row = BuiltInAutomationData::for(BuiltInAutomation::SentryIssues, User::factory()->create());

            expect($this->builtIns->repositories(BuiltInAutomation::SentryIssues)->pluck('slug')->all())->toBe(['acme/linked'])
                ->and($row['sentryAlertSummary'])->toMatchArray(['activeCount' => 2, 'failedCount' => 1, 'repositoryCount' => 1])
                ->and($row['sentryPolicy'])->toHaveKey('dailyLimit');
        }],

        'offers review tuning only where reviews are on' => [function (): void {
            Repository::factory()->create(['slug' => 'acme/reviewed', 'pr_review_enabled' => true]);
            Repository::factory()->create(['slug' => 'acme/quiet', 'pr_review_enabled' => false]);

            expect($this->builtIns->allowedSlugs(BuiltInAutomation::TunePrReviews))->toBe(['acme/reviewed']);
        }],

        'asks to connect Sentry before its job can be switched' => [function (): void {
            config(['yak.channels.sentry.auth_token' => null, 'yak.channels.sentry.webhook_secret' => null]);
            $admin = User::factory()->admin()->create();

            expect(BuiltInAutomationData::for(BuiltInAutomation::SentryIssues, $admin)['setUpUrl'])->toBe(route('channels'))
                ->and(BuiltInAutomationData::for(BuiltInAutomation::CiFailures, $admin)['setUpUrl'])->toBeNull();
        }],

        'syncs the Sentry alerts when the Sentry job changes, and lets only an admin save the Sentry policy' => [function (): void {
            Queue::fake();
            Repository::factory()->create(['sentry_projects' => ['backend']]);

            $this->actingAs(User::factory()->create())->put(route('automations.built-in.sentry-policy.update'), ['dailyLimit' => 7])->assertForbidden();
            Queue::assertNothingPushed();

            $this->actingAs(User::factory()->admin()->create())->patch(route('automations.built-in.update', 'sentry'), ['on' => false])->assertRedirect();
            Queue::assertPushed(SyncSentryAlertsJob::class, 1);
        }],

        'reads the runs of a job from the tasks it started' => [function (array $attributes, string $state, ?string $headline): void {
            $task = YakTask::factory()->create(['source' => 'ci-failure', 'description' => 'Pin the Node version', 'title' => 'Pin the Node version', 'pr_url' => null, 'completed_at' => null, ...$attributes]);
            YakTask::factory()->create(['source' => 'ci-failure', 'parent_task_id' => $task->id]);
            YakTask::factory()->create(['source' => 'slack']);

            $runs = $this->actingAs(User::factory()->create())->getJson(route('automations.built-in.runs', 'ci-failure'))->assertOk()->json('runs');

            expect($runs)->toBe([['id' => $task->id, 'state' => $state, 'headline' => $headline, 'at' => ($task->completed_at ?? $task->created_at)->toIso8601String(), 'threadId' => $task->fresh()->thread->public_id]]);
        }, [
            'a PR' => [['status' => TaskStatus::Success, 'pr_url' => 'https://github.com/acme/api/pull/482'], 'result', 'PR #482: Pin the Node version'],
            'a PR of a task that failed later' => [['status' => TaskStatus::Failed, 'pr_url' => 'https://github.com/acme/api/pull/482'], 'result', 'PR #482: Pin the Node version'],
            'no PR' => [['status' => TaskStatus::Success, 'completed_at' => '2026-01-01 10:00:00'], 'quiet', 'No PR: Pin the Node version'],
            'a failure' => [['status' => TaskStatus::Failed], 'failed', 'Pin the Node version'],
            'an expired task' => [['status' => TaskStatus::Expired], 'failed', 'Pin the Node version'],
            'a cancelled task' => [['status' => TaskStatus::Cancelled], 'skipped', 'Pin the Node version'],
            'a task that waits' => [['status' => TaskStatus::Pending], 'waiting', 'Pin the Node version'],
            'work in progress' => [['status' => TaskStatus::Running], 'running', 'Pin the Node version'],
        ]],

        'shows the newest runs and the newest pull request on the page' => [function (): void {
            $withPullRequest = YakTask::factory()->create(['source' => 'flaky-test', 'status' => TaskStatus::Success, 'pr_url' => 'https://github.com/acme/api/pull/1']);
            $newest = YakTask::factory()->count(AutomationRowData::RUNS_SHOWN)->create(['source' => 'flaky-test', 'status' => TaskStatus::Success, 'pr_url' => null])->last();

            $row = BuiltInAutomationData::for(BuiltInAutomation::FlakyTests, User::factory()->create());

            expect($row['runs'])->toHaveCount(AutomationRowData::RUNS_SHOWN)
                ->and($row['runs'][0]['id'])->toBe($newest->id)
                ->and($row['lastResult']['id'])->toBe($withPullRequest->id);
        }],

        'never names a task whose thread the viewer may not open' => [function (): void {
            $task = YakTask::factory()->create(['source' => 'ci-failure', 'title' => 'A private title', 'description' => 'A private title']);
            Thread::query()->whereKey($task->fresh()->thread_id)->update(['visibility' => ThreadVisibility::Private, 'owner_user_id' => User::factory()->create()->id]);

            $runs = $this->actingAs(User::factory()->create())->getJson(route('automations.built-in.runs', 'ci-failure'))->assertOk()->assertDontSee('A private title')->json('runs');
            $this->get(route('automations.index'))->assertOk()->assertDontSee('A private title');

            expect($runs)->toBe([]);
        }],

        'writes down why a job did not work' => [function (bool $isOn, string $why): void {
            $repository = Repository::factory()->create(['slug' => 'acme/api']);
            $this->builtIns->switch(BuiltInAutomation::CiFailures, $isOn);

            $this->builtIns->recordStopped(BuiltInAutomation::CiFailures, $repository, 'A job failed', 'job:1');

            expect(Observation::query()->where('kind', 'ci_failure.turned_off')->sole())
                ->summary->toBe("A job failed, but {$why} on the Automations page.")
                ->repo->toBe('acme/api');
        }, [
            'the job is off' => [false, '"Fix CI failures" is off'],
            'the repository is left out' => [true, '"Fix CI failures" does not work in acme/api'],
        ]],

        'still lists the automations of people next to the built-in rows' => [function (): void {
            $admin = User::factory()->admin()->create();
            $this->builtIns->ensureRows();
            Automation::factory()->active()->create(['name' => 'Mine', 'created_by_user_id' => $admin->id]);

            $this->actingAs($admin)->get(route('automations.index'))->assertOk()->assertSee('Mine');
        }],
    ], function (): void {
        $this->builtIns = app(BuiltInAutomations::class);
    });
});
