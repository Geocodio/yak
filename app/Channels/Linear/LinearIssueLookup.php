<?php

namespace App\Channels\Linear;

use App\DataTransferObjects\LinearIssueSnapshot;

/**
 * What Linear answered for one ticket: the ticket, no such ticket, or no usable answer at all.
 */
final readonly class LinearIssueLookup
{
    /**
     * @param  'found'|'gone'|'failed'  $outcome
     */
    private function __construct(public string $outcome, public ?LinearIssueSnapshot $snapshot = null) {}

    public static function found(LinearIssueSnapshot $snapshot): self
    {
        return new self('found', $snapshot);
    }

    public static function gone(): self
    {
        return new self('gone');
    }

    public static function failed(): self
    {
        return new self('failed');
    }
}
