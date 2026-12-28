<?php

namespace App\Services\ReviewTuning;

use App\DataTransferObjects\ReviewVote;
use App\Enums\BuiltInAutomation;
use App\Models\Prompt;
use App\Models\PrReview;
use App\Models\PrReviewCandidate;
use App\Models\PrReviewFinding;
use App\Models\PrReviewRating;
use App\Models\PrTeammateReviewThread;
use App\Models\Repository;
use App\Models\ReviewTuningSuggestion;
use App\Prompts\PromptDefinitions;
use App\Services\Automations\BuiltInAutomations;
use App\Services\DeepReview\DeepReviewSettings;
use App\Services\PromptResolver;
use App\Services\ReviewFindings\ReviewRatings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * The file the weekly "Tune PR reviews" check reads in its sandbox: the last four weeks of feedback on Yak's reviews in
 * the repositories the check works in. Every row has an `id` the suggestions cite as evidence.
 */
final class ReviewTuningInput
{
    /** The prompts a suggestion may edit. */
    public const PROMPTS = ['tasks-review', 'tasks-review-deep', 'agents-concern-classifier', 'agents-review-feedback-triage'];

    /** The prompts that also read a repository's `.yak/AGENTS.md`, so a rule there takes effect. */
    public const PROMPTS_WITH_REPOSITORY_RULES = ['tasks-review', 'tasks-review-deep'];

    /** The most rows of one list the file carries, so it stays small enough to read in full. */
    private const LIMIT = 200;

    public function __construct(
        private readonly ReviewRatings $ratings,
        private readonly ReviewTuningMisses $misses,
        private readonly ReviewTuningMetrics $metrics,
        private readonly BuiltInAutomations $builtIns,
        private readonly DeepReviewSettings $settings,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function build(CarbonImmutable $end): array
    {
        $start = $end->subWeeks(ReviewTuningMetrics::WEEKS);
        $slugs = $this->builtIns->allowedSlugs(BuiltInAutomation::TunePrReviews);
        $findings = PrReviewFinding::query()->whereIn('repo', $slugs)->whereBetween('created_at', [$start, $end])->orderBy('id')->get();

        return [
            'window' => ['from' => $start->toIso8601String(), 'to' => $end->toIso8601String()],
            'repositories' => $slugs,
            'ratings' => $this->ratings($findings),
            'wont_fix' => $this->findingRows($findings->where('resolution_status', PrReviewFinding::STATUS_WONT_FIX)),
            'withdrawn' => $this->findingRows($findings->where('resolution_status', 'withdrawn')),
            'proof_outcomes' => $this->proofOutcomes($slugs, $start, $end),
            'rounds_per_pull_request' => $this->rounds($slugs, $start, $end),
            'misses' => $this->misses($slugs, $start, $end),
            'applied' => $this->applied($end),
            'current' => $this->current($slugs),
        ];
    }

    /**
     * Whether the file holds any feedback at all; a week with none needs no run.
     *
     * @param  array<string, mixed>  $input
     */
    public function hasFeedback(array $input): bool
    {
        foreach (['ratings', 'wont_fix', 'withdrawn', 'misses'] as $section) {
            if ($input[$section] !== []) {
                return true;
            }
        }

        return ($input['proof_outcomes']['refuted'] ?? []) !== [];
    }

    /**
     * Findings that people rated, most downvoted first, each with its thumbs and the reasons for the thumbs down.
     *
     * @param  Collection<int, PrReviewFinding>  $findings
     * @return list<array<string, mixed>>
     */
    private function ratings(Collection $findings): array
    {
        $votes = $this->ratings->votes($findings->map(fn (PrReviewFinding $finding): int => $finding->id)->values()->all())->groupBy(fn (ReviewVote $vote): int => $vote->findingId);
        $notes = PrReviewRating::query()->whereIn('pr_review_finding_id', $votes->keys()->all())->whereNotNull('note')->get()->groupBy('pr_review_finding_id');
        $rows = [];

        foreach ($findings->whereIn('id', $votes->keys()->all()) as $finding) {
            $own = $votes->get($finding->id) ?? new Collection;
            $reasons = $own->filter(fn (ReviewVote $vote): bool => $vote->value === 'down' && $vote->reason !== null)->countBy(fn (ReviewVote $vote): string => (string) $vote->reason)->all();

            $rows[] = [
                ...$this->findingRow($finding),
                'up' => $own->where('value', 'up')->count(),
                'down' => $own->where('value', 'down')->count(),
                'reasons' => $reasons,
                'notes' => ($notes->get($finding->id) ?? new Collection)->map(fn (PrReviewRating $rating): string => Str::limit((string) $rating->note, 300))->values()->all(),
            ];
        }

        usort($rows, fn (array $a, array $b): int => [$b['down'], $a['id']] <=> [$a['down'], $b['id']]);

        return array_slice($rows, 0, self::LIMIT);
    }

    /**
     * @param  Collection<int, PrReviewFinding>  $findings
     * @return list<array<string, mixed>>
     */
    private function findingRows(Collection $findings): array
    {
        return array_slice($findings->map(fn (PrReviewFinding $finding): array => $this->findingRow($finding))->values()->all(), 0, self::LIMIT);
    }

    /**
     * @return array<string, mixed>
     */
    private function findingRow(PrReviewFinding $finding): array
    {
        return [
            'id' => "finding:{$finding->id}",
            'repo' => $finding->repo,
            'pull_request' => "{$finding->repo}#{$finding->pr_number}",
            'severity' => $finding->severity,
            'category' => $finding->category,
            'source' => $finding->source,
            'file' => $finding->file_path,
            'line' => $finding->line_number,
            'body' => Str::limit($finding->body, 400),
        ];
    }

    /**
     * What the deep reviews' proof step made of its candidates, per specialist, and the candidates it refuted.
     *
     * @param  list<string>  $slugs
     * @return array{by_specialist: array<string, array<string, int>>, refuted: list<array<string, mixed>>}
     */
    private function proofOutcomes(array $slugs, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $candidates = PrReviewCandidate::query()->whereHas('review', fn ($query) => $query->whereIn('repo', $slugs))->whereBetween('created_at', [$start, $end])->with('review:id,repo,pr_number')->orderBy('id')->get();
        $bySpecialist = [];

        foreach ($candidates as $candidate) {
            foreach ($candidate->raised_by as $specialist) {
                $bySpecialist[$specialist][$candidate->outcome] = ($bySpecialist[$specialist][$candidate->outcome] ?? 0) + 1;
            }
        }

        return [
            'by_specialist' => $bySpecialist,
            'refuted' => array_slice($candidates->where('outcome', 'refuted')->map(fn (PrReviewCandidate $candidate): array => [
                'id' => "candidate:{$candidate->id}",
                'repo' => $candidate->review?->repo,
                'raised_by' => $candidate->raised_by,
                'severity' => $candidate->severity,
                'category' => $candidate->category,
                'claim' => Str::limit($candidate->claim, 300),
            ])->values()->all(), 0, self::LIMIT),
        ];
    }

    /**
     * @param  list<string>  $slugs
     * @return list<array{id: string, rounds: int}>
     */
    private function rounds(array $slugs, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $counts = PrReview::query()->withoutGlobalScopes()->whereIn('repo', $slugs)->whereBetween('created_at', [$start, $end])->selectRaw('repo, pr_number, count(*) as rounds')->groupBy('repo', 'pr_number')->orderByDesc('rounds')->limit(self::LIMIT)->get();

        return array_values($counts->map(fn (PrReview $review): array => ['id' => "pr:{$review->repo}#{$review->pr_number}", 'rounds' => (int) $review->getAttribute('rounds')])->all());
    }

    /**
     * @param  list<string>  $slugs
     * @return list<array<string, mixed>>
     */
    private function misses(array $slugs, CarbonImmutable $start, CarbonImmutable $end): array
    {
        return array_slice($this->misses->between($slugs, $start, $end)->map(fn (PrTeammateReviewThread $thread): array => [
            'id' => "miss:{$thread->id}",
            'repo' => $thread->repo,
            'pull_request' => "{$thread->repo}#{$thread->pr_number}",
            'file' => $thread->file_path,
            'line' => $thread->line_number,
            'asked_for_changes' => $thread->review_state === 'changes_requested',
            'comment' => Str::limit($thread->body, 400),
        ])->values()->all(), 0, self::LIMIT);
    }

    /**
     * The suggestions an admin applied in the last twelve weeks and what they did, so the run can suggest undoing one.
     *
     * @return list<array<string, mixed>>
     */
    private function applied(CarbonImmutable $end): array
    {
        $rows = [];

        foreach (ReviewTuningSuggestion::query()->where('state', 'applied')->where('applied_at', '>=', $end->subWeeks(12))->orderBy('id')->get() as $suggestion) {
            $outcome = $this->metrics->outcomeOf($suggestion, $this->metrics->repositoriesOf($suggestion), $end);

            $rows[] = [
                'id' => "suggestion:{$suggestion->id}",
                'scope' => $suggestion->scope,
                'kind' => $suggestion->kind,
                'title' => $suggestion->title,
                'change' => $suggestion->change,
                'applied_at' => $suggestion->applied_at?->toIso8601String(),
                'before' => $outcome['before'] ?? null,
                'after' => $outcome['after'] ?? null,
                'verdict' => $outcome['verdict'] ?? 'measuring',
            ];
        }

        return $rows;
    }

    /**
     * The settings and prompt texts a suggestion would change.
     *
     * @param  list<string>  $slugs
     * @return array<string, mixed>
     */
    private function current(array $slugs): array
    {
        $resolver = app(PromptResolver::class);
        $prompts = [];

        foreach (self::PROMPTS as $slug) {
            $stored = Prompt::query()->where('slug', $slug)->first();
            $prompts[$slug] = $stored !== null && $stored->is_customized && trim((string) $stored->content) !== '' ? (string) $stored->content : $resolver->fileContent($slug);
        }

        return [
            'deep_review' => $this->settings->global(),
            'repository_overrides' => Repository::query()->whereIn('slug', $slugs)->whereNotNull('pr_review_deep_overrides')->get()->mapWithKeys(fn (Repository $repository): array => [$repository->slug => $repository->pr_review_deep_overrides])->all(),
            'prompts' => $prompts,
        ];
    }

    /**
     * What the prompt of the task is told about the file.
     *
     * @return array{promptSlugs: list<array{slug: string, label: string}>, specialists: list<string>}
     */
    public function promptData(): array
    {
        return [
            'promptSlugs' => array_map(fn (string $slug): array => ['slug' => $slug, 'label' => PromptDefinitions::for($slug)['label']], self::PROMPTS),
            'specialists' => array_keys($this->settings->defaults()['specialists']),
        ];
    }
}
