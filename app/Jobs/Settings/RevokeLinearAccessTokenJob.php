<?php

namespace App\Jobs\Settings;

use App\Channels\Linear\OAuthService;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Tells Linear to drop the token of a connection that was just disconnected. The local row is already gone,
 * so a failure here only means the token lives until it expires.
 */
class RevokeLinearAccessTokenJob implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 30;

    public function __construct(#[\SensitiveParameter] private readonly string $accessToken)
    {
        $this->onQueue('default');
    }

    public function handle(OAuthService $service): void
    {
        try {
            $service->revokeToken($this->accessToken);
        } catch (Throwable $exception) {
            Log::warning('Linear token revoke failed', ['exception' => $exception::class]);
        }
    }
}
