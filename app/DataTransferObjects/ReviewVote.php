<?php

namespace App\DataTransferObjects;

use Carbon\CarbonInterface;

/**
 * One person's current thumb on one finding, whether it came from a GitHub reaction or a rating saved in Yak. `person`
 * is the same string for the same person, however the vote reached Yak.
 */
final readonly class ReviewVote
{
    /**
     * @param  'up'|'down'  $value
     */
    public function __construct(
        public int $findingId,
        public string $person,
        public string $value,
        public ?string $reason,
        public CarbonInterface $at,
    ) {}

    public function key(): string
    {
        return "{$this->findingId}|{$this->person}";
    }

    public function withReason(?string $reason): self
    {
        return new self($this->findingId, $this->person, $this->value, $reason, $this->at);
    }
}
