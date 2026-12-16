<?php

use App\Models\Thread;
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

function authorizeChannel(User $user, string $channel): TestResponse
{
    return test()->actingAs($user)->postJson('/broadcasting/auth', [
        'socket_id' => '1234.5678',
        'channel_name' => $channel,
    ]);
}

it('lets only the owner onto the channels of a private thread', function (string $channelPrefix) {
    $owner = User::factory()->create();
    $thread = Thread::factory()->private($owner)->create();

    authorizeChannel($owner, $channelPrefix . $thread->public_id)->assertOk();
    authorizeChannel(User::factory()->create(), $channelPrefix . $thread->public_id)->assertForbidden();
})->with(['private-thread.', 'presence-thread-presence.', 'presence-thread-viewing.']);

it('answers a missing thread like a hidden one', function (string $channelPrefix) {
    authorizeChannel(User::factory()->create(), $channelPrefix . 'zzzzzzzz')->assertForbidden();
})->with(['private-thread.', 'presence-thread-presence.', 'presence-thread-viewing.']);

it('opens a team thread to any signed-in user', function (string $channelPrefix) {
    $thread = Thread::factory()->create();

    authorizeChannel(User::factory()->create(), $channelPrefix . $thread->public_id)->assertOk();
})->with(['private-thread.', 'presence-thread-presence.', 'presence-thread-viewing.']);

it('shares the person reference and no email in the presence payload', function () {
    $user = User::factory()->create();
    $thread = Thread::factory()->create();

    $response = authorizeChannel($user, 'presence-thread-presence.' . $thread->public_id)->assertOk();
    $channelData = json_decode($response->json('channel_data'), true);

    expect($channelData['user_info'])->toBe([
        'id' => $user->id,
        'name' => $user->name,
        'firstName' => explode(' ', trim($user->name))[0],
        'initials' => $user->initials(),
        'avatarUrl' => $user->avatar_url,
        'colour' => null,
    ])->and($response->getContent())->not->toContain($user->email);
});

it('gives a participant their colour in the presence payload', function () {
    $starter = User::factory()->create();
    $user = User::factory()->create();
    $thread = Thread::factory()->create();
    app(ThreadParticipants::class)->record($thread, $starter);
    app(ThreadParticipants::class)->record($thread, $user);

    $response = authorizeChannel($user, 'presence-thread-presence.' . $thread->public_id)->assertOk();

    expect(json_decode($response->json('channel_data'), true)['user_info']['colour'])->toBe(2);
});

it('reads no participant row for a thread without shared work', function () {
    $thread = Thread::factory()->create();
    $user = User::factory()->create();

    DB::enableQueryLog();
    authorizeChannel($user, 'presence-thread-presence.' . $thread->public_id)->assertOk();
    $queries = collect(DB::getQueryLog())->pluck('query')->filter(fn (string $query) => str_contains($query, 'thread_participants'));

    expect($queries)->toBeEmpty();
});

it('authorises in a fixed number of queries however many people took part', function () {
    $countFor = function (int $people): int {
        $thread = Thread::factory()->create();
        foreach (User::factory()->count($people)->create() as $person) {
            app(ThreadParticipants::class)->record($thread, $person);
        }
        $ninth = User::factory()->create();

        DB::flushQueryLog();
        DB::enableQueryLog();
        authorizeChannel($ninth, 'presence-thread-presence.' . $thread->public_id)->assertOk();

        return count(DB::getQueryLog());
    };

    expect($countFor(8))->toBe($countFor(2));
});

it('shares only the person id on the viewing channel', function () {
    $user = User::factory()->create();
    $thread = Thread::factory()->create();

    $response = authorizeChannel($user, 'presence-thread-viewing.' . $thread->public_id)->assertOk();
    $channelData = json_decode($response->json('channel_data'), true);

    expect($channelData['user_info'])->toBe(['id' => $user->id])
        ->and($response->getContent())->not->toContain($user->email)
        ->and($response->getContent())->not->toContain($user->name);
});
