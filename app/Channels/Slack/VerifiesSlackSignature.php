<?php

namespace App\Channels\Slack;

use App\Http\Concerns\VerifiesWebhookSignature;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

trait VerifiesSlackSignature
{
    use VerifiesWebhookSignature;

    /**
     * Verify Slack's signature format, v0=hmac(secret, "v0:{timestamp}:{body}"), and the five minutes that Slack
     * recommends for the timestamp.
     *
     * @throws AccessDeniedHttpException
     */
    private function verifySlackSignature(Request $request): void
    {
        $timestamp = $request->header('X-Slack-Request-Timestamp', '');

        $this->verifyWebhookSignature(
            $request,
            (string) config('yak.channels.slack.signing_secret'),
            'X-Slack-Signature',
            prefix: 'v0=',
            payload: "v0:{$timestamp}:{$request->getContent()}",
        );

        $difference = now()->getTimestamp() - (int) $timestamp;

        if (abs($difference) > 300) {
            // Not counted as a signature failure: the health check would blame the signing secret.
            Log::channel('yak')->warning('Slack request timestamp does not match the server clock', [
                'path' => $request->path(),
                'difference_seconds' => $difference,
            ]);

            throw new AccessDeniedHttpException('Invalid Slack request timestamp.');
        }
    }
}
