<?php

namespace App\Http\Resources;

use App\Channels\GitHub\GitHubReviewsAsPerson;
use App\Models\PrReview;
use App\Models\PrReviewFinding;
use App\Models\PrReviewRating;
use App\Models\Repository;
use App\Models\ReviewDraft;
use App\Models\ReviewDraftComment;
use App\Models\User;
use App\Services\Remote\RemoteRead;
use App\Services\Reviews\ReviewReads;
use App\Services\Threads\ThreadReviews;
use App\Support\Markdown;

/**
 * Props of Reviews/Show. The array shapes are the source of truth for resources/js/types/review-page.ts.
 *
 * @phpstan-import-type FetchedData from RemoteRead
 * @phpstan-import-type ReviewedPullRequest from GitHubReviewsAsPerson
 *
 * @phpstan-type DraftComment array{id: string, place: string, startLine: ?int, headSha: ?string, body: string, quote: ?string, state: 'saved'|'saving'|'failed'|'kept', error: ?string}
 */
final class ReviewPageData
{
    private const IMAGE = '#https://github\.com/user-attachments/assets/([0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12})#i';

    /**
     * @return FetchedData
     */
    public static function pull(User $user, Repository $repository, int $number, bool $isRetry): array
    {
        $fetched = ReviewReads::pull($user, $repository, $number, $isRetry);
        /** @var ReviewedPullRequest|null $pull */
        $pull = $fetched['data']['pull'] ?? null;

        if ($pull === null) {
            return $fetched;
        }

        return [...$fetched, 'data' => ['access' => 'ready', 'pull' => [
            ...array_diff_key($pull, ['nodeId' => true, 'body' => true, 'viewed' => true]),
            'titleHtml' => Markdown::titleToHtml($pull['title']),
            'bodyHtml' => Markdown::toHtml(self::withImages($pull['body'], $repository, $number), hasLines: true),
            // The person's own unsent comments are in the draft.
            'threads' => array_values(array_filter(array_map(fn (array $thread): array => [
                ...$thread,
                'comments' => array_values(array_map(
                    fn (array $comment): array => [...array_diff_key($comment, ['body' => true, 'isPending' => true]), 'bodyHtml' => Markdown::toHtml(self::withImages($comment['body'], $repository, $number))],
                    array_filter($thread['comments'], fn (array $comment): bool => ! $comment['isPending']),
                )),
            ], $pull['threads']), fn (array $thread): bool => $thread['comments'] !== [])),
        ]]];
    }

    /**
     * The person's review so far: their pending comments on GitHub, with what they changed in Yak on top.
     *
     * @return array{comments: list<DraftComment>, viewed: object, viewedError: ?string, selfReview: array{sha: string, at: string}|null}
     */
    public static function draft(User $user, Repository $repository, int $number, ?ReviewDraft $draft): array
    {
        $pull = ReviewReads::knownPull($user, $repository, $number);
        $rows = $draft === null ? collect() : $draft->comments()->orderBy('id')->get();
        $byNode = $rows->whereNotNull('github_node_id')->keyBy('github_node_id');
        $comments = [];

        foreach ($pull['threads'] ?? [] as $thread) {
            foreach ($thread['comments'] as $comment) {
                if (! $comment['isPending']) {
                    continue;
                }

                $row = $byNode->pull($comment['id']);

                if ($row !== null && in_array($row->state, [ReviewDraftComment::DELETING, ReviewDraftComment::DELETED], true)) {
                    continue;
                }

                $line = $thread['line'] ?? $thread['originalLine'];
                $comments[] = [
                    'id' => $comment['id'],
                    'place' => $line === null ? 'all' : "code:{$thread['path']}:" . ($thread['side'] === 'old' ? 'LEFT' : 'RIGHT') . ":{$line}",
                    'startLine' => $thread['startLine'],
                    'headSha' => $row->head_sha ?? $pull['headSha'],
                    'body' => $row === null || $row->body === '' ? $comment['body'] : $row->body,
                    'quote' => null,
                    'state' => $row === null ? 'saved' : $row->state,
                    'error' => $row?->error,
                ];
            }
        }

        foreach ($rows as $row) {
            $isShown = $row->github_node_id === null
                || ($byNode->has($row->github_node_id) && $row->body !== '' && ! in_array($row->state, [ReviewDraftComment::DELETING, ReviewDraftComment::DELETED], true));

            if ($isShown) {
                $comments[] = ['id' => $row->github_node_id ?? $row->uuid, 'place' => $row->place, 'startLine' => $row->start_line, 'headSha' => $row->head_sha, 'body' => $row->body, 'quote' => $row->quote, 'state' => $row->state, 'error' => $row->error];
            }
        }

        $viewed = $pull['viewed'] ?? [];

        foreach ($draft->viewed_changes ?? [] as $path => $isViewed) {
            $viewed[$path] = $isViewed ? 'viewed' : null;
        }

        return [
            'comments' => $comments,
            // A numeric file name would turn the map into a list.
            'viewed' => (object) array_filter($viewed),
            'viewedError' => $draft?->viewed_error,
            'selfReview' => $draft?->self_reviewed_sha === null || $draft->self_reviewed_at === null ? null : ['sha' => $draft->self_reviewed_sha, 'at' => $draft->self_reviewed_at->toIso8601String()],
        ];
    }

    /**
     * Yak's newest review of the pull request, or null when it has none.
     *
     * @return array{summaryHtml: string, sha: ?string, submittedAt: ?string, url: string, findings: list<array<string, mixed>>}|null
     */
    public static function yakReview(User $user, Repository $repository, int $number): ?array
    {
        $review = PrReview::query()->where('repo', $repository->slug)->where('pr_number', $number)->whereNull('dismissed_at')->latest('id')->first();

        if ($review === null) {
            return null;
        }

        $findings = app(ThreadReviews::class)->findingsThatCount($review->pr_url);
        // "Not a problem" closes a finding for the person who said so.
        $dismissed = PrReviewRating::query()->where('user_id', $user->id)->where('value', 'down')->whereIn('pr_review_finding_id', $findings->pluck('id'))->pluck('pr_review_finding_id')->all();
        $details = ThreadReviewFindingsData::for($review->pr_url, $findings)['findings'];
        // Findings of an earlier review still count, with the lines of the commit that review read.
        $commits = $findings->mapWithKeys(fn (PrReviewFinding $finding): array => [$finding->id => $finding->review?->commit_sha_reviewed]);
        $titles = $findings->mapWithKeys(fn (PrReviewFinding $finding): array => [$finding->id => ThreadReviewsData::sentence($finding->body)]);

        return [
            'summaryHtml' => Markdown::toHtml($review->summary),
            'sha' => $review->commit_sha_reviewed,
            'submittedAt' => $review->submitted_at?->toIso8601String(),
            'url' => route('pr-reviews.for-pr', [$repository->slug, $number], absolute: false),
            'findings' => array_map(fn (array $finding): array => [
                ...array_intersect_key($finding, array_flip(['id', 'severity', 'isQuestion', 'file', 'line', 'startLine', 'restHtml', 'change'])),
                'isOpen' => $finding['isOpen'] && ! in_array($finding['id'], $dismissed, true),
                'sha' => $commits[$finding['id']] ?? null,
                'title' => $titles[$finding['id']] ?? '',
                'titleHtml' => Markdown::titleToHtml($titles[$finding['id']] ?? ''),
            ], $details),
        ];
    }

    /**
     * Uploads to a private repository load only in a browser that is signed in to GitHub, so they come through Yak. GitHub
     * writes an upload with a size as HTML, which the page strips: it becomes a Markdown image on the same line.
     */
    private static function withImages(string $markdown, Repository $repository, int $number): string
    {
        $markdown = (string) preg_replace_callback('/<img\s[^>]*?src="([^"\s]+)"[^>]*>/i', function (array $match): string {
            $alt = preg_match('/\balt="([^"\[\]]*)"/i', $match[0], $found) === 1 ? $found[1] : '';

            return "![{$alt}]({$match[1]})";
        }, $markdown);

        return (string) preg_replace_callback(self::IMAGE, fn (array $match): string => route('reviews.images.show', [$repository->slug, $number, $match[1]], absolute: false), $markdown);
    }
}
