<?php

use App\Jobs\PlaceShellGitHubTokenJob;
use App\Jobs\RefreshGitHubKeysJob;
use App\Models\SshKey;
use App\Models\Thread;
use App\Models\ThreadShare;
use App\Services\Ssh\SandboxShellUser;
use App\Services\Ssh\SandboxSshAddress;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    config()->set('yak.ssh.jump_host', 'ssh.example.test');
    [$this->device, $this->token] = makeDevice();
    $this->user = $this->device->user;
});

function sshLookup(int $threadId)
{
    return test()->getJson("/api/cli/v1/threads/{$threadId}/ssh", cliHeaders(test()->token));
}

it('returns the configured jump host key fingerprints', function () {
    config()->set('yak.ssh.jump_host_key_fingerprints', ['SHA256:abc123']);
    SshKey::factory()->forUser($this->user)->create();
    $thread = Thread::factory()->paused()->create();

    sshLookup($thread->id)->assertOk()->assertJsonPath('host_key_fingerprints', ['SHA256:abc123']);
});

it('answers the contract body for a driver with a key, with their own shell user, and queues their GitHub token', function () {
    Queue::fake([PlaceShellGitHubTokenJob::class]);
    SshKey::factory()->forUser($this->user)->create();
    $thread = Thread::factory()->paused()->create();

    sshLookup($thread->id)->assertOk()->assertExactJson([
        'jump_host' => ['host' => 'ssh.example.test', 'port' => 2222, 'user' => 'yak-jump'],
        'alias' => $thread->name,
        'target' => ['host' => SandboxSshAddress::for($thread), 'port' => 22, 'user' => SandboxShellUser::nameFor($this->user)],
        'host_key_fingerprints' => [],
    ]);
    Queue::assertPushed(PlaceShellGitHubTokenJob::class, fn (PlaceShellGitHubTokenJob $job): bool => $job->threadId === $thread->id && $job->userId === $this->user->id);
});

it('answers 409 no_ssh_key with the settings url', function () {
    $thread = Thread::factory()->paused()->create();

    sshLookup($thread->id)->assertStatus(409)
        ->assertJsonPath('error', 'no_ssh_key')
        ->assertJsonPath('details.settings_url', route('settings.ssh-keys'));
});

it('answers 409 thread_owned_by_device', function () {
    sshLookup(Thread::factory()->paused()->ownedByDevice()->create()->id)
        ->assertStatus(409)->assertJsonPath('error', 'thread_owned_by_device');
});

it('lets a person a private thread is shared with look it up, like a driver, and answers 404 for anyone else', function () {
    $thread = Thread::factory()->paused()->private()->create();
    $stranger = Thread::factory()->paused()->private()->create();
    ThreadShare::factory()->create(['thread_id' => $thread->id, 'user_id' => $this->user->id]);
    SshKey::factory()->forUser($this->user)->create();

    sshLookup($thread->id)->assertOk()->assertJsonPath('target.user', SandboxShellUser::nameFor($this->user));
    sshLookup($stranger->id)->assertNotFound();
});

it('answers 409 sandbox_destroyed with the thread url', function () {
    $thread = Thread::factory()->destroyed()->create();

    sshLookup($thread->id)->assertStatus(409)
        ->assertJsonPath('error', 'sandbox_destroyed')
        ->assertJsonPath('details.thread_url', route('threads.show', $thread));
});

it('answers 409 for a closed thread and a thread without a sandbox', function () {
    sshLookup(Thread::factory()->paused()->closed()->create()->id)->assertStatus(409)->assertJsonPath('error', 'thread_closed');
    sshLookup(Thread::factory()->create()->id)->assertStatus(409)->assertJsonPath('error', 'no_sandbox');
});

it('answers 503 when no jump host is configured', function () {
    config()->set('yak.ssh.jump_host', null);
    SshKey::factory()->forUser($this->user)->create();

    sshLookup(Thread::factory()->paused()->create()->id)->assertStatus(503)->assertJsonPath('error', 'ssh_unavailable');
});

it('hides a private thread from a second user and an admin like a missing one', function () {
    $thread = Thread::factory()->paused()->private()->create();
    $missing = sshLookup(999_999);

    $missing->assertNotFound()->assertJsonPath('error', 'thread_not_found');
    sshLookup($thread->id)->assertNotFound()->assertExactJson($missing->json());

    config(['claude-accounts.admin_user_ids' => [$this->user->id]]);
    sshLookup($thread->id)->assertNotFound()->assertExactJson($missing->json());
});

it('requires a device token', function () {
    $this->getJson('/api/cli/v1/threads/1/ssh', ['X-Yak-Protocol' => '1'])->assertUnauthorized();
});

it('never waits on GitHub for the keys: it queues the refresh and answers from the keys on file', function () {
    Queue::fake();
    Http::preventStrayRequests();
    $thread = Thread::factory()->paused()->create();

    sshLookup($thread->id)->assertStatus(409)->assertJsonPath('error', 'no_ssh_key');
    SshKey::factory()->forUser($this->user)->create();
    sshLookup($thread->id)->assertOk();

    Queue::assertPushed(RefreshGitHubKeysJob::class, fn (RefreshGitHubKeysJob $job): bool => $job->userId === $this->user->id);
});

it('says the keys are still being read while the first GitHub read is queued', function () {
    Queue::fake();
    $this->user->forceFill(['github_id' => 4242])->save();

    sshLookup(Thread::factory()->paused()->create()->id)->assertStatus(409)
        ->assertJsonPath('error', 'no_ssh_key')
        ->assertJsonPath('message', 'Yak is still reading your keys from GitHub. Run yak ssh again in a few seconds.');
});
