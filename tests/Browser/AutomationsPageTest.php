<?php

use App\Models\Automation;
use App\Models\User;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../Helpers/BrowserHelpers.php';

test('a person turns a draft on and then switches it off again', function () {
    Queue::fake();
    $person = User::factory()->create(['name' => 'Jane Cooper']);
    $this->actingAs($person);
    Automation::factory()->time()->create(['name' => 'Weekly report', 'prompt' => 'Read the numbers and tell me what changed.', 'is_private' => true, 'is_draft' => true, 'is_active' => false, 'created_by_user_id' => $person->id, 'tell_user_ids' => [$person->id]]);

    $page = visit(route('automations.index'))
        ->assertSee('Not on yet')
        ->click('[data-testid=draft-turn-on]')
        ->assertMissing('[data-testid=automation-draft]')
        ->assertAttribute('[data-testid=automation-switch]', 'aria-checked', 'true');

    expect(Automation::query()->sole()->is_active)->toBeTrue();

    $page->click('[data-testid=automation-switch]')
        ->assertAttribute('[data-testid=automation-switch]', 'aria-checked', 'false')
        ->assertNoJavaScriptErrors();

    waitUntilQuiet($page);

    expect(Automation::query()->sole()->is_active)->toBeFalse();
});
