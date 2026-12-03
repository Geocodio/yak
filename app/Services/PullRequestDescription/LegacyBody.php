<?php

namespace App\Services\PullRequestDescription;

use App\Services\PullRequestBodySections;
use App\Services\WalkthroughPrSection;
use Illuminate\Support\Str;

/**
 * What a pull request body written before the structured description holds:
 * the text of its description block, and everything in it that Yak did not
 * write, which a rebuild keeps.
 */
final readonly class LegacyBody
{
    /** The lines Yak's old runs wrote above the description. */
    private const string METADATA_LINE = '/^(\*\*(Source|Started by|Responsible|Co-owner|Task|Sentry issue|Flaky tests|Failing CI job|Yak thread|Repository|Attempts):\*\*|CI passed before a co-owner approved this change\.$|---$)/';

    /**
     * `$isNewShape` is true when the body has the header marker, or the closing marker that every body of
     * the structured description ends with, including the body of a thread's extra repository, which starts
     * with the header block.
     */
    public function __construct(
        public ?string $description,
        public string $extras,
        public bool $isNewShape,
    ) {}

    public static function parse(string $body): self
    {
        $name = PullRequestBodySections::DESCRIPTION;
        $description = PullRequestBodySections::has($body, $name)
            ? trim(Str::between($body, PullRequestBodySections::startMarker($name), PullRequestBodySections::endMarker($name)))
            : null;

        return new self(
            $description,
            self::extras($body),
            PullRequestBodySections::has($body, PullRequestBodySections::HEADER) || PullRequestBodySections::has($body, PullRequestBodySections::CLOSING),
        );
    }

    /**
     * Every line Yak did not write. The old unmarked walkthrough section is only its heading and the one
     * link line under it, so a line a person typed right below it is kept.
     */
    private static function extras(string $body): string
    {
        $unmarked = preg_replace('/<!-- yak:([a-z-]+) -->.*?<!-- \/yak:\1 -->/s', '', $body) ?? $body;
        $unmarked = preg_replace(WalkthroughPrSection::LEGACY_SECTION_PATTERN, "\n", $unmarked) ?? $unmarked;
        $kept = array_filter(
            array_map('rtrim', preg_split('/\r\n|\r|\n/', $unmarked) ?: []),
            fn (string $line): bool => preg_match(self::METADATA_LINE, $line) !== 1,
        );

        return trim(preg_replace("/\n{3,}/", "\n\n", implode("\n", $kept)) ?? '');
    }
}
