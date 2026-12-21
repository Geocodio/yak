<?php

namespace App\Services\Automations\Steps;

/**
 * How the script of a step ended: its exit code and what it printed, cut to its last {@see ScriptStep::OUTPUT_LIMIT_BYTES}.
 */
final readonly class ScriptResult
{
    public function __construct(
        public int $exitCode,
        public string $output,
        public bool $hasTimedOut = false,
    ) {}

    /**
     * The last line that holds any text, which a skipped run shows as its headline.
     */
    public function lastLine(): string
    {
        $lines = array_values(array_filter(array_map(trim(...), explode("\n", $this->output)), fn (string $line): bool => $line !== ''));

        return mb_substr($lines === [] ? '' : $lines[count($lines) - 1], 0, 200);
    }
}
