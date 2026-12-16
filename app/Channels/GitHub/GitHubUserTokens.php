<?php

namespace App\Channels\GitHub;

use App\Jobs\SpreadPersonGhTokenJob;
use App\Models\User;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Hands out a usable GitHub App user token for a person, refreshing it shortly before it expires.
 * The token is never logged.
 */
class GitHubUserTokens
{
    private const EXPIRY_BUFFER_SECONDS = 300;

    private const REFRESH_TIMEOUT_SECONDS = 10;

    /** A token that is usable now, or null when the person has none or it cannot be renewed. */
    public function for(User $user): ?string
    {
        if ($user->github_access_token === null) {
            return null;
        }

        if ($this->isFresh($user)) {
            return $user->github_access_token;
        }

        try {
            return Cache::lock("github-user-token:{$user->id}", 30)->block(10, function () use ($user): ?string {
                $user->refresh();

                if ($user->github_access_token === null) {
                    return null;
                }

                if ($this->isFresh($user)) {
                    return $user->github_access_token;
                }

                return $this->refresh($user);
            });
        } catch (LockTimeoutException) {
            return null;
        }
    }

    /**
     * Forces a refresh, which ends the previous access token at GitHub, and returns the new one. A token the app
     * does not expire comes back unchanged. shortcut: such a token can't be revoked without ending the person's
     * only token, upgrade if an install turns expiring tokens off.
     */
    public function rotate(User $user): ?string
    {
        try {
            return Cache::lock("github-user-token:{$user->id}", 30)->block(10, function () use ($user): ?string {
                $user->refresh();

                return $this->rotateStored($user);
            });
        } catch (LockTimeoutException) {
            return null;
        }
    }

    /**
     * Ends a token at GitHub and says whether GitHub confirmed it. The stored token is rotated, which ends it; a token that is
     * not the stored one (the person linked again) and a stored token that cannot be refreshed are revoked exactly. A lock timeout, a connection failure or a GitHub error leaves it unconfirmed.
     */
    public function rotateIfStill(User $user, #[\SensitiveParameter] string $token): bool
    {
        try {
            return Cache::lock("github-user-token:{$user->id}", 30)->block(10, function () use ($user, $token): bool {
                $user->refresh();

                if ($user->github_access_token === $token && $user->github_refresh_token !== null) {
                    $this->refresh($user);

                    if ($user->github_access_token !== null && $user->github_access_token !== $token) {
                        return true;
                    }

                    if ($user->github_access_token === $token) {
                        return false;
                    }
                }

                return $this->revokeToken($user, $token);
            });
        } catch (LockTimeoutException) {
            return false;
        }
    }

    /** Revokes one access token, leaving the person's authorization of the app alone. Only 204 and 404 (GitHub does not know the token) confirm it ended; anything else is unconfirmed. */
    private function revokeToken(User $user, #[\SensitiveParameter] string $token): bool
    {
        $clientId = config('services.github.client_id');

        try {
            $response = Http::withBasicAuth($clientId, config('services.github.client_secret'))
                ->acceptJson()
                ->timeout(self::REFRESH_TIMEOUT_SECONDS)
                ->send('DELETE', "https://api.github.com/applications/{$clientId}/token", ['json' => ['access_token' => $token]]);
        } catch (ConnectionException) {
            return false;
        }

        if (! in_array($response->status(), [204, 404], true)) {
            return false;
        }

        $this->forgetIfStill($user, $token);

        return true;
    }

    /** Rotates the stored token; the caller holds the lock and has reloaded the user. */
    private function rotateStored(User $user): ?string
    {
        if ($user->github_access_token === null) {
            return null;
        }

        return $user->github_refresh_token === null ? $user->github_access_token : $this->refresh($user);
    }

    /** Revokes the person's authorization of the app at GitHub. A grant that is already gone counts as done. */
    public function revokeGrant(User $user): void
    {
        if ($user->github_access_token === null) {
            return;
        }

        $clientId = config('services.github.client_id');

        $response = Http::withBasicAuth($clientId, config('services.github.client_secret'))
            ->acceptJson()
            ->timeout(self::REFRESH_TIMEOUT_SECONDS)
            ->send('DELETE', "https://api.github.com/applications/{$clientId}/grant", [
                'json' => ['access_token' => $user->github_access_token],
            ]);

        if (! in_array($response->status(), [404, 422], true)) {
            $response->throw();
        }
    }

    /** Clears the token GitHub refused, unless another job has stored a newer one since. */
    public function forgetIfStill(User $user, #[\SensitiveParameter] string $refusedToken): void
    {
        $user->refresh();

        if ($user->github_access_token === $refusedToken) {
            $this->forget($user);
        }
    }

    public function forget(User $user): void
    {
        $user->forceFill([
            'github_access_token' => null,
            'github_refresh_token' => null,
            'github_access_token_expires_at' => null,
            'github_refresh_token_expires_at' => null,
        ])->save();
    }

    private function isFresh(User $user): bool
    {
        return $user->github_access_token_expires_at === null
            || $user->github_access_token_expires_at->isAfter(now()->addSeconds(self::EXPIRY_BUFFER_SECONDS));
    }

    private function refresh(User $user): ?string
    {
        $refreshExpiry = $user->github_refresh_token_expires_at;

        if ($user->github_refresh_token === null || ($refreshExpiry !== null && $refreshExpiry->isPast())) {
            $this->forget($user);

            return null;
        }

        try {
            $response = Http::asForm()
                ->acceptJson()
                ->timeout(self::REFRESH_TIMEOUT_SECONDS)
                ->post('https://github.com/login/oauth/access_token', [
                    'client_id' => config('services.github.client_id'),
                    'client_secret' => config('services.github.client_secret'),
                    'grant_type' => 'refresh_token',
                    'refresh_token' => $user->github_refresh_token,
                ]);
        } catch (ConnectionException) {
            return null;
        }

        if ($response->serverError() || $response->status() === 429) {
            return null;
        }

        $accessToken = $response->json('access_token');

        $error = $response->json('error');

        // Only a refresh token GitHub names as bad is dropped; a client-credentials or other error is not the person's to fix.
        if ($error !== null && $error !== 'bad_refresh_token') {
            return null;
        }

        if ($response->clientError() || $error !== null || ! is_string($accessToken)) {
            $this->forget($user);

            return null;
        }

        // A disconnect that cleared the person while GitHub answered wins: nothing is stored for an unlinked person.
        if (User::query()->whereKey($user->id)->value('github_id') === null) {
            return null;
        }

        $user->forceFill([
            'github_access_token' => $accessToken,
            'github_refresh_token' => $response->json('refresh_token') ?? $user->github_refresh_token,
            'github_access_token_expires_at' => $response->json('expires_in') ? now()->addSeconds((int) $response->json('expires_in')) : null,
            'github_refresh_token_expires_at' => $response->json('refresh_token_expires_in') ? now()->addSeconds((int) $response->json('refresh_token_expires_in')) : null,
        ])->save();

        SpreadPersonGhTokenJob::dispatch($user->id)->afterCommit();

        return $accessToken;
    }
}
