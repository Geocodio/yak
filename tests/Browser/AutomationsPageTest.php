<?php

use App\Models\Automation;
use App\Models\User;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../Helpers/BrowserHelpers.php';

test('a person turns a draft on and then switches it off again', function () {
    Queue::fake();
    $person = User::factory()->create(['name' => 'Jane Cooper']);
    $this->actingAs($person);
    $automation = Automation::factory()->time()->create(['name' => 'Weekly report', 'prompt' => 'Read the numbers and tell me what changed.', 'is_private' => true, 'is_draft' => true, 'is_active' => false, 'created_by_user_id' => $person->id, 'tell_user_ids' => [$person->id]]);

    $page = visit(route('automations.index'))
        ->assertSeeIn('[data-testid=automation-status]', 'Not on yet')
        ->click('[data-testid=automation-link]')
        ->assertAttribute('[data-testid=automation-switch]', 'aria-checked', 'false')
        ->click('[data-testid=automation-switch]')
        ->assertAttribute('[data-testid=automation-switch]', 'aria-checked', 'true');

    expect($automation->fresh()->is_active)->toBeTrue();

    $page->click('[data-testid=automation-switch]')
        ->assertAttribute('[data-testid=automation-switch]', 'aria-checked', 'false')
        ->assertNoJavaScriptErrors();

    waitUntilQuiet($page);

    expect($automation->fresh()->is_active)->toBeFalse();
});
