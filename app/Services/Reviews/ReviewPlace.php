<?php

namespace App\Services\Reviews;

use App\Services\Linear\LinearTickets;

/**
 * Where a comment of a review belongs, as one string that every part of the review page shares:
 * `code:{path}:{side}:{line}` (side `LEFT` for the old file, `RIGHT` for the new one), `pr:{line}`, `issue:{identifier}:{line}`, `video:{second}`,
 * `app:{element}` or `all`. The same grammar is in resources/js/reviews/place.ts.
 */
final readonly class ReviewPlace
{
    public const string PATTERN = '/^(?:code:(?<path>.+):(?<side>LEFT|RIGHT):(?<line>[1-9]\d*)|pr:(?<prLine>\d+)|issue:(?<identifier>[A-Z][A-Z0-9]*-\d+):(?<issueLine>\d+)|video:(?<second>\d+)|app:(?<element>.+)|all)$/s';

    /**
     * @param  'code'|'pr'|'issue'|'video'|'app'|'all'  $kind
     * @param  string|null  $subject  the path, the identifier of the issue, or the element of the app
     * @param  int|null  $line  the line, or the second of the video
     */
    private function __construct(public string $kind, public ?string $subject = null, public ?string $side = null, public ?int $line = null) {}

    public static function parse(string $place): ?self
    {
        if (preg_match(self::PATTERN, $place, $match, PREG_UNMATCHED_AS_NULL) !== 1) {
            return null;
        }

        return match (true) {
            $match['path'] !== null => new self('code', $match['path'], $match['side'], (int) $match['line']),
            $match['prLine'] !== null => new self('pr', line: (int) $match['prLine']),
            $match['identifier'] !== null => new self('issue', $match['identifier'], line: (int) $match['issueLine']),
            $match['second'] !== null => new self('video', line: (int) $match['second']),
            $match['element'] !== null => new self('app', $match['element']),
            default => new self('all'),
        };
    }

    /** Whether this is an issue that not everybody in the organization can read in Linear. */
    public function isPrivateIssue(): bool
    {
        return $this->kind === 'issue' && ! LinearTickets::isOfPublicTeam((string) $this->subject);
    }

    /**
     * The place in words, for the text of the review. `$isIssueHidden` leaves out the name of the issue, for a text that
     * people outside of its Linear team can read.
     */
    public function label(?int $startLine = null, bool $isIssueHidden = false): ?string
    {
        $lines = $startLine === null || $startLine === $this->line ? "line {$this->line}" : "lines {$startLine} to {$this->line}";

        return match ($this->kind) {
            'code' => "On `{$this->subject}`, {$lines}" . ($this->side === 'LEFT' ? ' of the old file' : ''),
            'pr' => "On the description, {$lines}",
            'issue' => 'On ' . ($isIssueHidden ? 'the issue' : $this->subject) . ", {$lines}",
            'video' => sprintf('On the video at %d:%02d', intdiv((int) $this->line, 60), (int) $this->line % 60),
            'app' => "In the app, {$this->subject}",
            'all' => null,
        };
    }
}
