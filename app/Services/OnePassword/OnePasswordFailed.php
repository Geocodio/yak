<?php

namespace App\Services\OnePassword;

use RuntimeException;

/**
 * Why 1Password gave no answer. The message is a sentence for the person and never holds output of the tool.
 */
final class OnePasswordFailed extends RuntimeException
{
    /**
     * @param  'token'|'limit'|'missing'|'unreachable'|'not_installed'  $reason
     */
    private function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }

    /**
     * @param  'token'|'limit'|'missing'|'unreachable'|'not_installed'  $reason
     */
    public static function because(string $reason): self
    {
        return new self($reason, match ($reason) {
            'token' => '1Password refused Yak’s token. It may have expired or been removed.',
            'limit' => 'The token reached the hourly limit of 1Password. Try again later, or paste the key.',
            'missing' => 'The item is not in your vault any more, or the field is empty.',
            'not_installed' => 'This Yak server has no 1Password command line tool.',
            'unreachable' => '1Password did not answer. Try again in a moment.',
        });
    }
}
