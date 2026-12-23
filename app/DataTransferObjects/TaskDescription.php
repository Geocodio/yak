<?php

namespace App\DataTransferObjects;

use App\Support\RepositoryMention;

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

    /** The request without the `in my-cli:` in front of it, which says where to work and not what to do. */
    public function withoutRepository(): self
    {
        return new self(
            title: RepositoryMention::strip($this->title),
            body: RepositoryMention::strip($this->body),
            channel: $this->channel,
            externalId: $this->externalId,
            repository: $this->repository,
            metadata: isset($this->metadata['instruction']) ? [...$this->metadata, 'instruction' => RepositoryMention::strip((string) $this->metadata['instruction'])] : $this->metadata,
            opensWithRepository: $this->opensWithRepository,
        );
    }
}
