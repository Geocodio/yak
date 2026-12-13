<?php

use App\Models\User;

require_once __DIR__ . '/../Helpers/BrowserHelpers.php';

it('saves a notification toggle across a reload', function () {
    $this->actingAs(User::factory()->create());
    $toggle = '[data-testid="event-toggle-turn_finished"]';

    $page = visit(route('settings.notifications'))
        ->assertAttribute($toggle, 'aria-checked', 'true')
        ->click($toggle)
        ->assertAttribute($toggle, 'aria-checked', 'false');

    // The toggle shows the new value before the server has it.
    waitUntilQuiet($page);
    $page->refresh();

    $page->assertAttribute($toggle, 'aria-checked', 'false')->assertNoJavaScriptErrors();
});
