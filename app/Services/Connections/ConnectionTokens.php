<?php

namespace App\Services\Connections;

use App\Channels\Linear\OAuthService as LinearOAuthService;
use App\Enums\ConnectionAccountMode;
use App\Enums\ConnectionAuth;
use App\Enums\ConnectionKind;
use App\Exceptions\ConnectionNeedsSignIn;
use App\Exceptions\ConnectionRefused;
use App\Exceptions\LinearOAuthRefreshFailedException;
use App\Models\Connection;
use App\Models\ConnectionCredential;
use App\Models\LinearOauthConnection;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Laravel\Mcp\Client\Exceptions\OAuthException;
use Throwable;

/**
 * The bearer token of one person (or of everybody, for a shared account) at one connection. It refreshes an OAuth
 * token under a lock and marks a sign-in broken only when the server refuses the refresh.
 */
class ConnectionTokens
{
    private const REFRESH_SKEW_SECONDS = 60;

    public function __construct(private readonly ConnectionOAuth $oauth) {}

    /**
     * @throws ConnectionNeedsSignIn
     * @throws ConnectionRefused
     */
    public function bearer(Connection $connection, ?User $user): ?string
    {
        if ($connection->kind === ConnectionKind::Linear) {
            return $this->linear($connection);
        }

        if ($connection->auth === ConnectionAuth::None) {
            return null;
        }

        $credential = $this->credentialFor($connection, $user);

        if ($credential === null || $credential->broken_at !== null) {
            throw $this->signInNeeded($connection, $user);
        }

        if ($connection->auth === ConnectionAuth::Token) {
            return (string) ($credential->secret['token'] ?? '');
        }

        $isStale = $credential->expires_at !== null && $credential->expires_at->subSeconds(self::REFRESH_SKEW_SECONDS)->isPast();

        return $isStale ? $this->refreshed($connection, $credential, $user) : (string) ($credential->secret['access_token'] ?? '');
    }

    /**
     * Whether a call could get a token without a sign-in: used before a call is queued, never refreshes.
     *
     * @throws ConnectionNeedsSignIn
     * @throws ConnectionRefused
     */
    public function assertReady(Connection $connection, ?User $user): void
    {
        if ($connection->kind === ConnectionKind::Linear) {
            if (LinearOauthConnection::active() === null) {
                throw new ConnectionNeedsSignIn('Linear is not connected. An admin must connect it in Settings.');
            }

            return;
        }

        if ($connection->auth === ConnectionAuth::None) {
            return;
        }

        $credential = $this->credentialFor($connection, $user);

        if ($credential === null || $credential->broken_at !== null) {
            throw $this->signInNeeded($connection, $user);
        }
    }

    public function credentialFor(Connection $connection, ?User $user): ?ConnectionCredential
    {
        if ($connection->account_mode === ConnectionAccountMode::Personal) {
            if ($user === null) {
                throw new ConnectionRefused($connection->name . ' needs a person who signed in, and nobody asked for this turn.');
            }

            return $connection->credentials()->where('user_id', $user->id)->first();
        }

        return $connection->credentials()->whereNull('user_id')->first();
    }

    private function signInNeeded(Connection $connection, ?User $user): ConnectionNeedsSignIn
    {
        return $connection->account_mode === ConnectionAccountMode::Personal
            ? new ConnectionNeedsSignIn(($user->name ?? 'Somebody') . ' must sign in to ' . $connection->name . '.', $user)
            : new ConnectionNeedsSignIn('An admin must sign in to ' . $connection->name . '.');
    }

    private function linear(Connection $connection): string
    {
        $linear = LinearOauthConnection::active();

        if ($linear === null) {
            throw new ConnectionNeedsSignIn('Linear is not connected. An admin must connect it in Settings.');
        }

        try {
            return $linear->freshAccessToken(app(LinearOAuthService::class));
        } catch (LinearOAuthRefreshFailedException) {
            throw new ConnectionNeedsSignIn('The Linear sign-in ended. An admin must connect it again.');
        }
    }

    private function refreshed(Connection $connection, ConnectionCredential $credential, ?User $user): string
    {
        return Cache::lock('connection-refresh:' . $credential->id, 15)->block(5, function () use ($connection, $credential, $user): string {
            $credential->refresh();
            $secret = $credential->secret;

            // A call that waited for the lock finds the token the first one stored.
            if ($credential->expires_at === null || $credential->expires_at->subSeconds(self::REFRESH_SKEW_SECONDS)->isFuture()) {
                return (string) ($secret['access_token'] ?? '');
            }

            try {
                $token = $this->oauth->refresh($connection, (string) ($secret['refresh_token'] ?? ''), $secret['client_id'] ?? null, $secret['client_secret'] ?? null);
            } catch (OAuthException $exception) {
                if (preg_match('/status \[(400|401)\]/', $exception->getMessage()) === 1) {
                    $credential->forceFill(['broken_at' => now()])->save();

                    throw $this->signInNeeded($connection, $user);
                }

                throw new ConnectionRefused($connection->name . ' could not refresh the sign-in now. Try again later.');
            } catch (Throwable) {
                throw new ConnectionRefused($connection->name . ' could not refresh the sign-in now. Try again later.');
            }

            $credential->forceFill([
                'secret' => [...$secret, 'access_token' => $token->accessToken, 'refresh_token' => $token->refreshToken ?? ($secret['refresh_token'] ?? null)],
                'expires_at' => $token->expiresAt === null ? null : now()->setTimestamp($token->expiresAt),
                'broken_at' => null,
            ])->save();

            return $token->accessToken;
        });
    }
}
