<?php

namespace App\Support;

use App\DataTransferObjects\PlacedReviewComments;
use App\DataTransferObjects\ReviewFinding;
use App\Models\PrReview;
use App\Models\PrReviewComment;
use App\Models\YakTask;
use App\Services\TaskLogger;

class ReviewLineComments
{
    /**
     * @param  list<ReviewFinding>  $findings
     * @param  array<string, array<int, true>>  $validLines  file => RIGHT-side lines inside a diff hunk
     * @param  \Closure(string): ?string  $readFileAtHead
     * @param  (\Closure(ReviewFinding, int): string)|null  $labelFor  the bold header inside the brackets
     */
    public static function place(
        array $findings,
        array $validLines,
        \Closure $readFileAtHead,
        string $agentOutput,
        ?\Closure $labelFor = null,
        ?YakTask $task = null,
    ): PlacedReviewComments {
        $lineComments = [];
        $lineCommentFindings = [];
        $suggestions = [];
        $nitpicks = [];
        $outOfDiff = [];
        $indexes = [];
        $fileContents = [];

        foreach ($findings as $index => $f) {
            if (! array_key_exists($f->file, $fileContents)) {
                $fileContents[$f->file] = str_contains($f->body, '```suggestion') ? $readFileAtHead($f->file) : null;
            }

            $suggestion = ReviewSuggestion::resolve(
                $f->body,
                $f->line,
                $fileContents[$f->file],
                $validLines[$f->file] ?? [],
                $agentOutput,
            );

            if ($suggestion->omittedReason !== null && $task !== null) {
                TaskLogger::warning($task, 'Suggestion fence omitted', [
                    'file' => $f->file,
                    'line' => $f->line,
                    'reason' => $suggestion->omittedReason,
                ]);
            }

            if (! isset($validLines[$f->file][$suggestion->line])) {
                if ($f->severity === 'consider') {
                    $nitpicks[] = $f;
                } else {
                    $outOfDiff[] = $f;
                }

                continue;
            }

            $severityLabel = $f->severity === 'consider' ? 'NITPICK' : strtoupper($f->severity);
            $label = $labelFor !== null ? $labelFor($f, $index) : "{$f->category} · {$severityLabel}";

            $comment = [
                'path' => $f->file,
                'line' => $suggestion->line,
                'body' => "**[{$label}]**\n\n{$suggestion->body}",
            ];

            if ($suggestion->startLine !== null) {
                $comment['start_line'] = $suggestion->startLine;
                $comment['start_side'] = 'RIGHT';
            }

            $lineComments[] = $comment;
            $lineCommentFindings[] = $f;
            $suggestions[] = $suggestion;
            $indexes[] = $index;
        }

        return new PlacedReviewComments($lineComments, $lineCommentFindings, $suggestions, $nitpicks, $outOfDiff, $indexes);
    }

    /**
     * @param  array<int, array<string, mixed>>  $returnedComments  GitHub's comments, in submission order
     * @param  (\Closure(int): array<string, mixed>)|null  $extraAttributes  extra columns for the comment at an index
     * @return list<PrReviewComment>
     */
    public static function record(
        PrReview $review,
        PlacedReviewComments $placed,
        array $returnedComments,
        ?\Closure $extraAttributes = null,
    ): array {
        $records = [];

        foreach ($returnedComments as $i => $returned) {
            $comment = $placed->lineComments[$i] ?? null;
            $original = $placed->lineCommentFindings[$i] ?? null;
            if ($comment === null || $original === null) {
                continue;
            }

            $records[] = PrReviewComment::create([
                'pr_review_id' => $review->id,
                'github_comment_id' => (int) $returned['id'],
                'file_path' => $original->file,
                'line_number' => $placed->suggestions[$i]->line,
                'body' => $comment['body'],
                'category' => $original->category,
                'severity' => $original->severity,
                'is_suggestion' => $placed->suggestions[$i]->isSuggestion,
                ...($extraAttributes !== null ? $extraAttributes($i) : []),
            ]);
        }

        return $records;
    }
}
