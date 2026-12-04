<?php

namespace App\Services\ReviewGraphics;

use App\Models\PrReview;
use App\Services\PullRequestDescription\DescriptionSections;
use App\Support\ReviewWording;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;

/**
 * Builds the body of a plain review from what Yak stored with it in `graphics`, never from GitHub's copy.
 * Without `applied` it is the text form Yak posted; with `applied` the verdict card, the pill table and the
 * maps row stand in for their text. The status-line edit and the graphics edit both use it, under one lock
 * per review, so neither undoes the other.
 */
final class ReviewBodyComposer
{
    /** How long the body lock lives: longer than the GitHub calls it wraps (a token and a PUT of up to 30 seconds each), with a margin. */
    public const LOCK_SECONDS = 120;

    /**
     * The lock every writer of a review's body or `graphics` takes. Each writer reads the row fresh inside it.
     */
    public static function lock(int $prReviewId): Lock
    {
        return Cache::lock("review-body:{$prReviewId}", self::LOCK_SECONDS);
    }

    /**
     * The full body of the `first` or `deep` review, or null when it stored no graphics state.
     */
    public static function compose(PrReview $review, string $which): ?string
    {
        $state = $review->graphics[$which] ?? null;

        if (! is_array($state)) {
            return null;
        }

        $parts = ReviewBodyParts::fromArray((array) ($state['parts'] ?? []));
        $items = self::items($state);
        $applied = is_array($state['applied'] ?? null) ? $state['applied'] : null;
        $pullRequestUrl = (string) $review->pr_url;
        $verdict = $parts->verdict;
        $table = '';
        $isFinal = self::isFinal($review, $which);

        if ($isFinal) {
            $table = FindingsTable::text($items, $pullRequestUrl, linkComments: $applied !== null);

            $card = self::image($applied['card'] ?? null);

            if ($card !== null) {
                $counts = self::counts($state);
                $verdict = implode("\n\n", array_filter([
                    DescriptionSections::picture($card, self::cardAlt($state)),
                    ReviewWording::restSentence($counts['blocking'], $counts['should_fix'], $counts['questions'], $counts['nits'], (bool) ($state['has_inline_comments'] ?? false)),
                ]));
            }

            if (($applied['pills'] ?? false) === true) {
                $table = FindingsTable::pills(
                    $items,
                    $pullRequestUrl,
                    preg_match('#^https://github\.com/([^/]+/[^/]+)/pull/#', $pullRequestUrl, $match) === 1 ? $match[1] : (string) $review->repo,
                    (string) ($state['commit'] ?? ''),
                    ReviewPills::url(...),
                );
            }
        }

        $tiles = [];
        foreach ((array) ($applied['maps'] ?? []) as $tile) {
            $image = self::image(is_array($tile) ? ($tile['image'] ?? null) : null);
            if ($image !== null) {
                $tiles[] = DescriptionSections::picture($image, (string) ($tile['alt'] ?? ''));
            }
        }
        $mapsRow = $tiles === [] ? '' : DescriptionSections::rows($tiles);

        // A final review shows the maps after the findings table; a first review that a deeper review follows, right under its status line.
        $body = $parts->with($verdict, $table, $isFinal ? $mapsRow : '');
        $opening = array_filter([self::statusLine($review, $which, $state), $isFinal ? '' : $mapsRow]);

        return implode("\n\n", [...$opening, $body]);
    }

    /**
     * Whether this review is the final one, which carries the card and the table: the deep review, a first
     * review that no deeper review follows, or a first review whose deeper review did not finish.
     */
    public static function isFinal(PrReview $review, string $which): bool
    {
        return $which === 'deep'
            || ($review->graphics[$which]['is_final'] ?? false) === true
            || ($review->deep_review['status'] ?? null) === 'failed';
    }

    /**
     * @param  array<string, mixed>  $state
     * @return list<ReviewItem>
     */
    public static function items(array $state): array
    {
        return array_values(array_map(
            fn (mixed $item): ReviewItem => ReviewItem::fromArray((array) $item),
            (array) ($state['items'] ?? []),
        ));
    }

    /**
     * The props of the verdict card, from the same counts the verdict sentence used.
     *
     * @param  array<string, mixed>  $state
     * @return array{verdict: string, headline: string, commit: string, counts: list<array{kind: string, label: string}>, details: list<array{label: string, value: string}>}
     */
    public static function cardProps(array $state): array
    {
        $counts = self::counts($state);
        $details = (array) ($state['details'] ?? []);

        return [
            'verdict' => match (true) {
                $counts['blocking'] > 0 => 'blocks',
                $counts['should_fix'] > 0 => 'should_fix',
                default => 'clean',
            },
            'headline' => ReviewWording::plainVerdict($counts['blocking'], $counts['should_fix'], $counts['questions']),
            'commit' => self::shortCommit($state),
            'counts' => self::countLabels($counts),
            'details' => array_values(array_filter(array_map(
                fn (string $label, string $key): ?array => is_string($details[$key] ?? null) && $details[$key] !== '' ? ['label' => $label, 'value' => $details[$key]] : null,
                ['Proof', 'Earlier', 'Checked by'],
                ['proof', 'earlier', 'checked_by'],
            ))),
        ];
    }

    /**
     * The card's alt text: the verdict sentence, the counts and the commit.
     *
     * @param  array<string, mixed>  $state
     */
    public static function cardAlt(array $state): string
    {
        $counts = self::counts($state);
        $labels = array_column(self::countLabels($counts), 'label');

        return implode(' ', array_filter([
            ReviewWording::plainVerdict($counts['blocking'], $counts['should_fix'], $counts['questions']) . '.',
            $labels === [] ? '' : implode(', ', $labels) . '.',
            'Commit ' . self::shortCommit($state) . '.',
        ]));
    }

    /**
     * A stored image, or null when the value is not one.
     *
     * @return array{light: string, dark: ?string}|null
     */
    private static function image(mixed $value): ?array
    {
        if (! is_array($value) || ! is_string($value['light'] ?? null)) {
            return null;
        }

        return ['light' => $value['light'], 'dark' => is_string($value['dark'] ?? null) ? $value['dark'] : null];
    }

    /**
     * @param  array<string, mixed>  $state
     */
    public static function shortCommit(array $state): string
    {
        return substr((string) ($state['commit'] ?? ''), 0, 7);
    }

    /**
     * @param  array{blocking: int, should_fix: int, questions: int, nits: int}  $counts
     * @return list<array{kind: string, label: string}>
     */
    private static function countLabels(array $counts): array
    {
        $labels = [
            ['kind' => 'blocks', 'count' => $counts['blocking'], 'label' => $counts['blocking'] === 1 ? '1 blocks merge' : "{$counts['blocking']} block merge"],
            ['kind' => 'should_fix', 'count' => $counts['should_fix'], 'label' => "{$counts['should_fix']} should fix"],
            ['kind' => 'nit', 'count' => $counts['nits'], 'label' => $counts['nits'] === 1 ? '1 nit' : "{$counts['nits']} nits"],
            ['kind' => 'question', 'count' => $counts['questions'], 'label' => $counts['questions'] === 1 ? '1 question' : "{$counts['questions']} questions"],
        ];

        return array_values(array_map(
            fn (array $label): array => ['kind' => $label['kind'], 'label' => $label['label']],
            array_filter($labels, fn (array $label): bool => $label['count'] > 0),
        ));
    }

    /**
     * @param  array<string, mixed>  $state
     * @return array{blocking: int, should_fix: int, questions: int, nits: int}
     */
    private static function counts(array $state): array
    {
        $counts = (array) ($state['counts'] ?? []);

        return [
            'blocking' => (int) ($counts['blocking'] ?? 0),
            'should_fix' => (int) ($counts['should_fix'] ?? 0),
            'questions' => (int) ($counts['questions'] ?? 0),
            'nits' => (int) ($counts['nits'] ?? 0),
        ];
    }

    /**
     * The status line as it stands now, from the review's real state: the state the status edit wrote, else
     * `posted` once the deep review is done or `failed` once it failed, else the line as posted. So every edit
     * writes the right line, whichever of the two edits reaches GitHub.
     *
     * @param  array<string, mixed>  $state
     */
    private static function statusLine(PrReview $review, string $which, array $state): string
    {
        if ($which !== 'first') {
            return (string) ($state['status_line'] ?? '');
        }

        $current = $review->deep_review['fast']['status_line'] ?? match ($review->deep_review['status'] ?? null) {
            'done' => 'posted',
            'failed' => 'failed',
            default => null,
        };

        return is_string($current) ? ReviewWording::statusLine($current, 'plain') : (string) ($state['status_line'] ?? '');
    }
}
