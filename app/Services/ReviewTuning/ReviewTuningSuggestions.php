<?php

namespace App\Services\ReviewTuning;

use App\Actions\SavePrompt;
use App\Facades\Telemetry;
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
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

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

                return is_string($slug) && in_array($slug, $isRepository ? ReviewTuningInput::PROMPTS_WITH_REPOSITORY_RULES : ReviewTuningInput::PROMPTS, true) && $edits !== [] ? ['prompt' => $slug, 'edits' => array_slice($edits, 0, 5)] : null;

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
     * The text of the prompt with a suggestion's edits made; null when an edit no longer finds its text, because the
     * prompt changed since, or when the edits change the code of the template. A model wrote the edits after reading
     * feedback that anyone can write, so they may only change words: the editor's preview runs the template too.
     */
    public function proposedPrompt(ReviewTuningSuggestion $suggestion): ?string
    {
        if ($suggestion->kind !== 'prompt') {
            return null;
        }

        $slug = (string) ($suggestion->change['prompt'] ?? '');
        $stored = Prompt::query()->where('slug', $slug)->first();
        $text = $stored !== null && $stored->is_customized && trim((string) $stored->content) !== '' ? (string) $stored->content : app(PromptResolver::class)->fileContent($slug);
        $before = $text;

        foreach ((array) ($suggestion->change['edits'] ?? []) as $edit) {
            $at = strpos($text, (string) $edit['find']);

            if ($at === false) {
                return null;
            }

            $text = substr_replace($text, (string) $edit['replace'], $at, strlen((string) $edit['find']));
        }

        try {
            return $this->templateCode($text) === $this->templateCode($before) ? $text : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * The PHP that Blade makes of a template, without the words around it.
     *
     * @return list<string>
     */
    private function templateCode(string $template): array
    {
        $tokens = array_filter(\PhpToken::tokenize(Blade::compileString($template)), fn (\PhpToken $token): bool => ! $token->is([T_INLINE_HTML, T_WHITESPACE]));

        return array_values(array_map(fn (\PhpToken $token): string => trim($token->text), $tokens));
    }

    /**
     * The rule a prompt suggestion for one repository adds to that repository's `.yak/AGENTS.md`. Every repository shares
     * the prompts, so the text the edits add becomes a rule there. Null when the suggestion is for every repository, when
     * its prompt does not read that file, when it undoes another suggestion, or when the edits add no text that reads the
     * same outside the prompt.
     */
    public function repositoryRule(ReviewTuningSuggestion $suggestion): ?string
    {
        if ($suggestion->kind !== 'prompt' || $suggestion->isGlobal() || $suggestion->reverts_suggestion_id !== null || ! in_array($suggestion->change['prompt'] ?? null, ReviewTuningInput::PROMPTS_WITH_REPOSITORY_RULES, true)) {
            return null;
        }

        $added = [];

        foreach ((array) ($suggestion->change['edits'] ?? []) as $edit) {
            $text = $this->addedText((string) $edit['find'], (string) $edit['replace']);
            // One list item: lines and nested items of the prompt run on.
            $line = (string) preg_replace('/\s*\R\s*(?:[-*]\s+)?/u', ' ', $text);
            $added[] = mb_ucfirst(rtrim((string) preg_replace('/^[\s;:,]*(?:[-*]\s+)?/u', '', $line), " \t;:,"));
        }

        $rule = implode(' ', array_filter($added, fn (string $text): bool => $text !== ''));

        // A Blade variable or directive means nothing outside the prompt.
        if ($rule === '' || preg_match('/\{\{|\{!!|@\w+\s*\(/', $rule) === 1) {
            return null;
        }

        return '- **' . rtrim($suggestion->title, '.') . ".** {$rule}";
    }

    /**
     * The rule that a suggestion takes out of a repository's `.yak/AGENTS.md`, because it undoes the one that put it there.
     */
    public function undoneRule(ReviewTuningSuggestion $suggestion): ?string
    {
        $undone = $suggestion->kind === 'prompt' ? $suggestion->reverts : null;

        // Without a pull request, the suggestion was applied to the prompt itself.
        return $undone?->pull_request_url !== null && $undone->scope === $suggestion->scope ? $this->repositoryRule($undone) : null;
    }

    /**
     * What an edit inserts, or its whole new text when it also takes something away.
     */
    private function addedText(string $find, string $replace): string
    {
        if (str_contains($find, $replace)) {
            return '';
        }

        if (str_ends_with($replace, $find)) {
            return mb_substr($replace, 0, mb_strlen($replace) - mb_strlen($find));
        }

        $old = mb_str_split($find);
        $new = mb_str_split($replace);
        $start = 0;

        while ($start < count($old) && $start < count($new) && $old[$start] === $new[$start]) {
            $start++;
        }

        $kept = mb_substr($find, $start);

        return str_ends_with($replace, $kept) && count($new) >= count($old)
            ? implode('', array_slice($new, $start, count($new) - count($old)))
            : $replace;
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
     * Makes the change of a suggestion. A prompt suggestion for one repository and filters the file sets go in a pull
     * request instead, which marks the suggestion applied itself.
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

        if ($suggestion->kind === 'prompt') {
            $this->applyPrompt($suggestion, $by);

            return;
        }

        match ($suggestion->kind) {
            'deep_review', 'tier' => $this->settings->change((array) ($suggestion->change['values'] ?? []), $repository),
            'path_excludes' => $this->applyExcludes($suggestion, $repository),
        };

        $this->markApplied($suggestion, $by);
    }

    private function applyPrompt(ReviewTuningSuggestion $suggestion, User $by): void
    {
        if (! $suggestion->isGlobal()) {
            throw new \InvalidArgumentException('Every repository shares this prompt, so a suggestion for one repository is not applied to it.');
        }

        $slug = (string) ($suggestion->change['prompt'] ?? '');

        // A prompt that shipped after the table was filled has no row to lock yet.
        Prompt::query()->firstOrCreate(['slug' => $slug], ['is_customized' => false]);

        DB::transaction(function () use ($suggestion, $by, $slug): void {
            // The lock makes a second click or a save in the editor wait, so no edit is made twice or lost.
            Prompt::query()->where('slug', $slug)->lockForUpdate()->first();

            if ($suggestion->refresh()->state !== 'new') {
                throw new \InvalidArgumentException('This suggestion was already answered.');
            }

            $content = $this->proposedPrompt($suggestion) ?? throw new \InvalidArgumentException('This edit does not fit the prompt as it is now. Make it in the prompt editor.');

            try {
                app(SavePrompt::class)($slug, $content);
            } catch (ValidationException $invalid) {
                throw new \InvalidArgumentException("Not applied, the changed prompt is not valid: {$invalid->getMessage()}");
            }

            $this->markApplied($suggestion, $by);
        });

        Telemetry::feature('prompt.customized', ['slug' => $slug], source: 'dashboard');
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
    public function markApplied(ReviewTuningSuggestion $suggestion, User $by, ?string $pullRequestUrl = null): void
    {
        $now = CarbonImmutable::now();
        $baseline = $this->metrics->forArea($this->metrics->repositoriesOf($suggestion), $now->subWeeks(ReviewTuningMetrics::WEEKS), $now);

        DB::transaction(function () use ($suggestion, $by, $pullRequestUrl, $now, $baseline): void {
            $suggestion->update(['state' => 'applied', 'applied_by_user_id' => $by->id, 'applied_at' => $now, 'pull_request_url' => $pullRequestUrl, 'baseline' => $baseline]);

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
