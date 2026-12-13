<?php

namespace App\DataTransferObjects;

final readonly class WipResult
{
    public function __construct(
        public bool $committed,
        public bool $pushed,
        public ?string $sha,
        /** The commits stay in the sandbox until the owner of the private thread publishes them. */
        public bool $isHeld = false,
    ) {}
}
