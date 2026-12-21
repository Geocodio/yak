<?php

namespace App\Services\Automations\Steps;

/**
 * One thing a code step found that an agent may work on.
 *
 * Owner: builtins
 */
final readonly class WorkItem
{
    /**
     * @param  array<string, mixed>  $facts  what the step knows about it; for built-ins the context of the task
     */
    public function __construct(
        public string $key,
        public string $title,
        public ?string $url,
        public array $facts = [],
    ) {}
}
