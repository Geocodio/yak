<?php

namespace App\DataTransferObjects;

readonly class TaskDescription
{
    /**
     * @param  array<string, mixed>  $metadata
     * @param  bool  $opensWithRepository  the person wrote the repository on its own, not somewhere in a sentence
     */
    public function __construct(
        public string $title,
        public string $body,
        public string $channel,
        public string $externalId,
        public ?string $repository = null,
        public array $metadata = [],
        public bool $opensWithRepository = false,
    ) {}
}
