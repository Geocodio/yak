<?php

use App\Models\User;

test('the old MCP servers address opens the connections page', function () {
    $this->actingAs(User::factory()->create());

    $page = visit(route('mcp'));

    $page->assertNoJavaScriptErrors();
    $page->assertPathIs('/settings/connections');
    $page->assertSee('Connections');
});
