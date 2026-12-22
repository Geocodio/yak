<?php

namespace App\DataTransferObjects;

final readonly class AddRepositoryOutcome
{
    /**
     * @param  'added'|'setup_failed'|'no_access'|'duplicate'|'promoted'|'invalid'  $status  promoted: a context repository of the thread now gets changes
     */
    public function __construct(
        public string $status,
        public ?string $path = null,
        public ?string $message = null,
    ) {}
}
