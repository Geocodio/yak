<?php

namespace App\DataTransferObjects;

use App\Enums\ChangelogKind;
use Carbon\CarbonImmutable;

final readonly class ChangelogEntry
{
    /**
     * @param  list<string>  $bulletsHtml
     */
    public function __construct(
        public string $slug,
        public string $title,
        public ChangelogKind $kind,
        public ?string $icon,
        public ?string $imageUrl,
        public array $bulletsHtml,
        public CarbonImmutable $releasedAt,
    ) {}
}
