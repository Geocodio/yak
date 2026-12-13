<?php

use App\Models\Automation;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../Helpers/BrowserHelpers.php';

beforeEach(function () {
    Queue::fake();
    $this->person = User::factory()->create(['name' => 'Jane Cooper']);
    $this->actingAs($this->person);
});

test('a person turns a draft on and then switches it off again', function () {
    Automation::factory()->time()->create(['name' => 'Weekly report', 'prompt' => 'Read the numbers and tell me what changed.', 'is_draft' => true, 'is_active' => false, 'created_by_user_id' => $this->person->id, 'tell_user_ids' => [$this->person->id]]);

    $page = visit(route('automations.index'));

    $page->assertNoJavaScriptErrors();
    $page->assertSee('Not on yet');
    $page->click('[data-testid=draft-turn-on]');
    $page->waitForText('Weekly report');
    $page->assertMissing('[data-testid=automation-draft]');
    $page->assertAttribute('[data-testid=automation-switch]', 'aria-checked', 'true');

    $page->click('[data-testid=automation-switch]');
    $page->wait(1);
    $page->assertAttribute('[data-testid=automation-switch]', 'aria-checked', 'false');
    expect(Automation::query()->sole()->is_active)->toBeFalse();
});

test('the edit dialog saves a new name and the history dialog opens', function () {
    Automation::factory()->active()->time()->create(['name' => 'Weekly report', 'created_by_user_id' => $this->person->id]);

    $page = visit(route('automations.index'));

    clickWhenReady($page, '[data-testid=automation-row] button[aria-expanded]');
    clickWhenReady($page, '[data-testid=automation-change]');
    $page->assertPresent('[data-testid=automation-edit]');
    $page->fill('[data-testid=automation-name]', 'Monday report');
    $page->click('[data-testid=automation-save]');
    $page->waitForText('Monday report');
    expect(Automation::query()->sole()->name)->toBe('Monday report');

    $page->click('[data-testid=automation-history]');
    $page->waitForText('Runs of Monday report');
    $page->assertNoJavaScriptErrors();
});

test('the page has no horizontal scroll on a phone', function () {
    Automation::factory()->active()->check()->create(['name' => 'A very long name for an automation that watches a number and tells the whole team', 'created_by_user_id' => $this->person->id]);

    $page = visit(route('automations.index'))->resize(390, 844);

    $page->assertScript('document.documentElement.scrollWidth <= window.innerWidth', true);
});

test('a thread turns on the automation it proposed and still says so after a reload', function () {
    $thread = Thread::factory()->create(['created_by_user_id' => $this->person->id, 'owner_user_id' => $this->person->id]);
    Automation::factory()->time()->create(['name' => 'Weekly report', 'is_draft' => true, 'is_active' => false, 'thread_id' => $thread->id, 'created_by_user_id' => $this->person->id, 'tell_user_ids' => [$this->person->id]]);

    $page = visit(route('threads.show', $thread));

    $page->assertSeeIn('[data-testid=thread-automation-card]', 'Not on yet')
        ->click('[data-testid=thread-automation-turn-on]')
        ->wait(1)
        ->assertMissing('[data-testid=thread-automation-card]')
        ->assertSeeIn('[data-testid=thread-automation-on]', 'Weekly report is on.');
    expect(Automation::query()->sole()->is_active)->toBeTrue();

    reloadUntilPresent($page, '[data-testid=thread-automation-on]')
        ->assertSeeIn('[data-testid=thread-automation-on]', 'Weekly report is on.')->assertNoJavaScriptErrors();
});

test('an admin sees only the name of an automation on a personal account and can turn it off and delete it', function () {
    $this->actingAs(User::factory()->admin()->create(['name' => 'Sam Lee']));
    $account = ClaudeAccount::factory()->create(['owner_user_id' => $this->person->id]);
    $automation = Automation::factory()->active()->time()->create(['name' => 'My review list', 'prompt' => 'A private prompt', 'created_by_user_id' => $this->person->id, 'claude_account_id' => $account->id]);

    $page = visit(route('automations.index'));

    $page->waitForText('My review list');
    $page->assertSee('Only Jane Cooper sees what it does.')->assertDontSee('A private prompt')->assertMissing('[data-testid=automation-row]')->assertMissing('[data-testid=automation-try]');
    $page->click('[data-testid=automation-switch]');
    $page->wait(1);
    $page->assertAttribute('[data-testid=automation-switch]', 'aria-checked', 'false')->assertAttribute('[data-testid=automation-switch]', 'title', 'Only Jane Cooper can turn it on');
    expect($automation->refresh()->is_active)->toBeFalse();

    $page->click('[data-testid=name-only-delete]')->click('[role="alertdialog"] button:has-text("Delete")')->wait(1)->assertMissing('[data-testid=automation-name-only]')->assertNoJavaScriptErrors();
    expect(Automation::query()->count())->toBe(0);
});

test('a draft that changed behind the open page is shown again instead of turned on', function () {
    $draft = Automation::factory()->time()->create(['name' => 'Old reports', 'prompt' => 'List the old reports.', 'is_draft' => true, 'is_active' => false, 'created_by_user_id' => $this->person->id, 'tell_user_ids' => [$this->person->id]]);

    $page = visit(route('automations.index'));
    $page->waitForText('List the old reports.');
    $draft->update(['prompt' => 'Delete the old reports.']);
    $page->click('[data-testid=draft-turn-on]');

    $page->waitForText('This draft changed. Look at it again.');
    $page->waitForText('Delete the old reports.');
    expect($draft->refresh()->is_active)->toBeFalse();
    $page->assertNoJavaScriptErrors();
});

test('Try it now says what happened, each time', function () {
    $repository = Repository::factory()->create(['slug' => 'acme/app']);
    Automation::factory()->active()->time()->create(['name' => 'Weekly report', 'repository' => $repository->slug, 'created_by_user_id' => $this->person->id, 'claude_account_id' => ClaudeAccount::factory()->system()->create()->id]);

    $page = clickWhenReady(visit(route('automations.index')), '[data-testid=automation-row] button[aria-expanded]')->click('[data-testid=automation-try]');
    $page->waitForText('It started a run.');
    $page->assertSee('Open the thread')->wait(1)->click('[data-testid=automation-try]');
    $page->waitForText('The last run is still working.');
    $page->click('[data-testid=automation-history]');
    waitUntilPresent($page, '[data-testid=automation-runs] li');
    $page->assertSeeIn('[data-testid=automation-runs]', 'The last run is still working.')->assertNoJavaScriptErrors();
});
