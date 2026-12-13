<?php

namespace App\Channels\Email;

use App\Jobs\SendEmailAcknowledgmentJob;
use App\Models\User;
use App\Support\EmailBody;
use Carbon\CarbonImmutable;

/**
 * Names the forwarded mail inside a forward, so forwarding the same mail again (which has a new
 * Message-ID) is recognised. The forwarder is part of the name: another person forwarding the
 * same mail starts their own thread.
 */
final class ForwardFingerprint
{
    private const int BODY_BYTES = 2048;

    /**
     * Null when the mail has no forwarded part to name.
     */
    public static function for(InboundEmail $email, User $user): ?string
    {
        if ($email->forwardedContent === $email->instruction) {
            return null;
        }

        $forwarded = EmailBody::split("note\n\n---\n\n{$email->forwardedContent}")['forwarded'];

        if ($forwarded === null) {
            return null;
        }

        return hash('sha256', implode("\n", [
            $user->id,
            self::normalize((string) $email->originalSender),
            self::normalizeDate($email->originalDate),
            self::normalize(SendEmailAcknowledgmentJob::fallbackTitle($email->subject)),
            substr(self::normalize($forwarded['body']), 0, self::BODY_BYTES),
        ]));
    }

    /**
     * The name of one note added to a forward, so the same note sent again is recognised.
     */
    public static function forNote(string $fingerprint, string $note): string
    {
        return hash('sha256', $fingerprint . "\n" . self::normalize($note));
    }

    public static function normalize(string $text): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $text)));
    }

    private static function normalizeDate(?string $date): string
    {
        try {
            return $date === null || $date === '' ? '' : CarbonImmutable::parse($date)->utc()->format('Y-m-d H:i');
        } catch (\Throwable) {
            return self::normalize((string) $date);
        }
    }
}
