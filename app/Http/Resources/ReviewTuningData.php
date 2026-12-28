<?php

namespace App\Http\Resources;

use App\Jobs\Repositories\OpenReviewExcludesPullRequestJob;
use App\Jobs\Repositories\OpenReviewRulePullRequestJob;
use App\Models\ActionRun;
use App\Models\Repository;
use App\Models\ReviewTuningSuggestion;
use App\Services\DeepReview\DeepReviewSettings;
use App\Services\ReviewTuning\ReviewTuningMetrics;
use App\Services\ReviewTuning\ReviewTuningSuggestions;
use Illuminate\Support\Collection;

/**
 * What an admin sees on the Suggestions tab of the PR reviews page: the suggestions waiting for an answer and the ones
 * already applied, with how each did. The array shapes are the source of truth for `ReviewTuning` in
 * `resources/js/types/prReviews.ts`.
 *
 * `diff` is the change as lines the card shows: for a prompt each edit's old and new text, for settings the value now and
 * the value after, for path filters the patterns that are added. A prompt
 * suggestion with `addsRepositoryRule` goes to one repository's `.yak/AGENTS.md`, and its diff is that rule.
 *
 * @phpstan-import-type AreaMetrics from ReviewTuningMetrics
 *
 * @phpstan-type SuggestionRow array{
 *     id: int,
 *     scope: string,
 *     kind: string,
 *     title: string,
 *     why: string,
 *     evidence: list<string>,
 *     diff: list<array{label: string, before: string|null, after: string}>,
 *     promptSlug: string|null,
 *     canPrefillPrompt: bool,
 *     addsRepositoryRule: bool,
 *     isLockedByFile: bool,
 *     undoes: string|null,
 *     pullRequest: array{status: 'pending'|'done'|'failed', message: string|null, url: string|null}|null,
 * }
 * @phpstan-type AppliedRow array{
 *     id: int,
 *     scope: string,
 *     kind: string,
 *     title: string,
 *     appliedAt: string,
 *     appliedBy: string|null,
 *     state: string,
 *     before: AreaMetrics|null,
 *     after: AreaMetrics|null,
 *     pullRequestUrl: string|null,
 *     verdict: 'helping'|'worse'|'measuring',
 * }
 */
final class ReviewTuningData
{
    /**
     * @return array{suggestions: list<SuggestionRow>, applied: list<AppliedRow>}
     */
    public static function forAdmin(): array
    {
        $suggestions = app(ReviewTuningSuggestions::class);
        $new = $suggestions->visible()->new()->with('reverts:id,title')->orderByDesc('id')->get();
        $repositories = Repository::query()->whereIn('slug', $new->pluck('scope')->unique()->all())->get()->keyBy('slug');

        $rows = [];

        foreach ($new as $suggestion) {
            $rows[] = self::row($suggestion, $repositories->get($suggestion->scope), $suggestions);
        }

        return ['suggestions' => $rows, 'applied' => self::applied()];
    }

    /**
     * @return SuggestionRow
     */
    private static function row(ReviewTuningSuggestion $suggestion, ?Repository $repository, ReviewTuningSuggestions $suggestions): array
    {
        $isFileSet = $suggestion->kind === 'path_excludes' && $repository !== null && $suggestions->isLockedByFile($repository);
        $rule = $repository === null ? null : $suggestions->repositoryRule($suggestion);
        $kind = match (true) {
            $isFileSet => OpenReviewExcludesPullRequestJob::kindFor($suggestion),
            $rule !== null => OpenReviewRulePullRequestJob::kindFor($suggestion),
            default => null,
        };
        $run = $kind === null || $repository === null ? null : (ActionRunData::forKinds($repository, [$kind], 10)[$kind] ?? null);

        return [
            'id' => $suggestion->id,
            'scope' => $suggestion->scope,
            'kind' => $suggestion->kind,
            'title' => $suggestion->title,
            'why' => $suggestion->why,
            'evidence' => $suggestion->evidence,
            'diff' => $rule === null ? self::diff($suggestion, $repository, $suggestions) : [['label' => 'New rule in .yak/AGENTS.md', 'before' => null, 'after' => $rule]],
            'promptSlug' => $suggestion->kind === 'prompt' ? (string) ($suggestion->change['prompt'] ?? '') : null,
            'canPrefillPrompt' => $suggestion->kind === 'prompt' && $suggestions->proposedPrompt($suggestion) !== null,
            'addsRepositoryRule' => $rule !== null,
            'isLockedByFile' => $isFileSet,
            'undoes' => $suggestion->reverts?->title,
            'pullRequest' => $run === null ? null : ['status' => $run['status'], 'message' => $run['message'], 'url' => is_string($run['result']['url'] ?? null) ? $run['result']['url'] : null],
        ];
    }

    /**
     * @return list<array{label: string, before: string|null, after: string}>
     */
    private static function diff(ReviewTuningSuggestion $suggestion, ?Repository $repository, ReviewTuningSuggestions $suggestions): array
    {
        if ($suggestion->kind === 'prompt') {
            return array_values(array_map(fn (array $edit): array => ['label' => 'Prompt text', 'before' => (string) $edit['find'], 'after' => (string) $edit['replace']], (array) ($suggestion->change['edits'] ?? [])));
        }

        if ($suggestion->kind === 'path_excludes') {
            $already = $repository === null ? [] : $repository->storedSettings()->reviewPathExcludes() ?? (array) config('yak.pr_review.default_path_excludes', []);

            return array_values(array_map(fn (string $pattern): array => ['label' => 'Skip paths', 'before' => in_array($pattern, $already, true) ? $pattern : null, 'after' => $pattern], array_map(strval(...), (array) ($suggestion->change['patterns'] ?? []))));
        }

        $now = app(DeepReviewSettings::class)->resolve($repository);
        $values = (array) ($suggestion->change['values'] ?? []);
        $rows = [];

        foreach (['large_change_lines', 'risk_trigger'] as $key) {
            if (array_key_exists($key, $values)) {
                $rows[] = ['label' => $key === 'risk_trigger' ? 'Risk concerns start a deep review' : 'Large change threshold', 'before' => self::show($now[$key]), 'after' => self::show($values[$key])];
            }
        }

        foreach ((array) ($values['specialists'] ?? []) as $name => $specialist) {
            foreach ((array) $specialist as $key => $value) {
                $rows[] = ['label' => ucfirst((string) $name) . ' ' . str_replace('_', ' ', (string) $key), 'before' => self::show($now['specialists'][$name][$key] ?? null), 'after' => self::show($value)];
            }
        }

        return $rows;
    }

    private static function show(mixed $value): string
    {
        return is_bool($value) ? ($value ? 'on' : 'off') : (string) $value;
    }

    /**
     * @return list<AppliedRow>
     */
    private static function applied(): array
    {
        $metrics = app(ReviewTuningMetrics::class);
        /** @var Collection<int, ReviewTuningSuggestion> $applied */
        $applied = app(ReviewTuningSuggestions::class)->visible()->whereIn('state', ['applied', 'reverted'])->with('appliedBy:id,name')->orderByDesc('applied_at')->limit(50)->get();
        $kinds = $applied->flatMap(fn (ReviewTuningSuggestion $suggestion): array => [OpenReviewExcludesPullRequestJob::kindFor($suggestion), OpenReviewRulePullRequestJob::kindFor($suggestion)]);
        $runs = ActionRun::query()->whereIn('kind', $kinds)->where('status', 'done')->get()->keyBy('kind');
        $rows = [];

        foreach ($applied as $suggestion) {
            $run = $runs->get(OpenReviewRulePullRequestJob::kindFor($suggestion)) ?? $runs->get(OpenReviewExcludesPullRequestJob::kindFor($suggestion));
            $url = $run->result['url'] ?? null;
            $outcome = $metrics->outcomeOf($suggestion, $metrics->repositoriesOf($suggestion));

            $rows[] = [
                'id' => $suggestion->id,
                'scope' => $suggestion->scope,
                'kind' => $suggestion->kind,
                'title' => $suggestion->title,
                'appliedAt' => $suggestion->applied_at?->toIso8601String() ?? '',
                'appliedBy' => $suggestion->appliedBy?->name,
                'state' => $suggestion->state,
                'before' => $outcome['before'] ?? null,
                'after' => $outcome['after'] ?? null,
                'pullRequestUrl' => is_string($url) ? $url : null,
                'verdict' => $outcome['verdict'] ?? 'measuring',
            ];
        }

        return $rows;
    }
}
