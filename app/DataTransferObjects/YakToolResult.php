<?php

namespace App\DataTransferObjects;

final readonly class YakToolResult
{
    public function __construct(
        public bool $isError,
        public string $content,
        public bool $isPending = false,
    ) {}

    /**
     * The answer comes later from a job through YakToolAnswers; the driver sends nothing now.
     */
    public static function pending(): self
    {
        return new self(false, '', true);
    }
}
