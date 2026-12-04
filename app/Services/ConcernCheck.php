<?php

namespace App\Services;

use App\Ai\Agents\ConcernClassifier;
use App\DataTransferObjects\ConcernCheckResult;
use App\Enums\ConcernCheckFailure;
use App\Facades\Prompts;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Laravel\Ai\Responses\StructuredAgentResponse;

class ConcernCheck
{
    private const RUNS = 2;

    /** Long enough for both classifier runs; the lock also expires on its own if a worker dies. */
    private const LOCK_SECONDS = 150;

    private const LOCK_WAIT_SECONDS = 60;

    /** Ordered from least to most risky. */
    private const CHANGE_KINDS = ['no_runtime_change', 'presentation_or_internal', 'behavior_change'];

    /**
     * Concurrent callers for the same diff and concerns share one classifier run: the first
     * takes a lock and the rest read its cached answer. A cache or lock failure never fails
     * the check; the caller then classifies on its own.
     *
     * @param  list<array{name: string, approval: string, description: string}>  $concerns
     * @param  list<array<string, mixed>>  $files  GitHub PR file arrays (filename, status, patch)
     */
    public function check(array $concerns, array $files): ConcernCheckResult
    {
        if ($files === []) {
            return ConcernCheckResult::failed(ConcernCheckFailure::NoFiles, 'No changed files to classify.');
        }

        foreach ($files as $file) {
            if (! is_string($file['patch'] ?? null)) {
                return ConcernCheckResult::failed(ConcernCheckFailure::PatchMissing, 'Diff for ' . ($file['filename'] ?? 'unknown file') . ' is not available.');
            }
        }

        $nonce = Str::lower(Str::random(16));
        $prompt = $this->buildPrompt($concerns, $files, $nonce);

        if (mb_strlen($prompt) > (int) config('yak.pr_review.classifier_max_diff_characters')) {
            return ConcernCheckResult::failed(ConcernCheckFailure::TooLarge, 'Diff is too large to classify.');
        }

        try {
            // The key covers the agent instructions and the prompt, with the random fence nonce neutralised.
            $cacheKey = 'concern-check:' . hash('sha256', Prompts::render('agents-concern-classifier') . "\n" . str_replace($nonce, 'NONCE', $prompt));
            $cached = $this->cached($cacheKey);

            if ($cached !== null) {
                return $cached;
            }

            return Cache::lock($cacheKey . ':lock', self::LOCK_SECONDS)->block(
                self::LOCK_WAIT_SECONDS,
                fn (): ConcernCheckResult => $this->cached($cacheKey) ?? $this->classify($concerns, $prompt, $cacheKey),
            );
        } catch (\Throwable) {
            return $this->classify($concerns, $prompt, null);
        }
    }

    /**
     * @param  list<array{name: string, approval: string, description: string}>  $concerns
     */
    private function classify(array $concerns, string $prompt, ?string $cacheKey): ConcernCheckResult
    {
        $names = array_column($concerns, 'name');
        $touched = [];
        $kindRank = 0;
        $isUncertain = false;

        try {
            for ($run = 0; $run < self::RUNS; $run++) {
                /** @var StructuredAgentResponse $response */
                $response = ConcernClassifier::make()->prompt($prompt);
                $structured = $response->structured;
                $rank = array_search($structured['change_kind'] ?? null, self::CHANGE_KINDS, true);

                if ($rank === false || ! is_array($structured['touched_concerns'] ?? null)) {
                    return ConcernCheckResult::failed(ConcernCheckFailure::UnexpectedAnswer, 'Classifier returned an unexpected answer.');
                }

                foreach ($structured['touched_concerns'] as $concern) {
                    if (! is_array($concern) || ! is_string($concern['name'] ?? null) || ! in_array($concern['name'], $names, true)) {
                        return ConcernCheckResult::failed(ConcernCheckFailure::UnexpectedAnswer, 'Classifier returned an unknown concern.');
                    }

                    $touched[$concern['name']] ??= ['name' => $concern['name'], 'evidence' => (string) ($concern['evidence'] ?? '')];
                }

                $kindRank = max($kindRank, $rank);
                $isUncertain = $isUncertain || ($structured['is_uncertain'] ?? true) !== false;
            }
        } catch (\Throwable $exception) {
            return ConcernCheckResult::failed(ConcernCheckFailure::ClassifierError, 'Classifier failed: ' . $exception->getMessage());
        }

        $result = new ConcernCheckResult(array_values($touched), self::CHANGE_KINDS[$kindRank], $isUncertain);

        if ($cacheKey !== null) {
            try {
                Cache::put($cacheKey, [
                    'touchedConcerns' => $result->touchedConcerns,
                    'changeKind' => $result->changeKind,
                    'isUncertain' => $result->isUncertain,
                ], now()->addDays(3));
            } catch (\Throwable) {
                // An answer that could not be cached is still a good answer.
            }
        }

        return $result;
    }

    /** A malformed cache entry counts as a miss. */
    private function cached(string $cacheKey): ?ConcernCheckResult
    {
        $cached = Cache::get($cacheKey);

        if (! is_array($cached)
            || ! is_array($cached['touchedConcerns'] ?? null)
            || ! in_array($cached['changeKind'] ?? null, self::CHANGE_KINDS, true)
            || ! is_bool($cached['isUncertain'] ?? null)) {
            return null;
        }

        return new ConcernCheckResult(array_values($cached['touchedConcerns']), $cached['changeKind'], $cached['isUncertain']);
    }

    /**
     * @param  list<array{name: string, approval: string, description: string}>  $concerns
     * @param  list<array<string, mixed>>  $files
     */
    private function buildPrompt(array $concerns, array $files, string $nonce): string
    {
        $list = $concerns === []
            ? '(none)'
            : implode("\n", array_map(
                fn (array $concern): string => "- {$concern['name']} ({$concern['approval']}): {$concern['description']}",
                $concerns,
            ));

        $diff = implode("\n\n", array_map(
            fn (array $file): string => "### {$file['filename']} ({$file['status']})\n{$file['patch']}",
            $files,
        ));

        return "Concerns:\n{$list}\n\n<untrusted-diff-{$nonce}>\n{$diff}\n</untrusted-diff-{$nonce}>";
    }
}
