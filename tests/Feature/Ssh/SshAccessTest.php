<?php

use App\Enums\ThreadSandboxState;
use App\Models\SshKey;
use App\Models\Thread;
use App\Models\ThreadShare;
use App\Models\User;
use App\Services\Ssh\SandboxShellUser;
use App\Services\Ssh\SandboxSshAddress;
use App\Services\Ssh\SshAccess;
use Illuminate\Support\Facades\DB;

function sshAccessPerson(): User
{
    return SshKey::factory()->create()->user;
}

/** @return list<string> */
function sshAccessLines(User $user): array
{
    return app(SshAccess::class)->authorizedKeyLines($user->sshKeys()->firstOrFail()->fingerprint);
}

it('puts every reachable sandbox on one line for the key of a person', function () {
    $first = Thread::factory()->paused()->create();
    $second = Thread::factory()->stopped()->create();
    Thread::factory()->paused()->closed()->create();
    Thread::factory()->paused()->ownedByDevice()->create();
    Thread::factory()->destroyed()->create();
    Thread::factory()->create();
    $user = sshAccessPerson();

    expect(sshAccessLines($user))->toBe([
        'restrict,port-forwarding,permitopen="' . SandboxSshAddress::for($first) . ':22",permitopen="' . SandboxSshAddress::for($second) . ':22" ' . $user->sshKeys()->value('public_key'),
    ])
        ->and(app(SshAccess::class)->authorizedKeyLines('SHA256:unknown'))->toBe([])
        ->and(SandboxSshAddress::threadFor(SandboxSshAddress::for($second))?->id)->toBe($second->id);
});

it('gives the line for a private thread to the owner and the people it is shared with only, also for its sub-threads', function () {
    $owner = sshAccessPerson();
    $viewer = sshAccessPerson();
    $other = sshAccessPerson();
    $admin = sshAccessPerson();
    config(['claude-accounts.admin_user_ids' => [$admin->id]]);
    $root = Thread::factory()->private($owner)->create();
    $child = Thread::factory()->child($root)->paused()->create();
    ThreadShare::factory()->create(['thread_id' => $root->id, 'user_id' => $viewer->id]);

    expect(sshAccessLines($owner)[0])->toContain('permitopen="' . SandboxSshAddress::for($child) . ':22"')
        ->and(sshAccessLines($viewer)[0])->toContain('permitopen="' . SandboxSshAddress::for($child) . ':22"')
        ->and(sshAccessLines($other))->toBe([])
        ->and(sshAccessLines($admin))->toBe([]);
});

it('caps the sandboxes on one line at 200', function () {
    $user = sshAccessPerson();
    $row = Thread::factory()->paused()->create()->getAttributes();
    unset($row['id']);
    DB::table('threads')->insert(array_map(fn (int $number): array => [...$row, 'public_id' => "cap{$number}"], range(1, 200)));

    expect(substr_count(sshAccessLines($user)[0], 'permitopen='))->toBe(200);
});

it('says why a shell is refused', function (Closure $make, ?string $denial) {
    [$user, $thread] = $make();

    expect(app(SshAccess::class)->denial($user, $thread))->toBe($denial)
        ->and(app(SshAccess::class)->canOpenShell($user, $thread))->toBe($denial === null);
})->with([
    'allowed' => [fn () => [User::factory()->create(), Thread::factory()->paused()->create()], null],
    'starting sandbox' => [fn () => [User::factory()->create(), Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Starting])], null],
    'nobody signed in' => [fn () => [null, Thread::factory()->paused()->create()], 'not_found'],
    'private thread of another' => [fn () => [User::factory()->create(), Thread::factory()->paused()->private()->create()], 'not_found'],
    'closed' => [fn () => [User::factory()->create(), Thread::factory()->paused()->closed()->create()], 'thread_closed'],
    'on a computer' => [fn () => [User::factory()->create(), Thread::factory()->paused()->ownedByDevice()->create()], 'thread_owned_by_device'],
    'destroyed' => [fn () => [User::factory()->create(), Thread::factory()->destroyed()->create()], 'sandbox_destroyed'],
    'no sandbox' => [fn () => [User::factory()->create(), Thread::factory()->create()], 'no_sandbox'],
]);

it('lists the people with keys who may drive a thread', function () {
    $owner = sshAccessPerson();
    $shared = sshAccessPerson();
    $other = sshAccessPerson();
    User::factory()->create();
    $private = Thread::factory()->paused()->private($owner)->create();
    ThreadShare::factory()->create(['thread_id' => $private->id, 'user_id' => $shared->id]);

    expect(app(SshAccess::class)->drivers($private)->pluck('id')->all())->toBe([$owner->id, $shared->id])
        ->and(app(SshAccess::class)->drivers(Thread::factory()->paused()->create())->pluck('id')->all())->toBe([$owner->id, $shared->id, $other->id]);
});

it('tells the CLI of a shared person to connect as their own user, and answers anyone else like a missing thread', function () {
    config()->set('yak.ssh.jump_host', 'ssh.example.test');
    $thread = Thread::factory()->paused()->private()->create();
    $viewer = sshAccessPerson();
    ThreadShare::factory()->create(['thread_id' => $thread->id, 'user_id' => $viewer->id]);
    [, $viewerToken] = makeDevice($viewer);
    [, $otherToken] = makeDevice(sshAccessPerson());

    $this->getJson("/api/cli/v1/threads/{$thread->public_id}/ssh", cliHeaders($viewerToken))
        ->assertOk()
        ->assertJsonPath('target.host', SandboxSshAddress::for($thread))
        ->assertJsonPath('target.user', SandboxShellUser::nameFor($viewer->fresh()));
    $this->getJson("/api/cli/v1/threads/{$thread->public_id}/ssh", cliHeaders($otherToken))->assertNotFound();
    $this->getJson('/api/cli/v1/threads/999999/ssh', cliHeaders($otherToken))->assertNotFound();
});
