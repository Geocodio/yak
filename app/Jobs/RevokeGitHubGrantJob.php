<?php

namespace App\Jobs;

use App\Enums\ThreadSandboxState;
use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\Repos\ThreadGhIdentity;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Http;

/**
 * Ends a person's GitHub authorization after they disconnected, and moves the running sandboxes that carried their
 * token to read-only access. The tokens travel encrypted because the person's columns are already cleared.
 */
class RevokeGitHubGrantJob implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $timeout = 120;

    public function __construct(public readonly int $userId, #[\SensitiveParameter] public readonly string $accessToken, #[\SensitiveParameter] public readonly ?string $refreshToken = null)
    {
        $this->onQueue('yak-interactive');
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [10, 30, 120, 300];
    }

    public function handle(): void
    {
        Thread::query()->withoutGlobalScopes()
            ->where('sandbox_state', ThreadSandboxState::Running)
            ->get()
            ->filter(fn (Thread $thread): bool => $thread->isOpen()
                && ! $thread->sharesParentSandbox()
                && ThreadGhIdentity::for($thread)->person?->id === $this->userId)
            ->each(fn (Thread $thread) => InstallThreadGhTokenJob::dispatch($thread->id));

        // A person who linked again since owns a new grant, which stays; only the token this job holds ends.
        $isLinkedAgain = User::query()->whereKey($this->userId)->whereNotNull('github_id')->exists();

        if ($isLinkedAgain) {
            $this->revokeToken($this->accessToken);

            return;
        }

        if ($this->deleteGrant($this->accessToken) || $this->refreshToken === null) {
            return;
        }

        $traded = $this->tradeRefreshToken($this->refreshToken);

        if ($traded === null) {
            return;
        }

        try {
            $this->deleteGrant($traded['access_token']);
        } catch (\Throwable $exception) {
            // The old refresh token is spent, so a retry of this job could not trade it again: the new pair carries on.
            self::dispatch($this->userId, $traded['access_token'], $traded['refresh_token'])->delay(30);
            report($exception);
        }
    }

    /** Ends one access token and leaves the grant alone. A token GitHub does not know counts as ended; any other error throws, so the job retries. */
    private function revokeToken(#[\SensitiveParameter] string $token): void
    {
        $clientId = config('services.github.client_id');

        $response = Http::withBasicAuth($clientId, config('services.github.client_secret'))
            ->acceptJson()
            ->timeout(10)
            ->send('DELETE', "https://api.github.com/applications/{$clientId}/token", ['json' => ['access_token' => $token]]);

        if (! in_array($response->status(), [204, 404, 422], true)) {
            $response->throw();
        }
    }

    /** Whether the grant was deleted; false when GitHub does not know the token (404 or 422). Other errors throw, so the job retries. */
    private function deleteGrant(#[\SensitiveParameter] string $token): bool
    {
        $clientId = config('services.github.client_id');

        $response = Http::withBasicAuth($clientId, config('services.github.client_secret'))
            ->acceptJson()
            ->timeout(10)
            ->send('DELETE', "https://api.github.com/applications/{$clientId}/grant", ['json' => ['access_token' => $token]]);

        if (in_array($response->status(), [404, 422], true)) {
            return false;
        }

        $response->throw();

        return true;
    }

    /**
     * A new token pair for the refresh token, or null when GitHub says the refresh token is bad, which means the grant
     * is already gone. Any other answer throws, so the job retries.
     *
     * @return array{access_token: string, refresh_token: ?string}|null
     */
    private function tradeRefreshToken(#[\SensitiveParameter] string $refreshToken): ?array
    {
        $response = Http::asForm()->acceptJson()->timeout(10)->post('https://github.com/login/oauth/access_token', [
            'client_id' => config('services.github.client_id'),
            'client_secret' => config('services.github.client_secret'),
            'grant_type' => 'refresh_token',
            'refresh_token' => $refreshToken,
        ]);

        if ($response->json('error') === 'bad_refresh_token') {
            return null;
        }

        $response->throw();
        $token = $response->json('access_token');

        if (! is_string($token)) {
            throw new \RuntimeException('GitHub answered the refresh without an access token');
        }

        return ['access_token' => $token, 'refresh_token' => $response->json('refresh_token')];
    }
}
