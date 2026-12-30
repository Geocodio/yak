<?php

use App\Enums\DeviceKind;
use App\Enums\RepositoryPermission;
use App\Models\Device;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadShare;
use App\Models\User;
use App\Services\Threads\ThreadParticipants;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    config([
        'broadcasting.default' => 'reverb',
        'broadcasting.connections.reverb.key' => 'test-key',
        'broadcasting.connections.reverb.secret' => 'test-secret',
        'broadcasting.connections.reverb.app_id' => 'test-app',
    ]);
    Broadcast::purge();
    require base_path('routes/channels.php');
});

function subscribeToChannel(string $channel): TestResponse
{
    return test()->postJson('/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => $channel]);
}

dataset('thread channels', ['private-thread.', 'presence-thread-presence.', 'presence-thread-viewing.']);

it('keeps a private thread and its sub-threads to the owner and the people it is shared with', function (string $prefix) {
    [$owner, $recipient, $stranger] = User::factory()->count(3)->create();
    $thread = Thread::factory()->private($owner)->create();
    $child = Thread::factory()->create(['root_thread_id' => $thread->id]);
    ThreadShare::factory()->create(['thread_id' => $thread->id, 'user_id' => $recipient->id]);

    $this->actingAs($stranger);
    subscribeToChannel($prefix . $thread->public_id)->assertForbidden();

    foreach ([$thread, $child] as $seen) {
        $this->actingAs($owner);
        subscribeToChannel($prefix . $seen->public_id)->assertOk();
        $this->actingAs($recipient);
        subscribeToChannel($prefix . $seen->public_id)->assertOk();
        $this->actingAs($stranger);
        subscribeToChannel($prefix . $seen->public_id)->assertForbidden();
    }

    subscribeToChannel($prefix . 'zzzzzzzz')->assertForbidden();
})->with('thread channels');

it('opens a team thread to a teammate only while they can open its repository', function (string $prefix) {
    askGitHubWhoOpensRepositories();
    $repository = Repository::factory()->create(['slug' => 'acme/app']);
    [$reader, $outsider] = User::factory()->count(2)->create();
    letOpen($repository, RepositoryPermission::Read, $reader);
    $thread = Thread::factory()->create(['repo' => 'acme/app']);

    $this->actingAs($reader);
    subscribeToChannel($prefix . $thread->public_id)->assertOk();
    $this->actingAs($outsider);
    subscribeToChannel($prefix . $thread->public_id)->assertForbidden();
})->with('thread channels');

it('shares the person reference and colour on the presence channel and only the id on the viewing channel', function () {
    [$starter, $user] = User::factory()->count(2)->create();
    $thread = Thread::factory()->create();
    $this->actingAs($user);

    DB::enableQueryLog();
    $alone = subscribeToChannel('presence-thread-presence.' . $thread->public_id)->assertOk();
    $participantQueries = collect(DB::getQueryLog())->filter(fn (array $query): bool => str_contains($query['query'], 'thread_participants'));
    DB::disableQueryLog();

    expect($participantQueries)->toBeEmpty()
        ->and(json_decode($alone->json('channel_data'), true)['user_info'])->toBe([
            'id' => $user->id,
            'name' => $user->name,
            'firstName' => explode(' ', trim($user->name))[0],
            'initials' => $user->initials(),
            'avatarUrl' => $user->avatar_url,
            'colour' => null,
        ])
        ->and($alone->getContent())->not->toContain($user->email);

    app(ThreadParticipants::class)->record($thread, $starter);
    app(ThreadParticipants::class)->record($thread, $user);
    $shared = subscribeToChannel('presence-thread-presence.' . $thread->public_id)->assertOk();
    $viewing = subscribeToChannel('presence-thread-viewing.' . $thread->public_id)->assertOk();

    expect(json_decode($shared->json('channel_data'), true)['user_info']['colour'])->toBe(2)
        ->and(json_decode($viewing->json('channel_data'), true)['user_info'])->toBe(['id' => $user->id])
        ->and($viewing->getContent())->not->toContain($user->email)
        ->and($viewing->getContent())->not->toContain($user->name);
});

it('authorises presence in the same number of queries however many people took part', function () {
    $people = User::factory()->count(5)->create();
    $this->actingAs(User::factory()->create());

    $queriesFor = function (int $count) use ($people): int {
        $thread = Thread::factory()->create();
        $people->take($count)->each(fn (User $person) => app(ThreadParticipants::class)->record($thread, $person));

        DB::flushQueryLog();
        DB::enableQueryLog();
        subscribeToChannel('presence-thread-presence.' . $thread->public_id)->assertOk();

        return count(DB::getQueryLog());
    };

    expect($queriesFor(5))->toBe($queriesFor(2));
});

it('gives a person only their own channel', function () {
    [$user, $other] = User::factory()->count(2)->create();
    $this->actingAs($user);

    subscribeToChannel('private-user.' . $user->id)->assertOk();
    subscribeToChannel('private-user.' . $other->id)->assertForbidden();
});

it('gives a repository channel to whoever can open the repository', function () {
    askGitHubWhoOpensRepositories();
    $repository = Repository::factory()->create();
    [$reader, $outsider] = User::factory()->count(2)->create();
    letOpen($repository, RepositoryPermission::Read, $reader);

    $this->actingAs($reader);
    subscribeToChannel('private-repository.' . $repository->id)->assertOk();
    subscribeToChannel('private-repository.' . ($repository->id + 1000))->assertForbidden();
    subscribeToChannel('private-repository.' . $repository->id . 'x')->assertForbidden();
    $this->actingAs($outsider);
    subscribeToChannel('private-repository.' . $repository->id)->assertForbidden();
});

it('refuses a guest every channel', function () {
    $thread = Thread::factory()->create();

    foreach (['private-thread.' . $thread->public_id, 'presence-thread-presence.' . $thread->public_id, 'private-user.1', 'private-repository.1'] as $channel) {
        subscribeToChannel($channel)->assertUnauthorized();
    }
});

/*
 * The middleware and the controller of the app API stop most of these before the channel is asked, so the rule of the
 * channel is asked directly.
 */
it('opens a desktop channel only to that Mac of that person while it is not revoked', function (array $device, bool $isOwnUser, bool $isOwnId, bool $isOpen) {
    [$user, $other] = User::factory()->count(2)->create();
    $signedIn = Device::factory()->create(['user_id' => $user->id, ...$device]);
    request()->attributes->set('device', $signedIn);
    $rule = Broadcast::driver()->getChannels()['desktop.{deviceId}'];

    expect($rule($isOwnUser ? $user : $other, (string) ($isOwnId ? $signedIn->id : $signedIn->id + 1)))->toBe($isOpen);
})->with([
    'its own Mac' => [['kind' => DeviceKind::Mac], true, true, true],
    'a phone' => [['kind' => DeviceKind::Phone], true, true, false],
    'a revoked Mac' => [['kind' => DeviceKind::Mac, 'revoked_at' => '2026-01-01 00:00:00'], true, true, false],
    'another person' => [['kind' => DeviceKind::Mac], false, true, false],
    'another device id' => [['kind' => DeviceKind::Mac], true, false, false],
]);

it('refuses the desktop channel to a browser session', function () {
    $user = User::factory()->create();
    $mac = Device::factory()->mac()->create(['user_id' => $user->id]);
    $this->actingAs($user);

    subscribeToChannel('private-desktop.' . $mac->id)->assertForbidden();
});
