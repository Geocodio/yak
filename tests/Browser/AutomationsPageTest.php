<?php

use App\Models\Automation;
use App\Models\Thread;
use App\Models\User;
use Illuminate\Support\Facades\Queue;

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

    $page->click('[data-testid=automation-row] button[aria-expanded]');
    $page->click('[data-testid=automation-change]');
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

    $page->refresh();
    $page->wait(1)->assertSeeIn('[data-testid=thread-automation-on]', 'Weekly report is on.')->assertNoJavaScriptErrors();
});
