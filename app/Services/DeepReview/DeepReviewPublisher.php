<?php

namespace App\Services\DeepReview;

use App\Channels\GitHub\AppService as GitHubAppService;
use App\DataTransferObjects\DeepReviewCandidate;
use App\DataTransferObjects\DeepReviewPlan;
use App\DataTransferObjects\DeepReviewResult;
use App\DataTransferObjects\ParsedPriorFinding;
use App\DataTransferObjects\ParsedReview;
use App\DataTransferObjects\PlacedReviewComments;
use App\DataTransferObjects\ReviewFinding;
use App\Exceptions\PullRequestReviewRejected;
use App\Facades\Telemetry;
use App\Jobs\AddReviewGraphicsJob;
use App\Jobs\DismissYakApprovalJob;
use App\Models\PrReview;
use App\Models\PrReviewCandidate;
use App\Models\PrReviewComment;
use App\Models\Repository;
use App\Models\YakTask;
use App\Services\ReviewApprovalPolicy;
use App\Services\ReviewFindings\ReviewFindingRecorder;
use App\Services\ReviewGraphics\FindingsTable;
use App\Services\ReviewGraphics\ReviewBodyParts;
use App\Services\ReviewGraphics\ReviewItem;
use App\Services\TaskLogger;
use App\Support\GitHubDiffLines;
use App\Support\ModelText;
use App\Support\PathMatcher;
use App\Support\ReviewLineComments;
use App\Support\ReviewWording;

/**
 * Turns a valid deep review result into the second GitHub review of a pull
 * request, the replies on the first review's threads, and the stored rows.
 */
class DeepReviewPublisher
{
    private const OPEN_QUESTION_REASON = 'A question about a possible defect is open.';

    private const WITHDRAWN_FINDING_REASON = 'The deep check withdrew a finding from the first check. A person should confirm.';

    /**
     * @param  array<string, mixed>  $metadata
     * @param  \Closure(string): ?string  $readFileAtHead
     */
    public function publish(
        PrReview $review,
        Repository $repository,
        YakTask $task,
        DeepReviewPlan $plan,
        DeepReviewResult $result,
        array $metadata,
        \Closure $readFileAtHead,
        string $footer,
    ): void {
        $github = app(GitHubAppService::class);
        $installationId = (int) config('yak.channels.github.installation_id');
        $repositoryName = $repository->github_full_name;
        $prNumber = (int) $metadata['pr_number'];
        $headSha = (string) $metadata['head_sha'];
        $metadata['pr_url'] = $task->pr_url;
        $metadata['review_id'] = $review->id;
        $excludes = $repository->settings()->reviewPathExcludes() ?? (array) config('yak.pr_review.default_path_excludes', []);
        $deepReview = $review->deep_review ?? [];
        $previousReviewId = $review->github_review_id;
        $style = $repository->settings()->reviewCommentStyle();

        $liveHead = $this->liveHead($github, $installationId, $repositoryName, $prNumber);
        $isStale = $liveHead !== $headSha;

        $placements = array_fill(0, count($result->candidates), 'none');
        $leftOut = 0;
        $posting = $this->rankAndCap($result, $excludes, $placements, $leftOut);

        $fast = $this->fastOutcomes($review, $result, $deepReview, $isStale, $placements);
        $combined = $this->combinedFindings($deepReview, $result, $fast['refutedNumbers']);
        $verdict = $this->verdict($combined);
        $tally = ReviewWording::tally(array_column($combined, 'severity'), count($this->specialistQuestions($result)));
        // Only the nits that are posted count; a nit left out by the cap is not mentioned.
        $cappedNits = count(array_filter(array_keys($placements), fn (int $index): bool => $placements[$index] === 'capped' && $result->candidates[$index]->severity === 'consider'));
        $tally['nits'] = max(0, $tally['nits'] - $cappedNits);

        // A question is an inline comment in plain style; one on an excluded path stays in the summary.
        $questionIndexes = $style === 'plain' ? $this->postableQuestions($result, $excludes) : [];
        $placeable = [...$posting, ...$questionIndexes];

        $postingFindings = array_map(fn (int $index): ReviewFinding => $this->findingFor($result->candidates[$index], $plan, $style), $placeable);

        try {
            $files = $github->listPullRequestFilesOrFail($installationId, $repositoryName, $prNumber);
        } catch (\Throwable $exception) {
            TaskLogger::warning($task, 'Could not list pull request files; approval is held', ['error' => $exception->getMessage()]);
            $files = [];
        }

        $placed = $isStale ? new PlacedReviewComments : ReviewLineComments::place(
            $postingFindings,
            GitHubDiffLines::buildMap($files),
            $readFileAtHead,
            implode("\n", array_filter(array_map(fn (int $index): ?string => $result->candidates[$index]->suggestion, $placeable))),
            fn (ReviewFinding $finding, int $position): string => DeepReviewBody::label($result->candidates[$placeable[$position]]),
            $task,
            $style === 'plain' ? fn (ReviewFinding $finding, string $body): string => $body : null,
        );
        $inlineIndexes = array_map(fn (int $position): int => $placeable[$position], $placed->indexes);
        $bodyIndexes = array_values(array_diff($posting, $inlineIndexes));

        foreach ($inlineIndexes as $index) {
            $placements[$index] = 'inline';
        }
        foreach ($bodyIndexes as $index) {
            $placements[$index] = 'body';
        }
        foreach (array_keys($fast['replies']) as $index) {
            $placements[$index] = 'reply';
        }
        $storedCandidates = $this->storeCandidates($review, $task, $result, $placements, $fast['rows']);

        $isPlain = $style === 'plain';
        // A plain review keeps what its verdict counts as items for the graphics: the item of each candidate, by candidate index.
        [$fastItems, $candidateItems] = $isPlain ? $this->reviewItems($deepReview, $result, $fast['refutedNumbers'], $posting) : [[], []];
        $table = $isPlain ? FindingsTable::text([...$fastItems, ...array_values($candidateItems)], (string) $task->pr_url) : '';

        $previousStatuses = [];

        try {
            foreach ($fast['withdraw'] as $row) {
                $previousStatuses[$row->id] = $row->resolution_status;
                $row->update(['resolution_status' => ParsedPriorFinding::STATUS_WITHDRAWN]);
            }

            $decision = $this->decide($repository, $result, $combined, $verdict, $metadata, $files, $isStale, $this->withdrewSeriousFinding($deepReview, $fast['refutedNumbers']));
            $policyNote = $this->policyNote($task, $decision, $metadata);

            // A stale review names the live head: the reviewed commit may no longer be part of the pull request.
            $commitId = $isStale ? $liveHead : $headSha;

            $renderParts = fn (array $inline, array $folded): ReviewBodyParts => DeepReviewBody::reviewParts(
                $plan,
                $result,
                $this->candidatesAt($result, array_values(array_diff($inline, $questionIndexes))),
                $this->candidatesAt($result, $folded),
                $leftOut,
                $fast['withoutComment'],
                $policyNote,
                $isStale ? substr($headSha, 0, 7) : null,
                $footer,
                $this->withdrewBlockingReview($deepReview, $fast['refutedNumbers']),
                $style,
                $tally,
                $inline !== [],
            );

            $parts = $renderParts($inlineIndexes, $bodyIndexes);
            $parts = new ReviewBodyParts($parts->before, $parts->verdict, $table, $parts->after);
            $hasInlineComments = $inlineIndexes !== [];

            try {
                $response = $github->createPullRequestReview(
                    $installationId, $repositoryName, $prNumber,
                    $parts->text(), $decision['event'], $placed->lineComments, $commitId,
                );
            } catch (PullRequestReviewRejected $exception) {
                TaskLogger::warning($task, 'GitHub rejected line comments, falling back to a body-only deep check', [
                    'error' => $exception->getMessage(),
                    'line_comment_count' => count($placed->lineComments),
                ]);

                $placed = new PlacedReviewComments;
                $inlineIndexes = [];
                $bodyIndexes = $posting;
                foreach ($questionIndexes as $index) {
                    $placements[$index] = 'question';
                }
                // A rejected submission is never retried as an approval.
                $decision['event'] = 'COMMENT';
                $parts = $renderParts([], $posting);
                $parts = new ReviewBodyParts($parts->before, $parts->verdict, $table, $parts->after . "\n\nGitHub rejected the original comments; posted as a comment only.");
                $hasInlineComments = false;
                $response = $github->createPullRequestReview(
                    $installationId, $repositoryName, $prNumber,
                    $parts->text(), 'COMMENT', [], $commitId,
                );
            }
        } catch (\Throwable $exception) {
            // The first review must stay as it was when the deep review cannot be posted.
            foreach ($fast['withdraw'] as $row) {
                if (array_key_exists($row->id, $previousStatuses)) {
                    $row->update(['resolution_status' => $previousStatuses[$row->id]]);
                }
            }

            throw $exception;
        }

        foreach ($bodyIndexes as $index) {
            $placements[$index] = 'body';
        }

        $deepReviewId = isset($response['id']) ? (int) $response['id'] : null;
        $review->update([
            'github_review_id' => $deepReviewId ?? $previousReviewId,
            'verdict' => $verdict,
            'risk_assessment' => $decision + [
                'head_sha' => $metadata['head_sha'], 'base_sha' => $metadata['base_sha'],
                'findings_count' => count($combined),
                'risk' => $review->risk_assessment['risk'] ?? null,
            ],
            'deep_review' => [
                ...$deepReview,
                'status' => 'done',
                'github_review_id' => $deepReviewId,
                'fast_github_review_id' => $previousReviewId,
                'summary' => $result->summary,
                'specialists_run' => $result->specialists,
                'counts' => $result->counts(),
                'left_out' => $leftOut,
                'stale' => $isStale,
                'tally' => $tally,
            ],
        ]);

        // The graphics job stores this state under the review's body lock, so the publisher never waits for it.
        $firstGraphics = $review->graphics['first'] ?? [];
        $deepGraphics = $isPlain ? [
            'github_review_id' => $deepReviewId,
            'is_final' => true,
            'status_line' => '',
            'parts' => $parts->toArray(),
            'counts' => $tally,
            'has_inline_comments' => $hasInlineComments,
            'items' => array_map(fn (ReviewItem $item): array => $item->toArray(), [...$fastItems, ...array_values($candidateItems)]),
            'details' => [
                'proof' => $this->proofDetail($result, $posting),
                'earlier' => $firstGraphics['details']['earlier'] ?? null,
                'checked_by' => $this->checkedBy($result),
            ],
            'commit' => $headSha,
            // Who opened the pull request is decided once, with the first review.
            'yak_opened' => (bool) ($firstGraphics['yak_opened'] ?? true),
            'applied' => null,
        ] : null;

        // The review is on GitHub and recorded as done. Everything below is best effort: a
        // failure is logged and never changes the status, so a retry cannot post a second review.
        $this->attempt($task, 'check the approval against the live head', fn () => $this->guardApproval($github, $review, $task, $decision, $deepReviewId, $installationId, $repositoryName, $prNumber, $headSha));

        $commentRows = $this->attempt($task, 'record the deep check comments', fn (): array => $this->recordComments($github, $review, $task, $placed, $result, $placeable, $response, $installationId, $repositoryName, $prNumber)) ?? [];
        if ($deepGraphics !== null) {
            $deepGraphics['items'] = $this->withCommentIds($deepGraphics['items'], count($fastItems), array_keys($candidateItems), $commentRows);
            $this->attempt($task, 'queue the graphics of the deep check', fn () => AddReviewGraphicsJob::dispatch($review->id, 'deep', $deepGraphics));
        }
        $this->attempt($task, 'reply on the threads of the first check', function () use ($github, $task, $result, $fast, &$placements, $installationId, $repositoryName, $prNumber, $style): void {
            $this->replyOnFastThreads($github, $task, $result, $fast['replies'], $placements, $installationId, $repositoryName, $prNumber, $style);
        });
        $this->attempt($task, 'update the candidate rows', function () use ($storedCandidates, $placements, $commentRows): void {
            foreach ($storedCandidates as $index => $stored) {
                $stored->fill(['placement' => $placements[$index], 'pr_review_comment_id' => isset($commentRows[$index]) ? $commentRows[$index]->id : $stored->pr_review_comment_id])->save();
            }
        });

        $this->attempt($task, 'record the deep check findings', fn () => app(ReviewFindingRecorder::class)->recordDeep(
            $review, $result, $placements, $storedCandidates, $commentRows,
            array_keys($fast['refutedNumbers']),
        ));

        $this->attempt($task, 'record the deep check telemetry', fn () => Telemetry::record('review.deep_submitted', [
            'reasons' => array_column($plan->reasons, 'code'),
            'is_critical' => $plan->isCritical,
            'counts' => $result->counts(),
            'findings' => count($result->findings()),
            'inline' => count($placed->lineComments),
            'left_out' => $leftOut,
            'github_event' => $decision['event'],
            'approval_candidate' => $decision['candidate'],
            'approval_mode' => $decision['mode'],
            'stale' => $isStale,
            'pr_number' => $prNumber,
        ], task: $task, subject: $review));
    }

    /**
     * The items of the findings table: the first review's findings that still stand, with their
     * comment ids, then each posted deep finding and each question, by candidate index.
     *
     * @param  array<string, mixed>  $deepReview
     * @param  array<int, true>  $refutedNumbers
     * @param  list<int>  $posting  the candidate indexes of the posted deep findings
     * @return array{0: list<ReviewItem>, 1: array<int, ReviewItem>}
     */
    private function reviewItems(array $deepReview, DeepReviewResult $result, array $refutedNumbers, array $posting): array
    {
        $fastItems = [];
        foreach ($deepReview['fast']['findings'] ?? [] as $finding) {
            if (! isset($refutedNumbers[(int) $finding['number']])) {
                $commentId = $finding['comment_id'] ?? null;
                $fastItems[] = new ReviewItem((string) $finding['file'], (int) $finding['line'], ReviewItem::kindFor((string) $finding['severity']), $commentId === null ? null : (int) $commentId);
            }
        }

        $candidateItems = [];
        foreach ($posting as $index) {
            $candidate = $result->candidates[$index];
            $candidateItems[$index] = new ReviewItem($candidate->file, $candidate->line, ReviewItem::kindFor($candidate->severity));
        }
        foreach ($result->candidates as $index => $candidate) {
            if ($candidate->source === 'specialist' && $candidate->outcome === 'unproven') {
                $candidateItems[$index] = new ReviewItem($candidate->file, $candidate->line, 'question');
            }
        }

        return [$fastItems, $candidateItems];
    }

    /**
     * The items with the GitHub comment id of each deep finding and question that became a line comment.
     *
     * @param  list<array<string, mixed>>  $items
     * @param  list<int>  $candidateIndexes  the candidate behind each item after the first review's items
     * @param  array<int, PrReviewComment>  $commentRows  the stored comment of each inline candidate, by candidate index
     * @return list<array<string, mixed>>
     */
    private function withCommentIds(array $items, int $fastItemCount, array $candidateIndexes, array $commentRows): array
    {
        foreach ($candidateIndexes as $position => $candidateIndex) {
            if (isset($commentRows[$candidateIndex], $items[$fastItemCount + $position])) {
                $items[$fastItemCount + $position]['comment_id'] = $commentRows[$candidateIndex]->github_comment_id;
            }
        }

        return $items;
    }

    /**
     * How the posted deep findings were proven: `2 reproduced by running code, 1 traced`, or null when none was.
     *
     * @param  list<int>  $posting
     */
    private function proofDetail(DeepReviewResult $result, array $posting): ?string
    {
        $outcomes = array_count_values(array_map(fn (int $index): string => $result->candidates[$index]->outcome, $posting));

        $parts = array_filter([
            ($outcomes['reproduced'] ?? 0) > 0 ? "{$outcomes['reproduced']} reproduced by running code" : '',
            ($outcomes['traced'] ?? 0) > 0 ? "{$outcomes['traced']} traced" : '',
        ]);

        return $parts === [] ? null : implode(', ', $parts);
    }

    /**
     * The specialists that ran, joined as the review joins names, or null when none ran.
     */
    private function checkedBy(DeepReviewResult $result): ?string
    {
        $names = array_values(array_unique(array_map(fn (array $specialist): string => ModelText::plain($specialist['name']), $result->specialists)));

        return $names === [] ? null : ReviewWording::joinNames($names);
    }

    /**
     * Runs one step after the review has posted; a failure is logged and swallowed.
     *
     * @template TReturn
     *
     * @param  \Closure(): TReturn  $step
     * @return TReturn|null
     */
    private function attempt(YakTask $task, string $description, \Closure $step): mixed
    {
        try {
            return $step();
        } catch (\Throwable $exception) {
            TaskLogger::warning($task, "Could not {$description} after posting the deep check", ['error' => $exception->getMessage()]);

            return null;
        }
    }

    /**
     * A push can land between the policy check and the post. An approval of a commit that is no
     * longer the head is dismissed at once, or by a queued retry when GitHub refuses.
     *
     * @param  array<string, mixed>  $decision
     */
    private function guardApproval(GitHubAppService $github, PrReview $review, YakTask $task, array $decision, ?int $deepReviewId, int $installationId, string $repositoryName, int $prNumber, string $headSha): void
    {
        if ($decision['event'] !== 'APPROVE' || $deepReviewId === null) {
            return;
        }

        if ($this->liveHead($github, $installationId, $repositoryName, $prNumber) === $headSha) {
            return;
        }

        try {
            $github->dismissPullRequestReviewOrFail($installationId, $repositoryName, $prNumber, $deepReviewId, 'New commits arrived while Yak was approving. Checking again.');
            $review->update(['dismissed_at' => now()]);
        } catch (\Throwable $exception) {
            TaskLogger::error($task, 'Failed to dismiss a stale deep check approval', ['review_id' => $review->id, 'error' => $exception->getMessage()]);
            DismissYakApprovalJob::dispatch($review->id)->delay(now()->addSeconds(30));
        }
    }

    /**
     * Whether the first review requested changes and the deep review withdrew every must-fix finding
     * behind that request. Yak leaves the dismissal to a person.
     *
     * @param  array<string, mixed>  $deepReview
     * @param  array<int, true>  $refutedNumbers
     */
    private function withdrewBlockingReview(array $deepReview, array $refutedNumbers): bool
    {
        if (($deepReview['fast']['decision']['event'] ?? null) !== 'REQUEST_CHANGES') {
            return false;
        }

        $mustFixNumbers = [];
        foreach ($deepReview['fast']['findings'] ?? [] as $finding) {
            if (($finding['severity'] ?? null) === 'must_fix') {
                $mustFixNumbers[] = (int) $finding['number'];
            }
        }

        return $mustFixNumbers !== [] && array_diff_key(array_flip($mustFixNumbers), $refutedNumbers) === [];
    }

    /**
     * The pull request's live head, or null when GitHub cannot say.
     */
    private function liveHead(GitHubAppService $github, int $installationId, string $repositoryName, int $prNumber): ?string
    {
        try {
            return $github->getPullRequestOrFail($installationId, $repositoryName, $prNumber)['head']['sha'] ?? null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Picks the candidates that get posted: every must_fix, then the rest by
     * severity, proof strength and how many specialist runs raised them, up to
     * the cap. Candidates on excluded paths are never posted; unproven
     * specialist candidates become questions.
     *
     * @param  array<int, string>  $excludes
     * @param  array<int, string>  $placements
     * @return list<int> candidate indexes in posting order
     */
    private function rankAndCap(DeepReviewResult $result, array $excludes, array &$placements, int &$leftOut): array
    {
        $mustFix = [];
        $others = [];

        foreach ($result->candidates as $index => $candidate) {
            if ($candidate->source !== 'specialist') {
                continue;
            }

            if ($candidate->outcome === 'unproven') {
                $placements[$index] = 'question';

                continue;
            }

            if (! in_array($candidate->outcome, ['reproduced', 'traced'], true) || PathMatcher::matches($candidate->file, $excludes)) {
                continue;
            }

            if ($candidate->severity === 'must_fix') {
                $mustFix[] = $index;
            } else {
                $others[] = $index;
            }
        }

        $severityRank = ['should_fix' => 0, 'consider' => 1];
        $outcomeRank = ['reproduced' => 0, 'traced' => 1];
        usort($others, function (int $a, int $b) use ($result, $severityRank, $outcomeRank): int {
            $first = $result->candidates[$a];
            $second = $result->candidates[$b];

            return [$severityRank[$first->severity], $outcomeRank[$first->outcome], -$first->raisedCount()]
                <=> [$severityRank[$second->severity], $outcomeRank[$second->outcome], -$second->raisedCount()];
        });

        $limit = max(0, (int) config('yak.pr_review.max_findings_per_review', 10));
        $maxNits = max(0, (int) config('yak.pr_review.deep.max_nits', 3));
        $kept = [];
        $nitCount = 0;
        foreach ($others as $index) {
            $isNit = $result->candidates[$index]->severity === 'consider';
            if (count($kept) >= $limit || ($isNit && $nitCount >= $maxNits)) {
                $placements[$index] = 'capped';
                $leftOut++;

                continue;
            }
            $kept[] = $index;
            $nitCount += $isNit ? 1 : 0;
        }

        return [...$mustFix, ...$kept];
    }

    /**
     * Resolves each fast candidate against the first review's stored findings.
     * A refuted finding's comment is marked withdrawn here, before the approval
     * policy reads the earlier comments of the pull request.
     *
     * @param  array<string, mixed>  $deepReview
     * @param  array<int, string>  $placements
     * @return array{
     *     refutedNumbers: array<int, true>,
     *     withoutComment: list<DeepReviewCandidate>,
     *     replies: array<int, PrReviewComment>,
     *     withdraw: array<int, PrReviewComment>,
     *     rows: array<int, PrReviewComment>,
     * }
     */
    private function fastOutcomes(PrReview $review, DeepReviewResult $result, array $deepReview, bool $isStale, array &$placements): array
    {
        $fastFindings = [];
        foreach ($deepReview['fast']['findings'] ?? [] as $finding) {
            $fastFindings[(int) $finding['number']] = $finding;
        }

        $refutedNumbers = [];
        $withoutComment = [];
        $replies = [];
        $withdraw = [];
        $rows = [];

        foreach ($result->candidates as $index => $candidate) {
            $finding = $candidate->fastFinding === null ? null : ($fastFindings[$candidate->fastFinding] ?? null);
            if ($candidate->source !== 'fast' || $finding === null) {
                continue;
            }

            if ($candidate->outcome === 'refuted') {
                $refutedNumbers[(int) $candidate->fastFinding] = true;
            }

            $commentId = $finding['comment_id'] ?? null;
            $row = $commentId === null ? null : PrReviewComment::query()
                ->where('pr_review_id', $review->id)
                ->where('github_comment_id', $commentId)
                ->first();

            if ($row !== null) {
                $rows[$index] = $row;
            }

            if ($candidate->outcome === 'unproven') {
                continue;
            }

            if ($row === null) {
                $withoutComment[] = $candidate;
                $placements[$index] = 'body';

                continue;
            }

            if ($isStale) {
                continue;
            }

            if ($candidate->outcome === 'refuted') {
                $withdraw[$index] = $row;
            }
            $replies[$index] = $row;
        }

        return ['refutedNumbers' => $refutedNumbers, 'withoutComment' => $withoutComment, 'replies' => $replies, 'withdraw' => $withdraw, 'rows' => $rows];
    }

    /**
     * The first review's findings that still stand, plus every deep finding.
     *
     * @param  array<string, mixed>  $deepReview
     * @param  array<int, true>  $refutedNumbers
     * @return list<ReviewFinding>
     */
    private function combinedFindings(array $deepReview, DeepReviewResult $result, array $refutedNumbers): array
    {
        $combined = [];

        foreach ($deepReview['fast']['findings'] ?? [] as $finding) {
            if (isset($refutedNumbers[(int) $finding['number']])) {
                continue;
            }

            $combined[] = new ReviewFinding(
                (string) $finding['file'], (int) $finding['line'], (string) $finding['severity'],
                (string) $finding['category'], (string) $finding['body'],
            );
        }

        foreach ($result->findings() as $candidate) {
            $combined[] = new ReviewFinding($candidate->file, $candidate->line, $candidate->severity, $candidate->category, $candidate->claim);
        }

        return $combined;
    }

    /**
     * @param  list<ReviewFinding>  $findings
     */
    private function verdict(array $findings): string
    {
        $severities = array_column($findings, 'severity');

        return match (true) {
            in_array('must_fix', $severities, true) => 'Request changes',
            in_array('should_fix', $severities, true) => 'Approve with suggestions',
            default => 'Approve',
        };
    }

    /**
     * A question is stored as a `consider` comment so that readers holding approval on serious comments leave it alone.
     */
    private function findingFor(DeepReviewCandidate $candidate, DeepReviewPlan $plan, string $style): ReviewFinding
    {
        $severity = $candidate->outcome === 'unproven' ? 'consider' : $candidate->severity;

        return new ReviewFinding($candidate->file, $candidate->line, $severity, $candidate->category, DeepReviewBody::comment($candidate, $plan, style: $style));
    }

    /**
     * @return list<DeepReviewCandidate>
     */
    private function specialistQuestions(DeepReviewResult $result): array
    {
        return array_values(array_filter(
            $result->questions(),
            fn (DeepReviewCandidate $candidate): bool => $candidate->source === 'specialist',
        ));
    }

    /**
     * The unproven specialist candidates that may become an inline question: not on an excluded path.
     *
     * @param  array<int, string>  $excludes
     * @return list<int> candidate indexes
     */
    private function postableQuestions(DeepReviewResult $result, array $excludes): array
    {
        $indexes = [];
        foreach ($result->candidates as $index => $candidate) {
            if ($candidate->source === 'specialist' && $candidate->outcome === 'unproven' && ! PathMatcher::matches($candidate->file, $excludes)) {
                $indexes[] = $index;
            }
        }

        return $indexes;
    }

    /**
     * @param  list<ReviewFinding>  $combined
     * @param  array<string, mixed>  $metadata
     * @param  array<int, array<string, mixed>>  $files
     * @return array<string, mixed>
     */
    private function decide(Repository $repository, DeepReviewResult $result, array $combined, string $verdict, array $metadata, array $files, bool $isStale, bool $withdrewSeriousFinding): array
    {
        $decision = app(ReviewApprovalPolicy::class)->evaluate(
            $repository,
            new ParsedReview($result->summary, $verdict, '', $combined),
            $metadata,
            $files,
        );

        $hasSeriousQuestion = array_filter($result->questions(), fn (DeepReviewCandidate $candidate): bool => $candidate->isSerious()) !== [];
        if ($hasSeriousQuestion && $decision['candidate'] === 'APPROVE') {
            $decision['candidate'] = 'COMMENT';
            $decision['event'] = 'COMMENT';
            $decision['reasons'][] = self::OPEN_QUESTION_REASON;
        }

        if ($withdrewSeriousFinding && $decision['candidate'] === 'APPROVE') {
            $decision['candidate'] = 'COMMENT';
            $decision['event'] = 'COMMENT';
            $decision['reasons'][] = self::WITHDRAWN_FINDING_REASON;
        }

        if ($isStale) {
            $decision['event'] = 'COMMENT';
        }

        return $decision;
    }

    /**
     * Whether the deep result refutes a first-pass finding that asked for changes or a fix.
     *
     * @param  array<string, mixed>  $deepReview
     * @param  array<int, true>  $refutedNumbers
     */
    private function withdrewSeriousFinding(array $deepReview, array $refutedNumbers): bool
    {
        foreach ($deepReview['fast']['findings'] ?? [] as $finding) {
            if (isset($refutedNumbers[(int) $finding['number']]) && in_array($finding['severity'] ?? null, ['must_fix', 'should_fix'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $decision
     * @param  array<string, mixed>  $metadata
     */
    private function policyNote(YakTask $task, array $decision, array $metadata): ?string
    {
        if ($decision['mode'] === 'off') {
            return null;
        }

        TaskLogger::info($task, 'Deep check approval policy evaluated', $decision + [
            'head_sha' => $metadata['head_sha'], 'base_sha' => $metadata['base_sha'],
        ]);

        return "<details><summary>Yak check policy</summary>\n\n"
            . "Mode: {$decision['mode']}. DEFCON {$decision['level']}. Decision: {$decision['candidate']}.\n\n"
            . implode("\n", array_map(fn (string $reason): string => '- ' . $reason, $decision['reasons']))
            . "\n\nApproval is not merge authorization. A human still merges.\n</details>";
    }

    /**
     * @param  array<int, int>  $indexes
     * @return list<DeepReviewCandidate>
     */
    private function candidatesAt(DeepReviewResult $result, array $indexes): array
    {
        return array_values(array_map(fn (int $index): DeepReviewCandidate => $result->candidates[$index], $indexes));
    }

    /**
     * GitHub's create-review response holds only the review, so the inline
     * comments (and the ids reaction polling needs) are fetched separately.
     *
     * @param  list<int>  $placeable  the candidate indexes handed to the placer, in order
     * @param  array<string, mixed>  $response
     * @return array<int, PrReviewComment> the stored comment of each inline candidate, by candidate index
     */
    private function recordComments(
        GitHubAppService $github,
        PrReview $review,
        YakTask $task,
        PlacedReviewComments $placed,
        DeepReviewResult $result,
        array $placeable,
        array $response,
        int $installationId,
        string $repositoryName,
        int $prNumber,
    ): array {
        if ($placed->lineComments === [] || ! isset($response['id'])) {
            return [];
        }

        try {
            $returned = $github->listReviewComments($installationId, $repositoryName, $prNumber, (int) $response['id']);
        } catch (\Throwable $exception) {
            TaskLogger::warning($task, 'Failed to fetch deep check comments after posting; reaction tracking will miss this check', [
                'error' => $exception->getMessage(),
            ]);

            return [];
        }

        $candidateIndexes = array_map(fn (int $position): int => $placeable[$position], $placed->indexes);
        $records = ReviewLineComments::record(
            $review,
            $placed,
            $returned,
            fn (int $i): array => ['proof_status' => $result->candidates[$candidateIndexes[$i]]->outcome],
        );

        $rows = [];
        foreach ($records as $i => $record) {
            $rows[$candidateIndexes[$i]] = $record;
        }

        return $rows;
    }

    /**
     * @param  array<int, PrReviewComment>  $replies  the first review's comment to answer, by fast candidate index
     * @param  array<int, string>  $placements
     */
    private function replyOnFastThreads(
        GitHubAppService $github,
        YakTask $task,
        DeepReviewResult $result,
        array $replies,
        array &$placements,
        int $installationId,
        string $repositoryName,
        int $prNumber,
        string $style,
    ): void {
        $withdrawnCommentIds = [];

        foreach ($replies as $index => $row) {
            $candidate = $result->candidates[$index];
            $replyBody = DeepReviewBody::fastReply($candidate, $style);
            if ($replyBody === null) {
                continue;
            }

            try {
                $reply = $github->replyToReviewComment($installationId, $repositoryName, $prNumber, (int) $row->github_comment_id, $replyBody);
            } catch (\Throwable $exception) {
                TaskLogger::warning($task, 'Failed to post deep check reply', [
                    'comment_id' => $row->github_comment_id,
                    'error' => $exception->getMessage(),
                ]);
                $placements[$index] = 'none';
                if ($candidate->outcome === 'refuted') {
                    // The next review sends it and resolves the thread.
                    $row->update(['pending_reply' => $replyBody]);
                }

                continue;
            }

            $placements[$index] = 'reply';
            if ($candidate->outcome === 'refuted') {
                $row->update(['resolution_reply_github_id' => isset($reply['id']) ? (int) $reply['id'] : null]);
                $withdrawnCommentIds[] = (int) $row->github_comment_id;
            }
        }

        // A refuted finding no longer applies, so its thread is resolved once the withdrawal is on it.
        if ($withdrawnCommentIds !== []) {
            $github->resolveReviewThreadsOf($installationId, $repositoryName, $prNumber, $withdrawnCommentIds);
        }
    }

    /**
     * @param  array<int, string>  $placements
     * @param  array<int, PrReviewComment>  $fastRows  the first review's comments, by candidate index
     * @return array<int, PrReviewCandidate> the stored rows, by candidate index
     */
    private function storeCandidates(PrReview $review, YakTask $task, DeepReviewResult $result, array $placements, array $fastRows): array
    {
        // A second attempt replaces the rows of the first.
        $review->candidates()->delete();

        $stored = [];
        foreach ($result->candidates as $index => $candidate) {
            $stored[$index] = PrReviewCandidate::create([
                'pr_review_id' => $review->id,
                'yak_task_id' => $task->id,
                'pr_review_comment_id' => ($fastRows[$index] ?? null)?->id,
                'source' => $candidate->source,
                'raised_by' => $candidate->raisedBy,
                'file_path' => $candidate->file,
                'line_number' => $candidate->line,
                'severity' => $candidate->severity,
                'category' => $candidate->category,
                'claim' => $candidate->claim,
                'failure_scenario' => $candidate->failureScenario,
                'outcome' => $candidate->outcome,
                'evidence' => $candidate->evidence,
                'proof_command' => $candidate->proofCommand,
                'proof_output' => $candidate->proofOutput,
                'proof_script_path' => $candidate->proofScriptPath,
                'proof_script' => $candidate->proofScript,
                'suggestion' => $candidate->suggestion,
                'question' => $candidate->question,
                'placement' => $placements[$index],
            ]);
        }

        return $stored;
    }
}
