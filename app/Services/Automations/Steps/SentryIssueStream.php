<?php

namespace App\Services\Automations\Steps;

use Generator;

/**
 * The issues of one project as a lazy stream. `advance` is set once an issue is taken, so the page after it is only read when another issue is wanted.
 */
final class SentryIssueStream
{
    public bool $advance = false;

    /**
     * @param  Generator<int, array<string, mixed>>  $generator
     */
    public function __construct(public readonly Generator $generator) {}
}
