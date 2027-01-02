<?php

use App\Models\Repository;
use App\Models\Thread;
use App\Services\Devices\RepositoryResolver;
use App\Services\Threads\ThreadAccess;
use Tests\Support\ContractFixture;

require_once __DIR__ . '/../../Support/DeviceHelpers.php';

it('answers me with the contract fields', function (): void {
    [$device, $headers] = signedInDevice();

    $response = $this->getJson('/api/cli/v1/me', $headers)->assertOk()->assertJson([
        'device' => ['id' => $device->id, 'name' => $device->name, 'os' => 'darwin', 'arch' => 'arm64', 'last_teleport_thread_id' => null],
        'user' => ['id' => $device->user_id, 'email' => $device->user->email],
        'protocol' => ['current' => 2, 'min' => 1],
        'base_url' => config('app.url'),
    ])->assertJsonStructure(['device' => ['created_at', 'last_seen_at']]);

    ContractFixture::assertMatches('cli', 'me', $response->json(), ['device.id', 'device.name', 'device.created_at', 'device.last_seen_at', 'user.id', 'user.name', 'user.email', 'base_url']);
});

it('names the last teleported thread in me only while the person can see it', function (bool $canSee): void {
    $thread = Thread::factory()->create();
    [, $headers] = signedInDevice(attributes: ['last_teleport_thread_id' => $thread->id]);
    $this->mock(ThreadAccess::class)->shouldReceive('canSee')->andReturn($canSee);

    $this->getJson('/api/cli/v1/me', $headers)->assertOk()->assertJsonPath('device.last_teleport_thread_id', $canSee ? $thread->id : null);
})->with([true, false]);

it('resolves remotes in request order and says which repositories are not on Yak', function (): void {
    Repository::factory()->create(['slug' => 'acme-web', 'github_full_name' => 'Acme/Web', 'default_branch' => 'trunk']);
    [, $headers] = signedInDevice();

    $this->postJson('/api/cli/v1/repos/resolve', ['remotes' => ['https://github.com/nobody/nothing', 'git@github.com:acme/web.git']], $headers)
        ->assertOk()->assertExactJson(['repos' => [
            ['remote' => 'https://github.com/nobody/nothing', 'on_yak' => false, 'repo' => null, 'default_branch' => null, 'clone_url' => null],
            ['remote' => 'git@github.com:acme/web.git', 'on_yak' => true, 'repo' => 'acme-web', 'default_branch' => 'trunk', 'clone_url' => 'https://github.com/Acme/Web.git'],
        ]]);
    $this->postJson('/api/cli/v1/repos/resolve', ['remotes' => array_fill(0, 21, 'https://github.com/o/n')], $headers)
        ->assertStatus(422)->assertJsonPath('error', 'validation_failed');
});

it('maps every form of a GitHub remote, or the slug, and nothing else', function (): void {
    $repository = Repository::factory()->create(['slug' => 'acme/legacy', 'github_full_name' => 'Acme/Web']);
    $resolver = app(RepositoryResolver::class);

    foreach (['https://github.com/acme/web', 'https://github.com/Acme/Web.git', 'https://github.com/acme/web/', 'git@github.com:ACME/web.git', 'ssh://git@github.com/acme/web.git', 'https://github.com/acme/legacy'] as $remote) {
        expect($resolver->resolve($remote)?->id)->toBe($repository->id);
    }

    foreach (['https://gitlab.com/acme/web', 'not a url', 'https://github.com/unknown/repo'] as $remote) {
        expect($resolver->resolve($remote))->toBeNull();
    }
});
