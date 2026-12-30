<?php

use App\Enums\ConnectionAuth;
use App\Exceptions\ConnectionNeedsSignIn;
use App\Exceptions\ConnectionRefused;
use App\Models\Connection;
use App\Models\ConnectionCredential;
use App\Models\User;
use App\Services\Connections\ConnectionOAuth;
use App\Services\Connections\ConnectionTokens;
use Laravel\Mcp\Client\Exceptions\OAuthException;
use Laravel\Mcp\Client\OAuth\TokenSet;

beforeEach(function () {
    $this->person = User::factory()->create(['name' => 'Priya Shah']);
    $this->connection = Connection::factory()->personal()->create(['auth' => ConnectionAuth::Oauth, 'name' => 'Metabase']);
    $this->oauth = Mockery::mock(ConnectionOAuth::class);
    app()->instance(ConnectionOAuth::class, $this->oauth);
});

/** @param array<string, mixed> $overrides */
function expiredSignIn(Connection $connection, ?User $person, array $overrides = []): ConnectionCredential
{
    return ConnectionCredential::factory()->create([
        'connection_id' => $connection->id,
        'user_id' => $person?->id,
        'secret' => ['access_token' => 'access-old-1234', 'refresh_token' => 'refresh-old-1234', 'client_id' => 'client-1', 'client_secret' => 'secret-1'],
        'expires_at' => now()->subMinute(),
        ...$overrides,
    ]);
}

it('uses the stored access token while it lives for more than a minute', function (int $seconds, string $expected) {
    expiredSignIn($this->connection, $this->person, ['expires_at' => now()->addSeconds($seconds)]);
    $this->oauth->shouldReceive('refresh')->andReturn(new TokenSet('access-new-5678', null, null));

    expect(app(ConnectionTokens::class)->bearer($this->connection, $this->person))->toBe($expected);
})->with([
    '61 seconds left' => [61, 'access-old-1234'],
    '59 seconds left' => [59, 'access-new-5678'],
]);

it('refreshes an expired token once and stores what came back', function (?string $newRefreshToken, string $storedRefreshToken) {
    $credential = expiredSignIn($this->connection, $this->person);
    $this->oauth->shouldReceive('refresh')->once()->with(Mockery::type(Connection::class), 'refresh-old-1234', 'client-1', 'secret-1')
        ->andReturn(new TokenSet('access-new-5678', $newRefreshToken, now()->addHour()->getTimestamp()));
    $tokens = app(ConnectionTokens::class);

    expect([$tokens->bearer($this->connection, $this->person), $tokens->bearer($this->connection, $this->person)])->toBe(['access-new-5678', 'access-new-5678'])
        ->and($credential->fresh()->secret)->toBe(['access_token' => 'access-new-5678', 'refresh_token' => $storedRefreshToken, 'client_id' => 'client-1', 'client_secret' => 'secret-1'])
        ->and($credential->fresh()->expires_at->getTimestamp())->toBe(now()->addHour()->getTimestamp());
})->with([
    'a new refresh token' => ['refresh-new-5678', 'refresh-new-5678'],
    'no new refresh token' => [null, 'refresh-old-1234'],
]);

it('uses the token that another caller stored while this one waited for the lock', function () {
    $credential = expiredSignIn($this->connection, $this->person);
    $this->oauth->shouldNotReceive('refresh');
    // Another process stores a new token after this one read the row and before it has the lock.
    ConnectionCredential::retrieved(function (ConnectionCredential $read) use ($credential): void {
        static $isStored = false;

        if (! $isStored) {
            $isStored = true;
            $credential->forceFill(['secret' => ['access_token' => 'access-by-other'], 'expires_at' => now()->addHour()])->saveQuietly();
        }
    });

    expect(app(ConnectionTokens::class)->bearer($this->connection, $this->person))->toBe('access-by-other');
});

it('marks a sign-in broken only when the server refuses the refresh', function (Throwable $failure, string $exception, bool $isBroken) {
    $credential = expiredSignIn($this->connection, $this->person);
    $this->oauth->shouldReceive('refresh')->once()->andThrow($failure);
    $bearer = fn () => app(ConnectionTokens::class)->bearer($this->connection, $this->person);

    try {
        $bearer();
        $thrown = null;
    } catch (ConnectionNeedsSignIn|ConnectionRefused $caught) {
        $thrown = $caught;
    }

    expect($thrown)->toBeInstanceOf($exception)
        ->and($thrown?->getMessage())->not->toContain('refresh-old-1234')->not->toContain('access-old-1234')->not->toContain('auth.example.com')
        ->and($credential->fresh()->broken_at !== null)->toBe($isBroken);

    if ($isBroken) {
        expect($bearer)->toThrow(ConnectionNeedsSignIn::class, 'Priya Shah must sign in to Metabase.');
    }
})->with([
    'status 400' => [new OAuthException('Token request to [https://auth.example.com/token] failed with status [400].'), ConnectionNeedsSignIn::class, true],
    'status 401' => [new OAuthException('Token request to [https://auth.example.com/token] failed with status [401].'), ConnectionNeedsSignIn::class, true],
    'status 503' => [new OAuthException('Token request to [https://auth.example.com/token] failed with status [503].'), ConnectionRefused::class, false],
    'another error' => [new RuntimeException('boom refresh-old-1234'), ConnectionRefused::class, false],
]);

it('says who must sign in before a call is queued, without refreshing anything', function () {
    $this->oauth->shouldNotReceive('refresh');
    $tokens = app(ConnectionTokens::class);
    $shared = Connection::factory()->create(['auth' => ConnectionAuth::Oauth, 'name' => 'Docs']);

    expect(fn () => $tokens->assertReady($this->connection, null))->toThrow(ConnectionRefused::class, 'Metabase needs a person who signed in')
        ->and(fn () => $tokens->assertReady($this->connection, $this->person))->toThrow(ConnectionNeedsSignIn::class, 'Priya Shah must sign in to Metabase.')
        ->and(fn () => $tokens->assertReady($shared, $this->person))->toThrow(ConnectionNeedsSignIn::class, 'An admin must sign in to Docs.');

    $credential = expiredSignIn($this->connection, $this->person);
    $tokens->assertReady($this->connection, $this->person);
    $credential->forceFill(['broken_at' => now()])->save();

    expect(fn () => $tokens->assertReady($this->connection, $this->person))->toThrow(ConnectionNeedsSignIn::class);
});

it('gives no token for a connection without a sign-in and the saved one for a token connection', function () {
    $open = Connection::factory()->create(['auth' => ConnectionAuth::None]);
    $token = Connection::factory()->create(['auth' => ConnectionAuth::Token]);
    ConnectionCredential::factory()->create(['connection_id' => $token->id, 'user_id' => null, 'secret' => ['token' => 'tok-shared-1']]);

    expect(app(ConnectionTokens::class)->bearer($open, null))->toBeNull()
        ->and(app(ConnectionTokens::class)->bearer($token, $this->person))->toBe('tok-shared-1');
    app(ConnectionTokens::class)->assertReady($open, null);
});
