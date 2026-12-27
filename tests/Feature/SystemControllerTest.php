<?php

use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

it('leads the old system pages to the servers page', function (string $path) {
    $this->actingAs(User::factory()->create())
        ->get($path)
        ->assertRedirect(route('servers.index'));
})->with(['/system', '/system/p/system', '/system/p/hosts']);

it('serves the package pages under the system section', function (string $path) {
    $this->actingAs(User::factory()->create())
        ->get('/system/' . $path)
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('System/Index')->where('path', $path));
})->with(['p/dashboard', 'p/queues', 'explore/traces', 'entity/route', 'traces/4bf92f3577b34da6a3ce929d0e0e4736', 'errors/abc123']);

it('refuses paths the package does not serve', function () {
    $this->actingAs(User::factory()->create())
        ->get('/system/settings/anything')
        ->assertNotFound();
});

it('redirects guests away from the system section', function () {
    $this->get(route('servers.index'))->assertRedirect(route('login'));
});

it('lets signed-in users read the telemetry api', function () {
    $this->actingAs(User::factory()->create())
        ->get('/telemetry-ui/api/v2/bootstrap')
        ->assertOk();
});

it('blocks guests from the telemetry api', function () {
    $this->get('/telemetry-ui/api/v2/bootstrap')->assertForbidden();
});

it('replaces the package system and hosts pages with the servers page', function () {
    $this->actingAs(User::factory()->create());

    $this->getJson('/telemetry-ui/api/v2/pages/system')->assertNotFound();
    $this->getJson('/telemetry-ui/api/v2/pages/hosts')->assertNotFound();

    expect($this->getJson('/telemetry-ui/api/v2/pages/servers')->assertOk()->json('panels.*.id'))
        ->toContain('system-memory', 'system-filesystem', 'system-network', 'main-server-log', 'yak-app-disk');
});

it('refuses ids that could steer the package api elsewhere', function (string $path) {
    $this->actingAs(User::factory()->create())
        ->get('/system/' . $path)
        ->assertNotFound();
})->with([
    'traversal in a trace id' => 'traces/..%2F..%2Fpanels%2Fsystem-cpu',
    'dot segment' => 'traces/..',
    'extra segment' => 'p/system/extra',
    'query characters' => 'errors/abc%3Fx%3D1',
    'empty id' => 'traces/',
]);
