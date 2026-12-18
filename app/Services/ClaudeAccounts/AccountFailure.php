<?php

namespace App\Services\ClaudeAccounts;

use Carbon\CarbonImmutable;

final readonly class AccountFailure
{
    public function __construct(
        public AccountFailureKind $kind,
        public ?CarbonImmutable $resetsAt = null,
        public ?string $rateLimitType = null,
    ) {}

    public function withRateLimit(?CarbonImmutable $resetsAt, ?string $rateLimitType): self
    {
        return new self($this->kind, $resetsAt, $rateLimitType);
    }

    public function isBlocking(): bool
    {
        return $this->kind->blockReason() !== null;
    }

    /**
     * Whether the turn's runner can do no more work: the account is blocked, or Yak's auth proxy refused the
     * sandbox's placeholder and the runner needs a fresh one.
     */
    public function endsTurn(): bool
    {
        return $this->isBlocking() || $this->kind === AccountFailureKind::ProxyRejected;
    }
}
