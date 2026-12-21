<?php

use App\Enums\AutomationRunState;
use App\Enums\ThreadStatus;
use App\Http\Resources\AutomationRowData;
use App\Models\Automation;
use App\Models\AutomationDraft;
use App\Models\AutomationRun;
use App\Models\AutomationSuggestion;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->person = User::factory()->create();
});

it('sends the lists the page reads, and nothing from the old editing dialog', function () {
    Repository::factory()->create(['slug' => 'acme/app', 'is_active' => true]);
    Automation::factory()->active()->time()->create(['name' => 'Weekly report', 'created_by_user_id' => $this->person->id]);

    $this->actingAs($this->person)->get(route('automations.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('Automations/Index')
            ->has('automations', 1, fn (Assert $row) => $row->where('name', 'Weekly report')->where('builtIn', null)->where('repositoryMode', 'one')->where('repositories', [])->has('runs')->etc())
            ->has('builtIns', 5)
            ->where('needsYou', [])
            ->where('settingUp', [])
            ->where('hasRepositories', true)
            ->where('callUrl', null)
            ->missing('picker')
            ->missing('connections'));
});

it('lists a built-in job once, from its automation when it has one', function () {
    Automation::factory()->active()->time()->create(['name' => 'Fix flaky tests', 'built_in' => 'flaky-test']);

    $this->actingAs($this->person)->get(route('automations.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->has('automations', 0)
            ->has('builtInRows', 1, fn (Assert $row) => $row->where('builtIn', 'flaky-test')->etc())
            ->has('builtIns', 4)
            ->where('builtIns', fn ($rows): bool => ! collect($rows)->contains('id', 'flaky-test')));
});

it('says in words what an event automation waits for', function (array $event, string $text) {
    $automation = Automation::factory()->event()->make(['event_trigger' => $event]);

    expect(AutomationRowData::triggerText($automation))->toBe($text);
})->with([
    'one event, each time' => [['kinds' => ['pull_request.merged'], 'batch' => 'each'], 'When a pull request was merged'],
    'one event, collected daily' => [['kinds' => ['pull_request.merged'], 'batch' => 'day'], 'When a pull request was merged, once a day'],
    'two events, collected hourly' => [['kinds' => ['release.published', 'ci.failed_default_branch'], 'batch' => 'hour'], 'When a release was published or CI failed on the default branch, once an hour'],
    'several events' => [['kinds' => ['issue.opened', 'issue.labeled', 'release.published'], 'batch' => 'each'], 'When an issue was opened or 2 other events happen'],
    'no event it knows' => [['kinds' => ['made.up'], 'batch' => 'each'], 'When something happens'],
]);

it('puts what waits for the person in the needs-you group', function () {
    $asking = Automation::factory()->active()->time()->create(['name' => 'Dependency upgrades', 'created_by_user_id' => $this->person->id]);
    $thread = Thread::factory()->create(['owner_user_id' => $this->person->id, 'created_by_user_id' => $this->person->id]);
    AutomationRun::factory()->create(['automation_id' => $asking->id, 'thread_id' => $thread->id, 'state' => AutomationRunState::Quiet, 'headline' => 'Laravel 14 is out. Upgrade now, or wait?', 'asked_at' => now()]);
    $drafting = Automation::factory()->active()->time()->create(['name' => 'Stale flags', 'created_by_user_id' => $this->person->id]);
    AutomationDraft::factory()->count(2)->create(['automation_id' => $drafting->id]);
    AutomationDraft::factory()->started()->create(['automation_id' => $drafting->id]);
    $suggesting = Automation::factory()->active()->time()->create(['name' => 'Trim CI', 'created_by_user_id' => $this->person->id]);
    AutomationSuggestion::factory()->create(['automation_id' => $suggesting->id, 'why' => 'It hit the limit three days in a row.']);
    Automation::factory()->time()->create(['name' => 'Paused one', 'is_draft' => false, 'is_active' => false, 'paused_reason' => 'Nobody looked at its work for 14 days.', 'created_by_user_id' => $this->person->id]);

    $this->actingAs($this->person)->get(route('automations.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->has('needsYou', 4)
            ->where('needsYou.0.kind', 'question')
            ->where('needsYou.0.automationName', 'Dependency upgrades')
            ->where('needsYou.0.text', 'Laravel 14 is out. Upgrade now, or wait?')
            ->where('needsYou.0.threadId', $thread->public_id)
            ->where('needsYou.1.kind', 'drafts')
            ->where('needsYou.1.count', 2)
            ->where('needsYou.2.kind', 'suggestions')
            ->where('needsYou.2.text', 'suggests a change: It hit the limit three days in a row.')
            ->where('needsYou.3.kind', 'paused')
            ->where('needsYou.3.text', 'Nobody looked at its work for 14 days.'));
});

it('keeps what waits on a private automation of somebody else out of the group', function () {
    $admin = User::factory()->admin()->create();
    $theirs = Automation::factory()->active()->time()->create(['name' => 'Theirs', 'is_private' => true, 'created_by_user_id' => $this->person->id]);
    AutomationDraft::factory()->create(['automation_id' => $theirs->id]);

    $this->actingAs($admin)->get(route('automations.index'))
        ->assertInertia(fn (Assert $page) => $page->has('automations', 1, fn (Assert $row) => $row->where('isNameOnly', true)->etc())->where('needsYou', []));
});

it('shows a setup run until it has drawn an automation', function () {
    $drawing = Thread::factory()->create(['is_automation_setup' => true, 'owner_user_id' => $this->person->id, 'created_by_user_id' => $this->person->id, 'current_step' => 'Reading .github/workflows']);
    $waiting = Thread::factory()->create(['is_automation_setup' => true, 'owner_user_id' => $this->person->id, 'created_by_user_id' => $this->person->id, 'queued_for_slot_at' => now()]);
    $failed = Thread::factory()->create(['is_automation_setup' => true, 'owner_user_id' => $this->person->id, 'created_by_user_id' => $this->person->id, 'status' => ThreadStatus::Closed]);
    $drawn = Thread::factory()->create(['is_automation_setup' => true, 'owner_user_id' => $this->person->id, 'created_by_user_id' => $this->person->id]);
    Automation::factory()->create(['thread_id' => $drawn->id, 'created_by_user_id' => $this->person->id]);
    Thread::factory()->create(['is_automation_setup' => true, 'owner_user_id' => User::factory()->create()->id]);

    $this->actingAs($this->person)->get(route('automations.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->has('settingUp', 3)
            ->where('settingUp.0.threadId', $failed->public_id)
            ->where('settingUp.0.state', 'failed')
            ->where('settingUp.1.state', 'waiting')
            ->where('settingUp.1.threadId', $waiting->public_id)
            ->where('settingUp.2.state', 'drawing')
            ->where('settingUp.2.step', 'Reading .github/workflows')
            ->where('settingUp.2.threadId', $drawing->public_id));
});

it('makes no outside call to draw the page', function () {
    Http::preventStrayRequests();
    Process::preventStrayProcesses();

    $this->actingAs($this->person)->get(route('automations.index'))->assertOk();
});

it('keeps the drafts and suggestions of a run in a private thread out of the needs-you group of people who may not open it', function () {
    $owner = User::factory()->create();
    $team = Automation::factory()->active()->time()->create(['name' => 'Team watch', 'created_by_user_id' => $owner->id]);
    $privateThread = Thread::factory()->private($owner)->create();
    $run = AutomationRun::factory()->create(['automation_id' => $team->id, 'thread_id' => $privateThread->id, 'state' => AutomationRunState::Result]);
    AutomationDraft::factory()->create(['automation_id' => $team->id, 'automation_run_id' => $run->id, 'title' => 'Rotate the leaked key']);
    AutomationSuggestion::factory()->create(['automation_id' => $team->id, 'automation_run_id' => $run->id, 'why' => 'The logs held a secret.']);

    $this->actingAs($this->person)->get(route('automations.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('needsYou', fn ($items) => collect($items)->pluck('text')->implode('|') === 'drafted a thread for you to start: A draft from a private thread|suggests a change, from a private thread you cannot open'));
});
