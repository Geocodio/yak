<?php

namespace App\Channels\Sentry;

use App\Models\YakTask;

/**
 * What {@see SentryIssueIntake} did with an issue. `outcome` is one of `created`, `rejected`, `duplicate`,
 * `turned_off`, `over_daily_limit` and `no_account`; `rejected` carries the filter's reason.
 */
final readonly class IntakeResult
{
    public function __construct(
        public string $outcome,
        public ?YakTask $task = null,
        public ?string $reason = null,
    ) {}
}
