<?php

namespace App\Channels\Linear;

use App\Exceptions\LinearOAuthRefreshFailedException;
use App\Models\LinearOauthConnection;
use Illuminate\Support\Facades\Log;

trait ResolvesLinearAccessToken
{
    /**
     * Return a fresh OAuth access token, or null when Linear is not
     * connected, the connection was invalidated or the refresh failed.
     */
    private function resolveAccessToken(): ?string
    {
        $connection = LinearOauthConnection::active();
        if ($connection === null) {
            return null;
        }

        try {
            return $connection->freshAccessToken(app(OAuthService::class));
        } catch (LinearOAuthRefreshFailedException $e) {
            $channel = $this->refreshFailureLogChannel();
            ($channel === null ? Log::driver() : Log::channel($channel))->warning($this->refreshFailureLogMessage(), [
                $this->refreshFailureContextKey() => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * The log channel for a failed token refresh; null uses the default channel.
     */
    protected function refreshFailureLogChannel(): ?string
    {
        return null;
    }

    protected function refreshFailureContextKey(): string
    {
        return 'message';
    }

    protected function refreshFailureLogMessage(): string
    {
        return class_basename(static::class) . ' skipped: refresh failed';
    }
}
