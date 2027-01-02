<?php

use App\Enums\RepositoryPermission;
use App\Models\Repository;
use App\Models\SshKey;
use App\Models\Thread;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;

require_once __DIR__ . '/../../Support/DeviceHelpers.php';

it('shows a device nothing of a thread in a repository its person cannot open on GitHub', function (bool $canOpen): void {
    $this->withoutVite();
    askGitHubWhoOpensRepositories();
    Http::fake(['api.github.com/user/*' => Http::response([], 404)]);
    config(['yak.ssh.jump_host' => 'ssh.example.test']);
    $repository = Repository::factory()->create(['slug' => 'acme-web', 'github_full_name' => 'acme/web']);
    $thread = Thread::factory()->paused()->create(['repo' => $repository->slug, 'title' => 'Team thread']);
    [$device, $headers] = signedInDevice(attributes: ['last_teleport_thread_id' => $thread->id, 'last_teleport_at' => now()]);
    SshKey::factory()->forUser($device->user)->create();
    Thread::factory()->ownedByDevice($device->id)->create(['repo' => $repository->slug, 'title' => 'On the computer']);

    if ($canOpen) {
        letOpen($repository, RepositoryPermission::Write, $device->user);
    }

    $this->getJson('/api/cli/v1/me', $headers)->assertOk()->assertJsonPath('device.last_teleport_thread_id', $canOpen ? $thread->id : null);
    $this->postJson('/api/cli/v1/repos/resolve', ['remotes' => ['https://github.com/acme/web']], $headers)->assertOk()->assertJsonPath('repos.0.on_yak', $canOpen);
    $this->getJson("/api/cli/v1/threads/{$thread->id}/ssh", $headers)->assertStatus($canOpen ? 200 : 404);
    $this->actingAs($device->user->fresh())->get(route('settings.devices'))
        ->assertInertia(fn (AssertableInertia $page) => $page->loadDeferredProps(fn (AssertableInertia $loaded) => $canOpen
            ? $loaded->where('devices.0.last_teleport.title', 'Team thread')->where('devices.0.owned_threads.0.title', 'On the computer')->where('devices.0.hidden_thread_count', 0)
            : $loaded->where('devices.0.last_teleport', null)->where('devices.0.owned_threads', [])->where('devices.0.hidden_thread_count', 1)));
})->with([true, false]);
