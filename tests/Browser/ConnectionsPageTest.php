<?php

use App\Enums\ConnectionAccess;
use App\Models\Connection;
use App\Models\User;

function connectionWithTools(array $attributes = []): Connection
{
    $tools = [
        ['name' => 'run_query', 'description' => 'Runs a read-only query.', 'isReadOnly' => true],
        ['name' => 'create_report', 'description' => 'Creates a report.', 'isReadOnly' => false],
    ];

    return Connection::factory()->create($attributes + ['name' => 'Analytics', 'slug' => 'analytics', 'tools' => $tools, 'allowed_tools' => ['run_query'], 'tools_checked_at' => now()]);
}

it('lets an admin change the settings of a connection in place', function () {
    $connection = connectionWithTools();
    $this->actingAs(User::factory()->admin()->create());

    clickWhenReady(visit(route('connections.index')), '[data-testid="connection-toggle-analytics"]')
        ->click('[role="switch"][aria-label="Analytics holds sensitive data"]')
        ->wait(1)
        ->click('button[aria-pressed="false"]:has-text("Create report")')
        ->wait(1)
        ->assertNoJavascriptErrors();

    $connection->refresh();
    expect($connection->is_sensitive)->toBeTrue()->and($connection->allowed_tools)->toBe(['run_query', 'create_report']);
});

it('asks for the people when access changes to chosen people', function () {
    $connection = connectionWithTools();
    $person = User::factory()->create(['name' => 'Priya Shah']);
    $this->actingAs(User::factory()->admin()->create());

    clickWhenReady(visit(route('connections.index')), '[data-testid="connection-toggle-analytics"]')
        ->click('button:has-text("Chosen people")')
        ->wait(1)
        ->assertSee('Who may use Analytics')
        ->click('label:has-text("Priya Shah")')
        ->click('[data-testid="connection-people-save"]')
        ->wait(1)
        ->assertNoJavascriptErrors();

    $connection->refresh();
    expect($connection->access)->toBe(ConnectionAccess::Chosen)->and($connection->users()->pluck('users.id')->all())->toBe([$person->id]);
});

it('shows a member the settings without the controls to change them', function () {
    connectionWithTools();
    $this->actingAs(User::factory()->create());

    clickWhenReady(visit(route('connections.index')), '[data-testid="connection-toggle-analytics"]')
        ->assertSee('Who may use it')
        ->assertMissing('[data-testid="connection-add"]')
        ->assertMissing('[role="switch"]')
        ->assertNoJavascriptErrors();
});
