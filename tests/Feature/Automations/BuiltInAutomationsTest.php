<?php

use App\Enums\BuiltInAutomation;
use App\Enums\TaskStatus;
use App\Enums\ThreadVisibility;
use App\Http\Resources\BuiltInAutomationData;
use App\Models\Repository;
use App\Models\Setting;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Automations\BuiltInAutomations;
use App\Services\Threads\RunawayGuard;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->admin = User::factory()->admin()->create();
    $this->member = User::factory()->create();
    $this->builtIns = app(BuiltInAutomations::class);
});

it('has a built-in row for every job that Yak starts by itself', function () {
    expect(array_column(BuiltInAutomation::cases(), 'value'))->toEqualCanonicalizing(RunawayGuard::SELF_STARTED_SOURCES);
});

it('shows every job on until an admin turns it off', function () {
    Repository::factory()->create(['slug' => 'acme/api']);

    $this->actingAs($this->member)->get(route('automations.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->has('builtIns', 5)
            ->where('builtIns.0.id', 'ci-failure')
            ->where('builtIns.0.isActive', true)
            ->where('builtIns.0.canEdit', false)
            ->where('builtIns.0.repositories', [['slug' => 'acme/api', 'isExcluded' => false]]));

    $this->actingAs($this->admin)->patch(route('automations.built-in.update', 'ci-failure'), ['on' => false])->assertRedirect();

    expect(BuiltInAutomationData::for(BuiltInAutomation::CiFailures, $this->admin))->toMatchArray(['isActive' => false, 'canEdit' => true])
        ->and(BuiltInAutomationData::for(BuiltInAutomation::FlakyTests, $this->admin)['isActive'])->toBeTrue();
});

it('lets only an admin change a built-in job', function () {
    $this->actingAs($this->member)->patch(route('automations.built-in.update', 'ci-failure'), ['on' => false])->assertForbidden();

    expect($this->builtIns->isOn(BuiltInAutomation::CiFailures))->toBeTrue();
});

it('keeps a job out of the chosen repositories, also after a switch and a rename', function () {
    $api = Repository::factory()->create(['slug' => 'acme/api']);
    $web = Repository::factory()->create(['slug' => 'acme/web']);

    $this->actingAs($this->admin)->patch(route('automations.built-in.update', 'flaky-test'), ['excludedRepositories' => ['acme/api']])->assertRedirect();
    $this->patch(route('automations.built-in.update', 'flaky-test'), ['on' => false]);
    $this->patch(route('automations.built-in.update', 'flaky-test'), ['on' => true]);
    $api->update(['slug' => 'acme/backend']);

    expect($this->builtIns->allows(BuiltInAutomation::FlakyTests, $api->fresh()))->toBeFalse()
        ->and($this->builtIns->allows(BuiltInAutomation::FlakyTests, $web))->toBeTrue()
        ->and($this->builtIns->allows(BuiltInAutomation::FlakyTests, Repository::factory()->create()))->toBeTrue()
        ->and($this->builtIns->allows(BuiltInAutomation::CiFailures, $api->fresh()))->toBeTrue();
});

it('keeps the setting the previous release reads in step with the switch and the left-out repositories', function () {
    $api = Repository::factory()->create(['slug' => 'acme/api']);

    $this->actingAs($this->admin)->patch(route('automations.built-in.update', 'flaky-test'), ['excludedRepositories' => ['acme/api']])->assertRedirect();
    $this->patch(route('automations.built-in.update', 'flaky-test'), ['on' => false]);

    expect(Setting::query()->where('key', 'built_in_automations.flaky-test')->sole()->value)->toBe(['isOn' => false, 'excludedRepositoryIds' => [$api->id]]);
});

it('keeps the choice of a repository that the page does not offer now', function () {
    $paused = Repository::factory()->create(['slug' => 'acme/paused']);
    Repository::factory()->create(['slug' => 'acme/web']);
    $this->builtIns->exclude(BuiltInAutomation::CiFailures, ['acme/paused']);
    $paused->update(['is_active' => false]);

    $this->builtIns->exclude(BuiltInAutomation::CiFailures, []);

    expect($this->builtIns->isExcluded(BuiltInAutomation::CiFailures, $paused))->toBeTrue();
});

it('shares the repositories of preview repair with the settings of each repository', function () {
    $web = Repository::factory()->create(['slug' => 'acme/web', 'deployments_enabled' => true, 'preview_repair_enabled' => true]);
    Repository::factory()->create(['slug' => 'acme/api', 'deployments_enabled' => false]);

    $this->builtIns->exclude(BuiltInAutomation::PreviewRepairs, ['acme/web']);

    expect($web->fresh()->preview_repair_enabled)->toBeFalse()
        ->and(BuiltInAutomationData::for(BuiltInAutomation::PreviewRepairs, $this->admin)['repositories'])->toBe([['slug' => 'acme/web', 'isExcluded' => true]]);
});

it('asks to connect Sentry before its job can be switched', function () {
    config(['yak.channels.sentry.auth_token' => null, 'yak.channels.sentry.webhook_secret' => null]);

    expect(BuiltInAutomationData::for(BuiltInAutomation::SentryIssues, $this->admin)['setUpUrl'])->toBe(route('channels'))
        ->and(BuiltInAutomationData::for(BuiltInAutomation::CiFailures, $this->admin)['setUpUrl'])->toBeNull();
});

it('reads the runs of a job from the tasks it started', function (array $attributes, string $state, string $headline) {
    $task = YakTask::factory()->create(['source' => 'ci-failure', 'title' => 'Pin the Node version', 'pr_url' => null, ...$attributes]);
    YakTask::factory()->create(['source' => 'ci-failure', 'parent_task_id' => $task->id]);
    YakTask::factory()->create(['source' => 'slack']);

    $runs = $this->actingAs($this->member)->getJson(route('automations.built-in.runs', 'ci-failure'))->assertOk()->json('runs');

    expect($runs)->toHaveCount(1)
        ->and($runs[0])->toMatchArray(['id' => $task->id, 'state' => $state, 'headline' => $headline, 'threadId' => $task->fresh()->thread->public_id]);
})->with([
    'a PR' => [['status' => TaskStatus::Success, 'pr_url' => 'https://github.com/acme/api/pull/482'], 'result', 'PR #482: Pin the Node version'],
    'a PR of a task that failed later' => [['status' => TaskStatus::Failed, 'pr_url' => 'https://github.com/acme/api/pull/482'], 'result', 'PR #482: Pin the Node version'],
    'no PR' => [['status' => TaskStatus::Success], 'quiet', 'No PR: Pin the Node version'],
    'a failure' => [['status' => TaskStatus::Failed], 'failed', 'Pin the Node version'],
    'a cancelled task' => [['status' => TaskStatus::Cancelled], 'skipped', 'Pin the Node version'],
    'work in progress' => [['status' => TaskStatus::Running], 'running', 'Pin the Node version'],
]);

it('never names a task whose thread the viewer may not open', function () {
    $task = YakTask::factory()->create(['source' => 'ci-failure', 'title' => 'A private title']);
    Thread::query()->whereKey($task->fresh()->thread_id)->update(['visibility' => ThreadVisibility::Private, 'owner_user_id' => $this->admin->id]);

    $this->actingAs($this->member)->getJson(route('automations.built-in.runs', 'ci-failure'))->assertOk()->assertDontSee('A private title');
    $this->get(route('automations.index'))->assertDontSee('A private title');
});

it('lists only repositories that link a Sentry project for the Sentry job', function () {
    Repository::factory()->create(['slug' => 'acme/linked', 'sentry_projects' => ['yak', 'yak-ios']]);
    Repository::factory()->create(['slug' => 'acme/none', 'sentry_projects' => null]);
    Repository::factory()->create(['slug' => 'acme/empty', 'sentry_projects' => []]);

    expect($this->builtIns->repositories(BuiltInAutomation::SentryIssues)->pluck('slug')->all())->toBe(['acme/linked']);
});
