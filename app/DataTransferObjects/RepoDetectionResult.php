<?php

namespace App\DataTransferObjects;

use App\Models\Repository;
use Illuminate\Support\Collection;

readonly class RepoDetectionResult
{
    /**
     * @param  Collection<int, Repository>  $repositories
     * @param  Collection<int, Repository>  $options
     * @param  bool  $isNamed  the person named the repository, so its name is no part of the request
     * @param  string|null  $notFound  the repository that the person named and cannot open, or that Yak does not have
     */
    private function __construct(
        public bool $resolved,
        public bool $needsClarification,
        public Collection $repositories,
        public Collection $options,
        public ?string $notFound = null,
        public bool $isNamed = false,
    ) {}

    /**
     * @param  list<Repository>  $repositories
     */
    public static function resolved(array $repositories, bool $isNamed = false): self
    {
        return new self(
            resolved: true,
            needsClarification: false,
            repositories: collect($repositories),
            options: collect(),
            isNamed: $isNamed,
        );
    }

    /**
     * @param  list<Repository>  $options
     */
    public static function needsClarification(array $options): self
    {
        return new self(
            resolved: false,
            needsClarification: true,
            repositories: collect(),
            options: collect($options),
        );
    }

    public static function unresolved(): self
    {
        return new self(
            resolved: false,
            needsClarification: false,
            repositories: collect(),
            options: collect(),
        );
    }

    public static function notFound(string $name): self
    {
        return new self(
            resolved: false,
            needsClarification: false,
            repositories: collect(),
            options: collect(),
            notFound: $name,
        );
    }

    public function firstRepository(): Repository
    {
        /** @var Repository */
        return $this->repositories->firstOrFail();
    }

    public function isSingleRepo(): bool
    {
        return $this->resolved && $this->repositories->count() === 1;
    }

    public function isMultiRepo(): bool
    {
        return $this->resolved && $this->repositories->count() > 1;
    }
}
