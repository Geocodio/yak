<?php

namespace App\Services\Automations\Steps;

use App\Models\Repository;
use App\Services\ReviewTuning\ReviewTuningInput;
use App\Services\ReviewTuning\ReviewTuningMetrics;
use Carbon\CarbonImmutable;
use Closure;

/**
 * Whether the reviews of the last four weeks got any feedback (ratings, won't-fix answers, withdrawn findings, misses).
 * One item for the week when they did, none when a week had no feedback.
 */
class ReviewFeedbackStep implements CodeStep
{
    public function __construct(private readonly ReviewTuningInput $input) {}

    public function name(): string
    {
        return 'review_feedback';
    }

    public function label(): string
    {
        return 'Review feedback of the last 4 weeks';
    }

    public function defaults(): array
    {
        return [];
    }

    public function items(Repository $repository, array $settings, bool $isDryRun, Closure $say): array
    {
        $end = CarbonImmutable::now();

        if (! $this->input->hasFeedback($this->input->build($end))) {
            $say('There was no feedback on the reviews in the last four weeks.');

            return [];
        }

        return [new WorkItem('tune-pr-reviews-' . $end->format('o-\WW'), 'Tune PR reviews', null, ['tune_pr_reviews' => true, 'window_end' => $end->toIso8601String(), 'weeks' => ReviewTuningMetrics::WEEKS])];
    }
}
