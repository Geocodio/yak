<?php

namespace App\Http\Resources;

use App\Models\PrReviewCandidate;
use App\Models\PrReviewFinding;
use App\Models\PrTeammateReviewThread;
use App\Support\Markdown;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Body of `threads.reviews.findings`: every finding that counts for one pull request, settled ones too, with what the
 * Review tab shows of it. Built from the database alone. The array shapes are the source of truth for `ReviewFindingDetail` in
 * `resources/js/types/reviews.ts`.
 *
 * A finding's `source` is `fast` or `deep`, its `placement` `inline`, `body`, `nitpick` or `capped` (cut by the review's
 * cap and never posted). `change` is the proposed replacement: `original` is empty when the finding only says what to
 * write. Yak does not keep replies to its own comments, so `discussion.threads` holds the teammates' threads on the
 * same line.
 *
 * @phpstan-type ReviewFindingDetail array{
 *     id: int,
 *     isOpen: bool,
 *     severity: string,
 *     isQuestion: bool,
 *     source: string,
 *     proof: ?string,
 *     file: string,
 *     line: int,
 *     startLine: ?int,
 *     bodyHtml: string,
 *     restHtml: string,
 *     placement: string,
 *     evidence: ?string,
 *     proofRun: ?array{command: ?string, output: ?string, scriptPath: ?string},
 *     change: ?array{original: list<string>, replacement: list<string>},
 *     githubUrl: ?string,
 *     discussion: array{thumbsUp: ?int, thumbsDown: ?int, threads: list<array{login: string, isResolved: bool, url: ?string, comments: list<array{author: string, bodyHtml: string, createdAt: ?string}>}>},
 * }
 */
final class ThreadReviewFindingsData
{
    private const SEVERITY_ORDER = ['must_fix' => 0, 'should_fix' => 1, 'consider' => 2];

    private const FENCE = '/^```(original|suggestion)[^\n]*\n(.*?)^```[ \t]*$\n?/ms';

    private const PROOF_LIMIT = 4000;

    /**
     * @param  Collection<int, PrReviewFinding>  $findings  the findings that count for one pull request
     * @return array{findings: list<ReviewFindingDetail>}
     */
    public static function for(string $prUrl, Collection $findings): array
    {
        (new EloquentCollection($findings->all()))->load(['candidate', 'comment', 'review']);
        $threads = PrTeammateReviewThread::query()->where('pr_url', $prUrl)->get()->groupBy(fn (PrTeammateReviewThread $thread): string => "{$thread->file_path}:{$thread->line_number}");

        return ['findings' => array_values($findings
            ->sortBy(fn (PrReviewFinding $finding): array => [$finding->is_question ? 1 : 0, self::SEVERITY_ORDER[$finding->severity] ?? 3, $finding->id])
            ->map(fn (PrReviewFinding $finding): array => self::detail($finding, $threads->get("{$finding->file_path}:{$finding->line_number}", new Collection)))
            ->all())];
    }

    /**
     * The finding after its first sentence, which the Review tab already shows as the heading
     * (`ThreadReviewsData::sentence`). A first sentence the heading cuts short keeps the whole text.
     */
    private static function rest(string $body): string
    {
        $text = trim((string) preg_replace(self::FENCE, '', $body));
        $text = (string) preg_replace('/^\s*\*\*[^*\n]{1,40}\*\*[\s:.\-—]*/u', '', $text);

        if (preg_match('/^(.+?[.!?](?:\*\*|__)?)(?:\s+|$)/su', $text, $first) !== 1) {
            return mb_strlen($text) > 240 ? $text : '';
        }

        if (mb_strlen($first[1]) > 240) {
            return $text;
        }

        return trim(mb_substr($text, mb_strlen($first[0])));
    }

    /**
     * @param  Collection<int, PrTeammateReviewThread>  $threads  the teammates' threads on the finding's line
     * @return ReviewFindingDetail
     */
    private static function detail(PrReviewFinding $finding, Collection $threads): array
    {
        $candidate = $finding->candidate;
        $hasProof = $candidate !== null && ($candidate->proof_command !== null || $candidate->proof_output !== null || $candidate->proof_script_path !== null);

        return [
            'id' => $finding->id,
            'isOpen' => $finding->isOpen(),
            'severity' => $finding->severity,
            'isQuestion' => $finding->is_question,
            'source' => $finding->source,
            'proof' => in_array($finding->proof_status, ['reproduced', 'traced'], true) ? $finding->proof_status : null,
            'file' => $finding->file_path,
            'line' => $finding->line_number,
            'startLine' => $finding->start_line,
            'bodyHtml' => Markdown::toHtml(trim((string) preg_replace(self::FENCE, '', $finding->body))),
            'restHtml' => Markdown::toHtml(self::rest($finding->body)),
            'placement' => $finding->placement,
            'evidence' => $candidate?->evidence,
            'proofRun' => $hasProof ? [
                'command' => $candidate->proof_command,
                'output' => $candidate->proof_output === null ? null : Str::limit($candidate->proof_output, self::PROOF_LIMIT),
                'scriptPath' => $candidate->proof_script_path,
            ] : null,
            'change' => self::change($finding, $candidate),
            'githubUrl' => self::githubUrl($finding),
            'discussion' => [
                'thumbsUp' => $finding->comment?->thumbs_up,
                'thumbsDown' => $finding->comment?->thumbs_down,
                'threads' => array_values($threads->map(fn (PrTeammateReviewThread $thread): array => [
                    'login' => $thread->author_login,
                    'isResolved' => $thread->is_resolved,
                    'url' => $thread->url,
                    'comments' => array_map(fn (array $comment): array => ['author' => $comment['author'], 'bodyHtml' => Markdown::toHtml($comment['body']), 'createdAt' => $comment['createdAt']], $thread->comments),
                ])->all()),
            ],
        ];
    }

    /**
     * The proposed change: the candidate's ```original / ```suggestion pair, else the ```suggestion block of the posted
     * body, which names no original lines.
     *
     * @return array{original: list<string>, replacement: list<string>}|null
     */
    private static function change(PrReviewFinding $finding, ?PrReviewCandidate $candidate): ?array
    {
        foreach ([$candidate?->suggestion, $finding->body] as $text) {
            if ($text === null || preg_match_all(self::FENCE, str_replace("\r\n", "\n", $text), $fences, PREG_SET_ORDER) < 1) {
                continue;
            }

            $original = [];
            $replacement = null;

            foreach ($fences as $fence) {
                if ($fence[1] === 'original') {
                    $original = self::fenceLines($fence[2]);
                } else {
                    $replacement = self::fenceLines($fence[2]);
                }
            }

            if ($replacement !== null) {
                return ['original' => $original, 'replacement' => $replacement];
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private static function fenceLines(string $content): array
    {
        return $content === '' ? [] : explode("\n", rtrim($content, "\n"));
    }

    /**
     * Where the finding lives on GitHub: its inline comment, else the review it was posted in; null when it was never posted.
     */
    private static function githubUrl(PrReviewFinding $finding): ?string
    {
        if ($finding->placement === PrReviewFinding::PLACEMENT_CAPPED) {
            return null;
        }

        if ($finding->comment !== null) {
            return "{$finding->pr_url}#discussion_r{$finding->comment->github_comment_id}";
        }

        $reviewId = $finding->review?->github_review_id;

        return $reviewId === null ? null : "{$finding->pr_url}#pullrequestreview-{$reviewId}";
    }
}
