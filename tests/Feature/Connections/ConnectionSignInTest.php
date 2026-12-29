<?php

use App\Enums\ConnectionAuth;
use App\Models\ActionRun;
use App\Models\Connection;
use App\Models\ConnectionCredential;
use App\Models\Thread;
use App\Models\ThreadConnectionRequest;
use App\Models\User;
use App\Services\Connections\ConnectionOAuth;
use Illuminate\Http\RedirectResponse;
use Laravel\Mcp\Client\Exceptions\OAuthException;
use Laravel\Mcp\Client\OAuth\TokenSet;

require_once __DIR__ . '/../../Support/ConnectionHelpers.php';

beforeEach(function () {
    resolveHostsPublicly();
    $this->person = User::factory()->create(['name' => 'Priya Shah']);
    $this->connection = Connection::factory()->personal()->create(['auth' => ConnectionAuth::Oauth, 'name' => 'Metabase', 'slug' => 'metabase']);
    $this->oauth = Mockery::mock(ConnectionOAuth::class);
    app()->instance(ConnectionOAuth::class, $this->oauth);
    $this->pending = ['connections.sign-in' => ['connection' => $this->connection->id, 'user' => $this->person->id]];
});

it('starts the sign-in, remembers who started it and passes on only a path on this site', function (string $return, ?string $passedOn) {
    $this->oauth->shouldReceive('begin')->once()->with(Mockery::type(Connection::class), $passedOn)->andReturn(new RedirectResponse('https://auth.example.com/authorize?state=s'));

    $this->actingAs($this->person)->get(route('connections.sign-in', ['connection' => $this->connection, 'return' => $return]))
        ->assertRedirect('https://auth.example.com/authorize?state=s')
        ->assertSessionHas('connections.sign-in', $this->pending['connections.sign-in']);
})->with([
    'a local path' => ['/threads/abc12345', '/threads/abc12345'],
    'another host' => ['//evil.example.com', null],
    'a backslash host' => ['/\\evil.example.com', null],
    'a full address' => ['https://evil.example.com', null],
]);

it('refuses a sign-in to a person who may not use the connection, and to a member for a shared account', function () {
    $shared = Connection::factory()->create(['auth' => ConnectionAuth::Oauth]);
    $this->connection->update(['access' => 'chosen']);

    $this->actingAs($this->person)->get(route('connections.sign-in', $this->connection))->assertForbidden();
    $this->actingAs($this->person)->get(route('connections.sign-in', $shared))->assertForbidden();
});

it('stores the sign-in at the callback, closes only the card of the person and reads the tools', function () {
    $thread = Thread::factory()->create();
    $card = fn (User $person) => ThreadConnectionRequest::factory()->create(['thread_id' => $thread->id, 'connection_id' => $this->connection->id, 'user_id' => $person->id]);
    $own = $card($this->person);
    $other = $card(User::factory()->create());
    $this->oauth->shouldReceive('finish')->once()->andReturn(['token' => new TokenSet('access-1111', 'refresh-1111', now()->addHour()->getTimestamp(), clientId: 'client-9', clientSecret: 'secret-9'), 'returnTo' => '/threads/' . $thread->public_id]);
    fakeMcpServer(urls: 'mcp.example.com/*');

    $this->actingAs($this->person)->withSession($this->pending)->get(route('connections.callback'))
        ->assertRedirect('/threads/' . $thread->public_id)->assertSessionHas('success', 'Signed in to Metabase.');

    $credential = $this->connection->credentials()->where('user_id', $this->person->id)->sole();
    expect($credential->secret)->toBe(['access_token' => 'access-1111', 'refresh_token' => 'refresh-1111', 'client_id' => 'client-9', 'client_secret' => 'secret-9'])
        ->and($credential->expires_at->getTimestamp())->toBe(now()->addHour()->getTimestamp())
        ->and([$own->fresh()->state, $other->fresh()->state])->toBe(['done', 'open'])
        ->and($this->connection->fresh()->allowed_tools)->toBe(['read_report'])
        ->and(ActionRun::query()->sole()->kind)->toBe("connection.check:{$this->connection->id}");
});

it('finishes no sign-in that did not start in this session for this person', function () {
    $this->oauth->shouldNotReceive('finish');

    $this->actingAs(User::factory()->create())->withSession($this->pending)->get(route('connections.callback'))
        ->assertRedirect(route('connections.index'))->assertSessionHas('error', 'That sign-in did not start here. Start it again.');
    $this->flushSession();
    $this->actingAs($this->person)->get(route('connections.callback'))->assertRedirect(route('connections.index'))->assertSessionHas('error');

    expect(ConnectionCredential::query()->count())->toBe(0);
});

it('lets the browser finish a sign-in that the Mac app started, for the same person only', function () {
    [$device] = macWithHeaders();
    $person = $device->user;
    $authorization = 'mcp.oauth.' . sha1('resource');
    $this->oauth->shouldReceive('begin')->once()->andReturnUsing(function () use ($authorization) {
        session()->put($authorization, ['state' => 'state-from-mac', 'verifier' => 'verifier-1']);

        return new RedirectResponse('https://auth.example.com/authorize?state=state-from-mac&client_id=c');
    });
    $this->oauth->shouldReceive('finish')->once()->andReturnUsing(function () use ($authorization) {
        expect(session($authorization))->toBe(['state' => 'state-from-mac', 'verifier' => 'verifier-1']);

        return ['token' => new TokenSet('access-2222', null, null), 'returnTo' => null];
    });
    fakeMcpServer(urls: 'mcp.example.com/*');

    $this->actingAs($person)->withSession(['desktop_session' => ['device_id' => $device->id]])->get(route('connections.sign-in', $this->connection))->assertRedirect();
    $this->flushSession();

    $this->actingAs(User::factory()->create())->get(route('connections.callback', ['state' => 'state-from-mac']))->assertSessionHas('error');
    $this->flushSession();
    // The browser still holds an unfinished sign-in of its own; the one of the Mac app takes its place.
    $this->actingAs($person)->withSession(['connections.sign-in' => ['connection' => $this->connection->id, 'user' => $person->id], $authorization => ['state' => 'stale']])
        ->get(route('connections.callback', ['state' => 'state-from-mac']))->assertSessionHas('success');

    expect($this->connection->credentials()->where('user_id', $person->id)->exists())->toBeTrue();
});

it('does not hand a sign-in that the browser started to another session', function () {
    $this->oauth->shouldReceive('begin')->once()->andReturnUsing(function () {
        session()->put('mcp.oauth.' . sha1('resource'), ['state' => 'state-from-browser']);

        return new RedirectResponse('https://auth.example.com/authorize?state=state-from-browser');
    });
    $this->oauth->shouldNotReceive('finish');

    $this->actingAs($this->person)->get(route('connections.sign-in', $this->connection));
    $this->flushSession();

    $this->actingAs($this->person)->get(route('connections.callback', ['state' => 'state-from-browser']))->assertSessionHas('error');
});

it('answers a failed exchange with a sentence and no code', function () {
    $this->oauth->shouldReceive('finish')->andThrow(new OAuthException('Token request to [https://auth.example.com/token?code=SECRETCODE] failed'));

    $this->actingAs($this->person)->withSession($this->pending)->get(route('connections.callback'))
        ->assertRedirect(route('connections.index'))
        ->assertSessionHas('error', 'Metabase did not accept the sign-in: the server did not follow the sign-in steps.');
});

it('signs a person out of their own account only, and no member out of a shared one', function () {
    $mine = ConnectionCredential::factory()->create(['connection_id' => $this->connection->id, 'user_id' => $this->person->id]);
    $other = ConnectionCredential::factory()->create(['connection_id' => $this->connection->id]);

    $this->actingAs($this->person)->delete(route('connections.sign-out', $this->connection))->assertRedirect();
    $this->actingAs($this->person)->delete(route('connections.sign-out', Connection::factory()->create()))->assertForbidden();

    expect(ConnectionCredential::query()->pluck('id')->all())->toBe([$other->id])->not->toContain($mine->id);
});
