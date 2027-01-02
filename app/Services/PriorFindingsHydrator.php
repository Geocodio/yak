<?php

namespace App\Services;

use App\Channels\GitHub\AppService as GitHubAppService;
use App\DataTransferObjects\ParsedPriorFinding;
use App\Models\PrReviewComment;
use App\Models\PrReviewFinding;
use Illuminate\Support\Facades\Log;

class PriorFindingsHydrator
{
    public function __construct(private readonly GitHubAppService $github) {}

    /**
     * Return prior unresolved findings ready to be inlined into the
     * incremental review prompt. An empty array means "skip the
     * Prior findings section entirely" — either there are none, or
     * the GraphQL fetch failed.
     *
     * @param  array<int, string>  $changedFiles
     * @param  bool  $includeResolved  Keep findings whose thread is resolved; approval rounds need every stored finding
     * @param  \Closure(string): ?string|null  $readFileAtHead  Reads a file at the reviewed commit; it tells a won't-fix finding whose lines changed from one that did not
     * @return array<int, array{comment_id: int, file: string, line: int, severity: string, category: string, body: string, file_changed_in_this_push: bool, already_answered?: true, has_no_thread?: true}> a finding without a comment has its own id, negated, as `comment_id`
     */
    public function hydrate(string $repoSlug, int $prNumber, string $prUrl, array $changedFiles, bool $includeResolved = false, ?\Closure $readFileAtHead = null): array
    {
        $installationId = (int) config('yak.channels.github.installation_id');

        $resolvedCommentIds = [];
        if (! $includeResolved) {
            try {
                $threads = $this->github->listReviewThreads($installationId, $repoSlug, $prNumber);
            } catch (\Throwable $e) {
                Log::warning('PriorFindingsHydrator: GraphQL fetch failed, dropping prior-findings section', [
                    'pr_url' => $prUrl,
                    'error' => $e->getMessage(),
                ]);

                return [];
            }

            foreach ($threads as $thread) {
                if (! $thread['is_resolved']) {
                    continue;
                }
                foreach ($thread['comment_database_ids'] as $cid) {
                    $resolvedCommentIds[$cid] = true;
                }
            }
        }

        $changedSet = array_flip($changedFiles);
        $cap = (int) config('yak.pr_review.max_prior_findings');

        // Re-present every row that is still open: undecided, UNTOUCHED (the
        // file may now have changed) or STILL_OUTSTANDING (a later push may
        // solve it). FIXED / WITHDRAWN are sticky decisions, even if the
        // reply API failed: RunYakReviewJob sends the pending_reply itself.
        // A finding an address turn already answered is shown again until a review has confirmed it (a fixed one),
        // and a won't-fix one when its lines changed.
        $comments = PrReviewComment::query()
            ->whereHas('review', fn ($q) => $q->where('pr_url', $prUrl))
            ->where(fn ($q) => $q
                ->where(fn ($open) => $open
                    ->whereNull('resolution_reply_github_id')
                    ->where(fn ($status) => $status
                        ->whereNull('resolution_status')
                        ->orWhere('resolution_status', ParsedPriorFinding::STATUS_UNTOUCHED)
                    )
                )
                ->orWhere(fn ($fixed) => $fixed
                    ->where('resolution_status', ParsedPriorFinding::STATUS_FIXED)
                    ->whereNotNull('resolution_reply_github_id')
                    ->whereNull('resolved_in_review_id')
                )
                ->orWhereIn('resolution_status', [ParsedPriorFinding::STATUS_STILL_OUTSTANDING, PrReviewFinding::STATUS_WONT_FIX])
            )
            ->orderBy('created_at')
            ->get();

        $findings = PrReviewFinding::query()->whereIn('pr_review_comment_id', $comments->pluck('id'))->get()->keyBy('pr_review_comment_id');

        $hydrated = [];
        foreach ($comments as $comment) {
            if (isset($resolvedCommentIds[(int) $comment->github_comment_id])) {
                continue;
            }

            $isAnswered = $comment->resolution_reply_github_id !== null;

            if ($comment->resolution_status === PrReviewFinding::STATUS_WONT_FIX && ! $this->wontFixLinesChanged($findings->get($comment->id), (string) $comment->file_path, $readFileAtHead)) {
                continue;
            }

            $finding = [
                'comment_id' => (int) $comment->github_comment_id,
                'file' => (string) $comment->file_path,
                'line' => (int) $comment->line_number,
                'severity' => (string) $comment->severity,
                'category' => (string) $comment->category,
                'body' => (string) $comment->body,
                'file_changed_in_this_push' => isset($changedSet[(string) $comment->file_path]),
            ];

            if ($isAnswered && $comment->resolution_status !== ParsedPriorFinding::STATUS_STILL_OUTSTANDING) {
                $finding['already_answered'] = true;
            }

            $hydrated[] = $finding;
        }

        foreach (PrReviewFinding::query()->withoutThread($prUrl)->orderBy('id')->get() as $finding) {
            $isWontFix = $finding->resolution_status === PrReviewFinding::STATUS_WONT_FIX;

            if ($isWontFix ? ! $this->wontFixLinesChanged($finding, $finding->file_path, $readFileAtHead) : ! $finding->isOpen()) {
                continue;
            }

            $hydrated[] = [
                'comment_id' => -$finding->id,
                'file' => $finding->file_path,
                'line' => (int) $finding->line_number,
                'severity' => $finding->severity,
                'category' => (string) $finding->category,
                'body' => $finding->body,
                'file_changed_in_this_push' => isset($changedSet[$finding->file_path]),
                'has_no_thread' => true,
            ];
        }

        if (count($hydrated) > $cap) {
            $hydrated = array_slice($hydrated, -1 * $cap);
        }

        return $hydrated;
    }

    /**
     * A won't-fix finding returns to the review only when its lines changed. Without a way to read the file the
     * lines count as changed, and a finding with no recorded lines never suppresses: its lines are recorded only when
     * the answer is given.
     */
    private function wontFixLinesChanged(?PrReviewFinding $finding, string $file, ?\Closure $readFileAtHead): bool
    {
        $content = $readFileAtHead?->__invoke($file);

        return $finding === null || $content === null || ! $finding->isStillCoveredByWontFix($content);
    }
}
