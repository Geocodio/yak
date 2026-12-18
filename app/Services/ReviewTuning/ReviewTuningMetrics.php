<?php

namespace App\Services\ReviewTuning;

use App\Enums\BuiltInAutomation;
use App\Models\PrReviewFinding;
use App\Models\ReviewTuningSuggestion;
use App\Services\Automations\BuiltInAutomations;
use App\Services\ReviewFindings\ReviewRatings;
use Carbon\CarbonImmutable;

/**
 * How an area of the reviews did over a window: the share of 👎 among the thumbs people gave its findings, and the
 * misses a teammate raised. An area is every repository for a global suggestion and one repository otherwise.
 *
 * @phpstan-type AreaMetrics array{downRate: float|null, votes: int, misses: int}
 */
final class ReviewTuningMetrics
{
    public const WEEKS = 4;

    public function __construct(private readonly ReviewRatings $ratings, private readonly ReviewTuningMisses $misses) {}

    /**
     * @param  list<string>  $repositories  the slugs of the area
     * @return AreaMetrics
     */
    public function forArea(array $repositories, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $findingIds = PrReviewFinding::query()->whereIn('repo', $repositories)->whereBetween('created_at', [$from, $to])->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
        $tally = $this->ratings->tally($findingIds);
        $up = array_sum(array_column($tally, 'up'));
        $down = array_sum(array_column($tally, 'down'));

        return [
            'downRate' => $up + $down === 0 ? null : round($down / ($up + $down) * 100, 1),
            'votes' => $up + $down,
            'misses' => $this->misses->between($repositories, $from, $to)->count(),
        ];
    }

    /**
     * What an applied suggestion did, four weeks before it against four weeks after. Until the four weeks have passed
     * the answer is `measuring`; after them it is `worse` when a number got worse and none got better, `helping` when a
     * number got better and none got worse, and `measuring` when nothing moved.
     *
     * @param  list<string>  $repositories  the slugs of the area
     * @return array{before: AreaMetrics, after: AreaMetrics, verdict: 'helping'|'worse'|'measuring'}|null null for a suggestion that was not applied
     */
    public function outcomeOf(ReviewTuningSuggestion $suggestion, array $repositories, ?CarbonImmutable $now = null): ?array
    {
        if ($suggestion->applied_at === null) {
            return null;
        }

        $now ??= CarbonImmutable::now();
        $appliedAt = CarbonImmutable::instance($suggestion->applied_at);
        $windowEnd = $appliedAt->addWeeks(self::WEEKS);
        $before = $suggestion->baseline ?? $this->forArea($repositories, $appliedAt->subWeeks(self::WEEKS), $appliedAt);
        $after = $this->forArea($repositories, $appliedAt, $now->min($windowEnd));

        if ($now->lt($windowEnd)) {
            return ['before' => $before, 'after' => $after, 'verdict' => 'measuring'];
        }

        $rateMoved = $before['downRate'] === null || $after['downRate'] === null ? 0 : $after['downRate'] <=> $before['downRate'];
        $missesMoved = $after['misses'] <=> $before['misses'];

        return ['before' => $before, 'after' => $after, 'verdict' => match (true) {
            $rateMoved >= 0 && $missesMoved >= 0 && ($rateMoved > 0 || $missesMoved > 0) => 'worse',
            $rateMoved <= 0 && $missesMoved <= 0 && ($rateMoved < 0 || $missesMoved < 0) => 'helping',
            default => 'measuring',
        }];
    }

    /**
     * The slugs an area covers: one repository, or every repository the check works in.
     *
     * @return list<string>
     */
    public function repositoriesOf(ReviewTuningSuggestion $suggestion): array
    {
        return $suggestion->isGlobal() ? app(BuiltInAutomations::class)->allowedSlugs(BuiltInAutomation::TunePrReviews) : [$suggestion->scope];
    }
}
