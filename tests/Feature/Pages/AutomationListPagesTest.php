<?php

use App\Enums\AutomationRunState;
use App\Enums\BuiltInAutomation;
use App\Enums\ThreadStatus;
use App\Models\Automation;
use App\Models\AutomationDraft;
use App\Models\AutomationRun;
use App\Models\AutomationSuggestion;
use App\Models\Connection;
use App\Models\DigestPreference;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Services\Automations\BuiltInAutomations;
use Illuminate\Support\Facades\Queue;
use Tests\Support\SavedPage;

/*
 * The list of automations, the card of a proposal and the settings of automations that the page tests (tests/Pages/automations)
 * open. UPDATE_PAGE_FIXTURES=1 saves them again.
 */
beforeEach(function (): void {
    SavedPage::start();
    Queue::fake();
    $this->jane = User::factory()->admin()->create(['name' => 'Jane Cooper', 'email' => 'jane@example.com']);
    $this->priya = User::factory()->create(['name' => 'Priya Shah', 'email' => 'priya@example.com']);
    $this->actingAs($this->jane);
});

it('saves the list of a team that has made no automation', function (): void {
    Repository::factory()->create(['slug' => 'acme/app', 'is_active' => true]);

    SavedPage::matches('automations/empty', $this->get(route('automations.index')));
});

it('saves the list with what needs the person, a setup run and custom and built-in rows', function (): void {
    Repository::factory()->create(['slug' => 'acme/app', 'is_active' => true]);
    Repository::factory()->create(['slug' => 'acme/api', 'is_active' => true]);
    $upgrades = Automation::factory()->active()->time()->create(['name' => 'Dependency upgrades', 'created_by_user_id' => $this->jane->id, 'is_private' => false, 'repository' => 'acme/app', 'repositories' => ['acme/app'], 'schedule' => ['every' => 'week', 'at' => '07:00', 'daysOfWeek' => [2]]]);
    $thread = Thread::factory()->create(['owner_user_id' => $this->jane->id, 'created_by_user_id' => $this->jane->id, 'title' => 'Laravel 14 upgrade']);
    AutomationRun::factory()->create(['automation_id' => $upgrades->id, 'thread_id' => $thread->id, 'state' => AutomationRunState::Running, 'headline' => 'Laravel 14 is out. Upgrade now, or wait for the first point release?', 'asked_at' => now()->subHour(), 'started_at' => now()->subHour(), 'finished_at' => now()->subHour()]);
    $flags = Automation::factory()->active()->time()->create(['name' => 'Stale flags', 'created_by_user_id' => $this->jane->id, 'is_private' => false, 'repository_mode' => 'list', 'repositories' => ['acme/app', 'acme/api']]);
    AutomationDraft::factory()->create(['automation_id' => $flags->id, 'title' => 'Remove the new-billing flag']);
    AutomationDraft::factory()->create(['automation_id' => $flags->id, 'title' => 'Remove the beta-export flag']);
    $ci = Automation::factory()->active()->time()->create(['name' => 'Trim CI run-time', 'created_by_user_id' => $this->jane->id, 'is_private' => false, 'repository' => 'acme/app', 'repositories' => ['acme/app'], 'schedule' => ['every' => 'weekday', 'at' => '06:00']]);
    AutomationSuggestion::factory()->create(['automation_id' => $ci->id, 'why' => 'It hit the limit three days in a row.']);
    AutomationRun::factory()->result()->create(['automation_id' => $ci->id, 'headline' => 'Browser shard 2 got slower', 'started_at' => now()->subHours(3), 'finished_at' => now()->subHours(3)]);
    Automation::factory()->time()->create(['name' => 'Pest migration', 'is_draft' => false, 'is_active' => false, 'paused_reason' => 'Nobody looked at its work for 14 days.', 'created_by_user_id' => $this->jane->id, 'is_private' => false]);
    $failing = Automation::factory()->active()->time()->create(['name' => 'Security advisories', 'created_by_user_id' => $this->jane->id, 'is_private' => false, 'schedule' => ['every' => 'day', 'at' => '06:00']]);
    AutomationRun::factory()->create(['automation_id' => $failing->id, 'state' => AutomationRunState::Failed, 'headline' => 'GitHub answered 502 three times.', 'started_at' => now()->subHours(5), 'finished_at' => now()->subHours(5)]);
    Automation::factory()->active()->event()->create(['name' => 'Learn from closed pull requests', 'created_by_user_id' => $this->jane->id, 'is_private' => false, 'next_run_at' => null]);
    Automation::factory()->active()->call()->create(['name' => 'Release checklist', 'created_by_user_id' => $this->jane->id, 'is_private' => false, 'next_run_at' => null]);
    Automation::factory()->active()->time()->create(['name' => 'Fix flaky tests', 'built_in' => BuiltInAutomation::FlakyTests->value, 'created_by_user_id' => null, 'is_private' => false, 'schedule' => ['every' => 'hour']]);
    Automation::factory()->active()->time()->create(['name' => 'My review list', 'prompt' => 'A private prompt', 'created_by_user_id' => $this->priya->id, 'is_private' => true]);
    app(BuiltInAutomations::class)->switch(BuiltInAutomation::PreviewRepairs, false);
    Thread::factory()->create(['is_automation_setup' => true, 'owner_user_id' => $this->jane->id, 'created_by_user_id' => $this->jane->id, 'current_step' => 'Reading .github/workflows/ci.yml in acme/app']);

    SavedPage::matches('automations/list', $this->get(route('automations.index')));
});

it('saves the list while a setup run waits for a sandbox, and one that could not finish', function (): void {
    Repository::factory()->create(['slug' => 'acme/app', 'is_active' => true]);
    Thread::factory()->create(['is_automation_setup' => true, 'owner_user_id' => $this->jane->id, 'created_by_user_id' => $this->jane->id, 'queued_for_slot_at' => now()]);
    Thread::factory()->create(['is_automation_setup' => true, 'owner_user_id' => $this->jane->id, 'created_by_user_id' => $this->jane->id, 'status' => ThreadStatus::Closed, 'created_at' => now()->subHours(2)]);

    SavedPage::matches('automations/setting-up', $this->get(route('automations.index')));
});

it('saves the list of a team without a repository', function (): void {
    SavedPage::matches('automations/no-repository', $this->get(route('automations.index')));
});

it('saves a thread whose setup run proposed an automation with its reasons', function (): void {
    $thread = Thread::factory()->create(['public_id' => 'thread01', 'created_by_user_id' => $this->jane->id, 'owner_user_id' => $this->jane->id, 'title' => 'Keep an eye on CI', 'repo' => 'acme/app', 'is_automation_setup' => true]);
    Connection::factory()->create(['name' => 'GitHub', 'slug' => 'github', 'is_active' => true, 'tools' => [['name' => 'read_run', 'annotations' => ['readOnlyHint' => true]], ['name' => 'add_label'], ['name' => 'rerun_job']]]);
    Automation::factory()->time()->create([
        'name' => 'Trim CI run-time',
        'prompt' => 'Find the slowest part of CI and make it faster. One idea per thread. Measure before and after, median of 5 runs on main.',
        'is_draft' => true,
        'is_active' => false,
        'thread_id' => $thread->id,
        'created_by_user_id' => $this->jane->id,
        'tell_user_ids' => [$this->jane->id],
        'schedule' => ['every' => 'weekday', 'at' => '06:00'],
        'repository' => 'acme/app',
        'repositories' => ['acme/app'],
        'proposal' => [
            'schedule' => ['value' => null, 'reason' => 'CI config changes a few times a week, so daily is enough.'],
            'repos' => ['value' => ['mode' => 'one', 'slugs' => ['acme/app']], 'reason' => 'Its CI takes 14 minutes. The other repository has a 3 minute CI, not worth it.'],
            'steps' => ['value' => [['step' => 'ci_timing', 'settings' => [], 'reason' => 'Skips the run when nothing got slower and no idea is waiting.']], 'reason' => null],
            'outcomes' => ['value' => [
                ['level' => 'always', 'kind' => 'memory', 'mode' => 'by_itself', 'reason' => null],
                ['level' => 'inside_yak', 'kind' => 'fix_thread', 'mode' => 'draft', 'reason' => 'Ask first until you have seen a few.'],
                ['level' => 'team_tools', 'kind' => 'rerun_ci_job', 'mode' => 'by_itself', 'reason' => 'Needed to measure a change twice.'],
            ], 'reason' => null],
            'write_tools_wanted' => ['value' => [['name' => 'github.rerun_job', 'reason' => 'Re-runs a failed job to measure a change twice.']], 'reason' => null],
            'guardrails' => ['value' => ['threads_per_run' => 1, 'open_at_once' => 2, 'start_mode' => 'draft'], 'reason' => 'One idea at a time, so each result is clear.'],
            'memory' => ['value' => "# Trim CI run-time\n## Baseline\n- Median of the last 30 runs on main: 14m 20s\n- Slowest job: lint, 5m 10s", 'reason' => 'So run 1 does not measure from zero.'],
            'evidence' => ['value' => [['ref' => '.github/workflows/ci.yml', 'line' => 'Lint, static analysis and tests run one after the other.'], ['ref' => 'https://github.com/acme/app/actions', 'line' => 'Median of the last 30 runs on main: 14m 20s.']], 'reason' => null],
        ],
    ]);

    SavedPage::thread('thread/automation-proposed-v2', $thread);
});

it('saves the settings of automations for an admin', function (): void {
    Repository::factory()->create(['slug' => 'acme/app', 'is_active' => true, 'automation_pr_budget' => 5]);
    Repository::factory()->create(['slug' => 'acme/docs', 'is_active' => true, 'automation_pr_budget' => 0]);
    DigestPreference::factory()->create(['user_id' => $this->jane->id, 'send_at' => '08:30', 'channel' => 'slack', 'timezone' => 'Europe/Copenhagen']);

    SavedPage::matches('settings/automations-admin', $this->get(route('settings.automations.show')));
});

it('saves the settings of automations for a member', function (): void {
    $this->actingAs($this->priya);

    SavedPage::matches('settings/automations-member', $this->get(route('settings.automations.show')));
});
