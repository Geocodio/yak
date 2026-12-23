<?php

namespace App\Services\ReviewTuning;

use App\Models\Prompt;
use App\Models\Repository;
use App\Models\ReviewTuningSuggestion;
use App\Models\User;
use App\Models\YakTask;
use App\Services\DeepReview\DeepReviewSettings;
use App\Services\PromptResolver;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Reads the suggestions the weekly check returns, keeps them, and makes the change a suggestion proposes when an
 * admin applies it. Nothing here runs without an admin, except reading and storing.
 */
final class ReviewTuningSuggestions
{
    private const EVIDENCE_ID = '/^(finding|candidate|miss|pr|suggestion):[\w#\/.\-]{1,120}$/';

    /** The most suggestions one run keeps. */
    private const MAX = 8;

    public function __construct(
        private readonly DeepReviewSettings $settings,
        private readonly ReviewTuningMetrics $metrics,
    ) {}

    /**
     * Keeps the suggestions of a finished run. A suggestion that breaks the rules is dropped and logged; the rest are
     * kept, so one bad item does not lose the week.
     *
     * @return Collection<int, ReviewTuningSuggestion>
     *
     * @throws \RuntimeException when the output is not the JSON object the prompt asks for
     */
    public function store(YakTask $task, string $output): Collection
    {
        $items = $this->decode($output);
        $slugs = Repository::query()->pluck('slug')->map(fn (mixed $slug): string => (string) $slug)->all();
        $stored = new Collection;

        foreach (array_slice($items, 0, self::MAX) as $index => $item) {
            $suggestion = is_array($item) ? $this->normalize($item, $slugs) : null;

            if ($suggestion === null) {
                Log::channel('yak')->warning('A review tuning suggestion was dropped', ['task_id' => $task->id, 'index' => $index]);

                continue;
            }

            $stored->push(ReviewTuningSuggestion::query()->create([...$suggestion, 'yak_task_id' => $task->id, 'state' => 'new']));
        }

        return $stored;
    }

    /**
     * @return list<mixed>
     *
     * @throws \RuntimeException
     */
    private function decode(string $output): array
    {
        $json = trim($output);

        if (preg_match('/```json\s*(.*?)\s*```/s', $json, $match) === 1) {
            $json = $match[1];
        }

        try {
            $data = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \RuntimeException('The suggestions are not valid JSON: ' . $e->getMessage());
        }

        if (! is_array($data) || ! isset($data['suggestions']) || ! is_array($data['suggestions']) || ! array_is_list($data['suggestions'])) {
            throw new \RuntimeException('The answer must be an object with a "suggestions" list.');
        }

        return $data['suggestions'];
    }

    /**
     * @param  array<mixed>  $item
     * @param  array<int, string>  $slugs  the repositories that exist
     * @return array{scope: string, kind: string, title: string, why: string, change: array<string, mixed>, evidence: list<string>, reverts_suggestion_id: int|null}|null
     */
    private function normalize(array $item, array $slugs): ?array
    {
        $scope = $item['scope'] ?? null;
        $kind = $item['kind'] ?? null;
        $title = trim((string) ($item['title'] ?? ''));
        $why = trim((string) ($item['why'] ?? ''));
        $evidence = array_values(array_unique(array_filter((array) ($item['evidence'] ?? []), fn (mixed $id): bool => is_string($id) && preg_match(self::EVIDENCE_ID, $id) === 1)));

        if (! is_string($scope) || ($scope !== ReviewTuningSuggestion::SCOPE_GLOBAL && ! in_array($scope, $slugs, true))
            || ! is_string($kind) || ! in_array($kind, ReviewTuningSuggestion::KINDS, true)
            || $title === '' || $why === '' || $evidence === []) {
            return null;
        }

        $change = $this->change($kind, $scope, is_array($item['change'] ?? null) ? $item['change'] : []);

        if ($change === null) {
            return null;
        }

        $reverts = isset($item['reverts']) && is_numeric($item['reverts']) && ReviewTuningSuggestion::query()->where('state', 'applied')->whereKey((int) $item['reverts'])->exists() ? (int) $item['reverts'] : null;

        return ['scope' => $scope, 'kind' => $kind, 'title' => mb_substr($title, 0, 120), 'why' => mb_substr($why, 0, 3000), 'change' => $change, 'evidence' => $evidence, 'reverts_suggestion_id' => $reverts];
    }

    /**
     * @param  array<mixed>  $change
     * @return array<string, mixed>|null
     */
    private function change(string $kind, string $scope, array $change): ?array
    {
        $isRepository = $scope !== ReviewTuningSuggestion::SCOPE_GLOBAL;

        switch ($kind) {
            case 'prompt':
                $slug = $change['prompt'] ?? null;
                $edits = [];

                foreach ((array) ($change['edits'] ?? []) as $edit) {
                    if (is_array($edit) && is_string($edit['find'] ?? null) && $edit['find'] !== '' && is_string($edit['replace'] ?? null)) {
                        $edits[] = ['find' => $edit['find'], 'replace' => $edit['replace']];
                    }
                }

                return is_string($slug) && in_array($slug, ReviewTuningInput::PROMPTS, true) && $edits !== [] ? ['prompt' => $slug, 'edits' => array_slice($edits, 0, 5)] : null;

            case 'path_excludes':
                $patterns = array_values(array_unique(array_filter(array_map(fn (mixed $pattern): string => is_string($pattern) ? trim($pattern) : '', (array) ($change['patterns'] ?? [])), fn (string $pattern): bool => $pattern !== '' && mb_strlen($pattern) <= 200)));

                return $isRepository && $patterns !== [] ? ['patterns' => array_slice($patterns, 0, 20)] : null;

            default:
                $values = $this->settings->normalize(is_array($change['values'] ?? null) ? $change['values'] : [], $isRepository);
                // A deep review suggestion changes how specialists run; a tier one changes when a change is deep reviewed.
                $kept = $kind === 'tier'
                    ? array_intersect_key($values, ['large_change_lines' => true, 'risk_trigger' => true])
                    : array_intersect_key($values, ['specialists' => true]);

                return $kept === [] ? null : ['values' => $kept];
        }
    }

    /**
     * The text of the prompt with a suggestion's edits made, for the prompt editor to open with; null when an edit
     * no longer finds its text, because the prompt changed since the suggestion was made.
     */
    public function proposedPrompt(ReviewTuningSuggestion $suggestion): ?string
    {
        if ($suggestion->kind !== 'prompt') {
            return null;
        }

        $slug = (string) ($suggestion->change['prompt'] ?? '');
        $stored = Prompt::query()->where('slug', $slug)->first();
        $text = $stored !== null && $stored->is_customized && trim((string) $stored->content) !== '' ? (string) $stored->content : app(PromptResolver::class)->fileContent($slug);

        foreach ((array) ($suggestion->change['edits'] ?? []) as $edit) {
            $at = strpos($text, (string) $edit['find']);

            if ($at === false) {
                return null;
            }

            $text = substr_replace($text, (string) $edit['replace'], $at, strlen((string) $edit['find']));
        }

        return $text;
    }

    /**
     * The suggestions that the signed-in person may read: the ones for every repository, and the ones for a repository they can open.
     *
     * @return Builder<ReviewTuningSuggestion>
     */
    public function visible(): Builder
    {
        return ReviewTuningSuggestion::query()->where(fn (Builder $open) => $open
            ->where('scope', ReviewTuningSuggestion::SCOPE_GLOBAL)
            ->orWhereIn('scope', Repository::query()->select('slug')));
    }

    public function repositoryOf(ReviewTuningSuggestion $suggestion): ?Repository
    {
        return $suggestion->isGlobal() ? null : Repository::query()->where('slug', $suggestion->scope)->first();
    }

    /**
     * Whether the repository's `.yak/config.yml` sets the path filters, so they change through a pull request.
     */
    public function isLockedByFile(Repository $repository): bool
    {
        $config = $repository->storedSettings()->snapshot->data('config.yml');

        return is_array($config) && isset($config['review']['exclude_paths']);
    }

    /**
     * The filters of a repository with a suggestion's patterns added; the defaults stand in when it has none of its own.
     *
     * @return list<string>
     */
    public function excludesWith(Repository $repository, ReviewTuningSuggestion $suggestion): array
    {
        $current = $repository->storedSettings()->reviewPathExcludes() ?? (array) config('yak.pr_review.default_path_excludes', []);

        return array_values(array_unique([...array_map(strval(...), $current), ...array_map(strval(...), (array) ($suggestion->change['patterns'] ?? []))]));
    }

    /**
     * Makes the change of a `deep_review`, `tier` or unlocked `path_excludes` suggestion. A prompt is changed in the
     * prompt editor, and filters the file sets in a pull request, which mark the suggestion applied themselves.
     *
     * @throws \InvalidArgumentException when the suggestion is not one that applies here
     */
    public function apply(ReviewTuningSuggestion $suggestion, User $by): void
    {
        if ($suggestion->state !== 'new') {
            throw new \InvalidArgumentException('This suggestion was already answered.');
        }

        $repository = $this->repositoryOf($suggestion);

        if (! $suggestion->isGlobal() && $repository === null) {
            throw new \InvalidArgumentException("The repository {$suggestion->scope} no longer exists.");
        }

        match ($suggestion->kind) {
            'deep_review', 'tier' => $this->settings->change((array) ($suggestion->change['values'] ?? []), $repository),
            'path_excludes' => $this->applyExcludes($suggestion, $repository),
            default => throw new \InvalidArgumentException('Apply this suggestion in the prompt editor.'),
        };

        $this->markApplied($suggestion, $by);
    }

    private function applyExcludes(ReviewTuningSuggestion $suggestion, ?Repository $repository): void
    {
        if ($repository === null || $this->isLockedByFile($repository)) {
            throw new \InvalidArgumentException('The path filters of this repository are set in .yak/config.yml.');
        }

        $repository->update(['pr_review_path_excludes' => $this->excludesWith($repository, $suggestion)]);
    }

    /**
     * Records that an admin applied the suggestion, with how its area did over the four weeks before, and settles the
     * suggestion it undoes.
     */
    public function markApplied(ReviewTuningSuggestion $suggestion, User $by): void
    {
        $now = CarbonImmutable::now();
        $baseline = $this->metrics->forArea($this->metrics->repositoriesOf($suggestion), $now->subWeeks(ReviewTuningMetrics::WEEKS), $now);

        DB::transaction(function () use ($suggestion, $by, $now, $baseline): void {
            $suggestion->update(['state' => 'applied', 'applied_by_user_id' => $by->id, 'applied_at' => $now, 'baseline' => $baseline]);

            if ($suggestion->reverts_suggestion_id !== null) {
                ReviewTuningSuggestion::query()->whereKey($suggestion->reverts_suggestion_id)->update(['state' => 'reverted', 'reverted_at' => $now]);
            }
        });
    }

    public function dismiss(ReviewTuningSuggestion $suggestion, User $by): void
    {
        if ($suggestion->state !== 'new') {
            throw new \InvalidArgumentException('This suggestion was already answered.');
        }

        $suggestion->update(['state' => 'dismissed', 'dismissed_by_user_id' => $by->id, 'dismissed_at' => now()]);
    }
}
