<?php

namespace App\DataTransferObjects;

use App\Support\MarkdownText;

final readonly class AgentSummaryParts
{
    public const FALLBACK_SUMMARY = '_No summary available._';

    public function __construct(
        public string $summary,
        public ?string $whatToCheck,
        public ?string $verified,
        public ?string $changes,
        public ?string $mergeDanger = null,
    ) {}

    /**
     * Splits the agent's final summary on its five level-two headings, after escaping Yak's section markers. Text without any
     * known heading is the summary; text before the first known heading is dropped. A heading that repeats adds to its part.
     */
    public static function fromMarkdown(?string $markdown): self
    {
        $lines = array_filter(
            preg_split('/\r\n|\r|\n/', MarkdownText::withoutYakMarkers((string) $markdown)) ?: [],
            fn (string $line): bool => ! preg_match('/^Visual capture:/', $line)
                && ! str_contains($line, 'Generated with [Claude Code]'),
        );

        $sections = [];
        $current = null;
        $preamble = [];

        foreach ($lines as $line) {
            if (preg_match('/^##\s+(Summary|Merge danger|What to check|Verified|Changes)\s*$/i', $line, $matches)) {
                $current = strtolower($matches[1]);
                $sections[$current] ??= [];

                continue;
            }

            if ($current === null) {
                $preamble[] = $line;
            } else {
                $sections[$current][] = $line;
            }
        }

        if ($sections === []) {
            $sections['summary'] = $preamble;
        }

        $section = fn (string $name): ?string => isset($sections[$name])
            ? (trim(implode("\n", $sections[$name])) ?: null)
            : null;

        return new self(
            summary: $section('summary') ?? self::FALLBACK_SUMMARY,
            whatToCheck: $section('what to check'),
            verified: $section('verified'),
            changes: $section('changes'),
            mergeDanger: $section('merge danger'),
        );
    }
}
