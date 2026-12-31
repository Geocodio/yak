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
    Queue::fake([PlaceShellGitHubTokenJob::class, RefreshGitHubKeysJob::class]);
});

function sshLookup(int $threadId)
{
    return test()->getJson("/api/cli/v1/threads/{$threadId}/ssh", cliHeaders(test()->token));
}

it('answers the contract body with the person\'s own shell user, and queues their GitHub token', function (): void {
    SshKey::factory()->forUser($this->user)->create();
    $thread = Thread::factory()->paused()->create();
    $body = [
        'jump_host' => ['host' => 'ssh.example.test', 'port' => 2222, 'user' => 'yak-jump'],
        'alias' => $thread->name,
        'target' => ['host' => SandboxSshAddress::for($thread), 'port' => 22, 'user' => SandboxShellUser::nameFor($this->user)],
        'host_key_fingerprints' => [],
    ];

    sshLookup($thread->id)->assertOk()->assertExactJson($body);
    Queue::assertPushed(PlaceShellGitHubTokenJob::class, fn (PlaceShellGitHubTokenJob $job): bool => $job->threadId === $thread->id && $job->userId === $this->user->id);

    config()->set('yak.ssh.jump_host_key_fingerprints', ['SHA256:abc123']);
    sshLookup($thread->id)->assertOk()->assertJsonPath('host_key_fingerprints', ['SHA256:abc123']);

    config()->set('yak.ssh.jump_host', null);
    sshLookup($thread->id)->assertStatus(503)->assertJsonPath('error', 'ssh_unavailable');
});

it('asks for a key without waiting on GitHub, and says when the keys are still being read', function (): void {
    Http::preventStrayRequests();
    $thread = Thread::factory()->paused()->create();

    sshLookup($thread->id)->assertStatus(409)
        ->assertJsonPath('error', 'no_ssh_key')
        ->assertJsonPath('message', 'Add an SSH key to your Yak account first.')
        ->assertJsonPath('details.settings_url', route('settings.ssh-keys'));
    Queue::assertPushed(RefreshGitHubKeysJob::class, fn (RefreshGitHubKeysJob $job): bool => $job->userId === $this->user->id);
    Queue::assertNotPushed(PlaceShellGitHubTokenJob::class);

    $this->user->forceFill(['github_id' => 4242])->save();
    sshLookup($thread->id)->assertStatus(409)->assertJsonPath('message', 'Yak is still reading your keys from GitHub. Run yak ssh again in a few seconds.');
});

it('refuses a thread that has no shell to give', function (): void {
    $destroyed = Thread::factory()->destroyed()->create();

    sshLookup(Thread::factory()->paused()->ownedByDevice()->create()->id)->assertStatus(409)->assertJsonPath('error', 'thread_owned_by_device');
    sshLookup($destroyed->id)->assertStatus(409)->assertJsonPath('error', 'sandbox_destroyed')->assertJsonPath('details.thread_url', route('threads.show', $destroyed));
    sshLookup(Thread::factory()->paused()->closed()->create()->id)->assertStatus(409)->assertJsonPath('error', 'thread_closed');
    sshLookup(Thread::factory()->create()->id)->assertStatus(409)->assertJsonPath('error', 'no_sandbox');
    Queue::assertNotPushed(PlaceShellGitHubTokenJob::class);
});

it('shows a private thread to a person it is shared with, and hides it from others and admins like a missing one', function (): void {
    $shared = Thread::factory()->paused()->private()->create();
    $hidden = Thread::factory()->paused()->private()->create();
    ThreadShare::factory()->create(['thread_id' => $shared->id, 'user_id' => $this->user->id]);
    SshKey::factory()->forUser($this->user)->create();

    sshLookup($shared->id)->assertOk()->assertJsonPath('target.user', SandboxShellUser::nameFor($this->user));
    $missing = sshLookup(999_999)->assertNotFound()->assertJsonPath('error', 'thread_not_found');
    sshLookup($hidden->id)->assertNotFound()->assertExactJson($missing->json());

    config(['claude-accounts.admin_user_ids' => [$this->user->id]]);
    sshLookup($hidden->id)->assertNotFound()->assertExactJson($missing->json());
});

it('requires a device token', function (): void {
    $this->getJson('/api/cli/v1/threads/1/ssh', ['X-Yak-Protocol' => '1'])->assertUnauthorized();
});
