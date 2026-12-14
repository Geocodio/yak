<?php

namespace App\DataTransferObjects;

final readonly class PreviewApp
{
    public function __construct(
        public string $name,
        public ?int $port,
        public string $path,
        public bool $isDefault,
        public ?ApiAppConfig $api = null,
    ) {}
}
