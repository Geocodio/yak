<?php

namespace App\Jobs;

use App\Enums\ThreadSandboxState;
use App\Models\Thread;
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
        $this->onQueue('yak-deployments');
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

        if ($this->deleteGrant($this->accessToken) || $this->refreshToken === null) {
            return;
        }

        $newToken = $this->tradeRefreshToken($this->refreshToken);

        if ($newToken !== null) {
            $this->deleteGrant($newToken);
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

    /** A new access token for the refresh token, or null when GitHub refuses it, which means the grant is already gone. */
    private function tradeRefreshToken(#[\SensitiveParameter] string $refreshToken): ?string
    {
        $response = Http::asForm()->acceptJson()->timeout(10)->post('https://github.com/login/oauth/access_token', [
            'client_id' => config('services.github.client_id'),
            'client_secret' => config('services.github.client_secret'),
            'grant_type' => 'refresh_token',
            'refresh_token' => $refreshToken,
        ]);

        if ($response->serverError() || $response->status() === 429) {
            $response->throw();
        }

        $token = $response->json('access_token');

        return is_string($token) && $response->json('error') === null ? $token : null;
    }
}
