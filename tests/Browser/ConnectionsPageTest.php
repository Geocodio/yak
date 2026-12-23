<?php

use App\Models\Connection;
use App\Models\User;

it('lets an admin change the settings of a connection in place', function () {
    $tools = [
        ['name' => 'run_query', 'description' => 'Runs a read-only query.', 'isReadOnly' => true],
        ['name' => 'create_report', 'description' => 'Creates a report.', 'isReadOnly' => false],
    ];
    $connection = Connection::factory()->create(['name' => 'Analytics', 'slug' => 'analytics', 'tools' => $tools, 'allowed_tools' => ['run_query'], 'tools_checked_at' => now()]);
    $this->actingAs(User::factory()->admin()->create());

    $page = visit(route('connections.index'))
        ->click('[data-testid="connection-toggle-analytics"]')
        ->click('[role="switch"][aria-label="Analytics holds sensitive data"]')
        ->assertSee('On')
        ->assertAttribute('[role="switch"][aria-label="Analytics holds sensitive data"]', 'aria-checked', 'true');
    // The switch turns before the server has answered, and takes no click until it has.
    waitUntilPresent($page, '[role="switch"][aria-label="Analytics holds sensitive data"]:not([disabled], [aria-disabled="true"], [data-disabled])');

    waitUntilStored(fn () => expect($connection->refresh()->is_sensitive)->toBeTrue());

    $page->click('button[aria-pressed="false"]:has-text("Create report")')
        ->assertPresent('button[aria-pressed="true"]:has-text("Create report")')
        ->assertNoJavascriptErrors();
    waitUntilPresent($page, 'button[aria-pressed="true"]:not([disabled], [aria-disabled="true"], [data-disabled])');

    waitUntilStored(fn () => expect($connection->refresh()->allowed_tools)->toBe(['run_query', 'create_report']));
});
