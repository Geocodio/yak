<?php

namespace App\Services\Reviews;

use App\Channels\GitHub\GitHubReviewsAsPerson;
use App\Exceptions\GitHubNeedsToken;
use App\Exceptions\GitHubRequestFailed;
use App\Exceptions\ThreadActionRefused;
use App\Jobs\Reviews\SyncReviewDraftJob;
use App\Models\Repository;
use App\Models\ReviewDraft;
use App\Models\ReviewDraftComment;
use App\Models\User;
use Closure;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * A person's review of a pull request while they write it. What has a line in the code goes to their pending review on
 * GitHub, so both places show the same; everything else waits here for the text of the review. A comment stays in Yak
 * until GitHub has it, so a refusal or a lost connection loses nothing.
 *
 * @phpstan-import-type ReviewedPullRequest from GitHubReviewsAsPerson
 */
final class ReviewDrafts
{
    private const LOCK_SECONDS = 110;

    private const ID_SECONDS = 86_400;

    public function __construct(private readonly GitHubReviewsAsPerson $github) {}

    public static function find(User $user, Repository $repository, int $number): ?ReviewDraft
    {
        return ReviewDraft::query()->where(['user_id' => $user->id, 'repository_id' => $repository->id, 'number' => $number])->first();
    }

    public static function open(User $user, Repository $repository, int $number): ReviewDraft
    {
        return ReviewDraft::query()->createOrFirst(['user_id' => $user->id, 'repository_id' => $repository->id, 'number' => $number]);
    }

    /**
     * Stores a comment, or a change to one. `$id` is the uuid the page gave it, or its id on GitHub.
     *
     * @param  bool  $isKept  true for a comment GitHub has no line for, and for every comment of a self-review
     * @param  string|null  $pageSha  the newest commit on screen, where `$headSha` can be the older one the line belongs to
     */
    public static function saveComment(ReviewDraft $draft, string $id, string $place, ?int $startLine, ?string $headSha, string $body, ?string $quote, bool $isKept, ?string $pageSha = null): void
    {
        if ($pageSha !== null && $pageSha !== $draft->head_sha) {
            $draft->forceFill(['head_sha' => $pageSha])->save();
        }

        $keys = self::keys($draft, $id);
        $nodeId = $keys['github_node_id'] ?? null;

        $draft->comments()->updateOrCreate($keys, [
            ...(isset($keys['uuid']) ? [] : ['uuid' => (string) Str::uuid()]),
            'place' => $place,
            'start_line' => $startLine,
            'head_sha' => $headSha,
            'body' => $body,
            'quote' => $quote,
            'state' => $isKept && $nodeId === null ? ReviewDraftComment::KEPT : ReviewDraftComment::SAVING,
            'error' => null,
        ]);

        self::countUnsent($draft);
        self::sync($draft);
    }

    public static function deleteComment(ReviewDraft $draft, string $id): void
    {
        $keys = self::keys($draft, $id);
        $comment = $draft->comments()->where($keys)->first();
        $nodeId = $keys['github_node_id'] ?? $comment?->github_node_id;

        if ($nodeId === null) {
            // The job that sends it now finds the row gone and takes it off GitHub again.
            $comment?->delete();
            Cache::put(self::deletedKey($draft, $id), true, self::ID_SECONDS);
            self::countUnsent($draft);

            return;
        }

        $draft->comments()->updateOrCreate($comment === null ? $keys : ['id' => $comment->id], [
            ...($comment === null ? ['uuid' => (string) Str::uuid(), 'place' => 'all', 'body' => ''] : []),
            'github_node_id' => $nodeId,
            'state' => ReviewDraftComment::DELETING,
            'error' => null,
        ]);

        self::countUnsent($draft);
        self::sync($draft);
    }

    /**
     * @param  list<string>|null  $pendingIds  the pending comments on GitHub, when the caller knows them
     */
    public static function countUnsent(ReviewDraft $draft, ?array $pendingIds = null): void
    {
        if ($draft->user !== null && $draft->repository !== null) {
            UnsentComments::count($draft->user, $draft->repository, $draft->number, $pendingIds);
        }
    }

    /**
     * @param  list<string>  $paths
     */
    public static function setViewed(ReviewDraft $draft, array $paths, bool $isViewed): void
    {
        DB::transaction(function () use ($draft, $paths, $isViewed): void {
            $stored = ReviewDraft::query()->lockForUpdate()->findOrFail($draft->id);
            $stored->forceFill(['viewed_changes' => array_replace($stored->viewed_changes ?? [], array_fill_keys($paths, $isViewed)), 'viewed_error' => null])->save();
        });

        self::sync($draft);
    }

    /** A page that sees marks GitHub did not take asks again. */
    public static function sync(ReviewDraft $draft): void
    {
        SyncReviewDraftJob::dispatch($draft->id);
    }

    /**
     * Brings GitHub up to what the person wrote and marked, and reads the pull request again. False when another job works
     * on this review now: this one then has to come back.
     *
     * @throws GitHubNeedsToken
     * @throws GitHubRequestFailed
     */
    public function flush(ReviewDraft $draft): bool
    {
        return self::lock($draft)->get(function () use ($draft): true {
            $this->push($draft);

            return true;
        });
    }

    /**
     * Sends the review: the pending one on GitHub, or a new one, with the message and the comments that have no line.
     *
     * @param  'COMMENT'|'APPROVE'|'REQUEST_CHANGES'  $event
     * @return array{url: string, comments: int}
     *
     * @throws GitHubNeedsToken
     * @throws GitHubRequestFailed
     * @throws ThreadActionRefused
     */
    public function submit(ReviewDraft $draft, string $headSha, string $event, string $message): array
    {
        return self::lock($draft)->block(60, function () use ($draft, $headSha, $event, $message): array {
            $user = $draft->user;
            $repository = $draft->repository;
            abort_if($user === null || $repository === null, 404);

            ['pull' => $before, 'pullRequestId' => $pullRequestId, 'reviewId' => $reviewId, 'reviewBody' => $written] = $this->push($draft);

            if ($draft->comments()->whereIn('state', [ReviewDraftComment::FAILED, ReviewDraftComment::DELETE_FAILED])->exists()) {
                throw new ThreadActionRefused('comments_failed', 'GitHub did not take one of your comments. Change it, delete it or try again.');
            }

            $kept = $draft->comments()->where('state', ReviewDraftComment::KEPT)->orderBy('id')->get();
            // GitHub replaces the text of the pending review, so what the person wrote there goes along.
            $body = implode("\n\n", array_filter([trim($written), self::text($message, $kept, $repository->isPublicOnGitHub())], filled(...)));
            $pending = count(UnsentComments::pendingIds($before));

            if ($event === 'COMMENT' && $body === '' && $pending === 0) {
                throw new ThreadActionRefused('empty_review', 'Write a comment or a message first.');
            }

            try {
                $url = $this->github->submit($user, $pullRequestId, $reviewId, $headSha, $event, $body);
            } catch (GitHubRequestFailed $failure) {
                // The answer can get lost after GitHub took the review: a second one would then be a duplicate.
                $sent = rescue(fn (): ?array => ReviewReads::refreshPull($user, $repository, $draft->number)['lastReview'] ?? null);

                if ($before === null || $sent === null || $sent['url'] === ($before['lastReview']['url'] ?? null)) {
                    throw $failure;
                }

                $url = $sent['url'];
            }

            // A comment the person added or changed while GitHub took the review was not in it.
            foreach ($kept as $comment) {
                self::ifUnchanged($comment, fn (ReviewDraftComment $stored) => $stored->delete());
            }

            // GitHub has no pending comment of this person any more, also when the next read fails.
            self::countUnsent($draft, []);
            rescue(fn () => ReviewReads::refreshPull($user, $repository, $draft->number));

            return ['url' => $url, 'comments' => $pending + $kept->count()];
        });
    }

    /**
     * The text of the review: the message, then each comment GitHub has no line for, with its place.
     *
     * @param  Collection<int, ReviewDraftComment>  $comments
     */
    public static function text(string $message, Collection $comments, bool $isPublic): string
    {
        $parts = [trim($message)];

        foreach ($comments as $comment) {
            $place = ReviewPlace::parse($comment->place);
            // The words of an issue stay away from people who cannot open it: on a public pull request, or of a private team.
            $isIssueHidden = $place?->kind === 'issue' && ($isPublic || $place->isPrivateIssue());
            $label = $place?->label($comment->start_line, $isIssueHidden);
            $quote = $comment->quote === null || $isIssueHidden ? '' : (string) preg_replace('/^/m', '> ', trim($comment->quote));
            $parts[] = implode("\n\n", array_filter([$label === null ? '' : "**{$label}**", $quote, trim($comment->body)], filled(...)));
        }

        return implode("\n\n", array_filter($parts, filled(...)));
    }

    /**
     * @return array{pull: ReviewedPullRequest|null, pullRequestId: string, reviewId: ?string, reviewBody: string}
     */
    private function push(ReviewDraft $draft): array
    {
        $user = $draft->user;
        $repository = $draft->repository;
        abort_if($user === null || $repository === null, 404);

        $repoFullName = $repository->github_full_name;
        $onGitHub = $this->github->pendingReview($user, $repoFullName, $draft->number) ?? throw new GitHubRequestFailed('GitHub cannot find this pull request.');
        $reviewId = $onGitHub['reviewId'];

        foreach ($draft->comments()->whereIn('state', [ReviewDraftComment::SAVING, ReviewDraftComment::DELETING])->orderBy('id')->get() as $comment) {
            try {
                $reviewId = $this->pushComment($user, $repoFullName, $onGitHub, $reviewId, $comment);
            } catch (GitHubRequestFailed $failure) {
                $isDeletion = $comment->state === ReviewDraftComment::DELETING;
                self::settle($comment, $isDeletion ? ReviewDraftComment::DELETE_FAILED : ReviewDraftComment::FAILED, ['error' => $isDeletion ? 'GitHub did not delete this comment.' : $failure->getMessage()]);
            }
        }

        [$viewedError, $refused] = $this->pushViewed($user, $onGitHub['pullRequestId'], $draft);
        $pull = ReviewReads::refreshPull($user, $repository, $draft->number);
        // GitHub's own answer shows them from now on.
        $draft->comments()->whereIn('state', [ReviewDraftComment::SAVED, ReviewDraftComment::DELETED])->delete();

        if ($pull !== null) {
            // GitHub can delete a comment and lose only its answer.
            $draft->comments()->where('state', ReviewDraftComment::DELETE_FAILED)->whereNotIn('github_node_id', UnsentComments::pendingIds($pull))->delete();
        }

        if ($pull !== null) {
            // A file that left the pull request can never be marked, and the person sees it no more.
            self::forgetViewed($draft, array_diff_key($refused, $pull['viewed']));
            $refused = array_intersect_key($refused, $pull['viewed']);
        }

        $viewedError ??= $refused === [] ? null : 'GitHub refused the mark of ' . implode(', ', array_keys($refused)) . '.';

        if ($viewedError !== null) {
            $draft->newQuery()->whereKey($draft->id)->update(['viewed_error' => $viewedError]);
        }

        return ['pull' => $pull, 'pullRequestId' => $onGitHub['pullRequestId'], 'reviewId' => $reviewId, 'reviewBody' => $onGitHub['reviewBody']];
    }

    /**
     * @param  array{pullRequestId: string, headSha: string, reviewId: ?string, reviewBody: string, comments: list<array{id: string, path: string, side: 'new'|'old', line: ?int, startLine: ?int, body: string}>}  $onGitHub
     * @return string|null the pending review, which the first comment starts
     */
    private function pushComment(User $user, string $repoFullName, array $onGitHub, ?string $reviewId, ReviewDraftComment $comment): ?string
    {
        if ($comment->state === ReviewDraftComment::DELETING) {
            $this->github->deleteComment($user, (string) $comment->github_node_id);
            self::settle($comment, ReviewDraftComment::DELETED);

            return $reviewId;
        }

        if ($comment->github_node_id !== null && $this->github->updateComment($user, $comment->github_node_id, $comment->body)) {
            self::settle($comment, ReviewDraftComment::SAVED);

            return $reviewId;
        }

        $place = ReviewPlace::parse($comment->place);

        // A line number means the diff the person saw. When the file changed since, GitHub would put the comment on another line.
        if ($place?->kind !== 'code' || ($comment->head_sha !== null && $comment->head_sha !== $onGitHub['headSha'] && ! ReviewReads::isUnchanged($repoFullName, (string) $place->subject, $comment->head_sha, $onGitHub['headSha']))) {
            self::settle($comment, ReviewDraftComment::KEPT, ['github_node_id' => null]);

            return $reviewId;
        }

        $side = $place->side === 'LEFT' ? 'old' : 'new';
        $startLine = $comment->start_line === $place->line ? null : $comment->start_line;
        // The answer to an earlier try can be lost: GitHub then has the comment already.
        $nodeId = array_find($onGitHub['comments'], fn (array $known): bool => [$known['path'], $known['side'], $known['line'], $known['startLine'], $known['body']] === [$place->subject, $side, $place->line, $startLine, $comment->body])['id'] ?? null;

        if ($nodeId === null) {
            $reviewId ??= $this->github->startReview($user, $onGitHub['pullRequestId'], $comment->draft->head_sha ?? $comment->head_sha ?? $onGitHub['headSha']);
            $nodeId = $this->github->addComment($user, $reviewId, (string) $place->subject, $side, (int) $place->line, $startLine, $comment->body);
        }

        if ($nodeId === null) {
            self::settle($comment, ReviewDraftComment::KEPT);

            return $reviewId;
        }

        Cache::put(self::idKey($comment->review_draft_id, $comment->uuid), $nodeId, self::ID_SECONDS);

        if (Cache::has("review-comment-deleted:{$comment->review_draft_id}:{$comment->uuid}")) {
            $this->github->deleteComment($user, $nodeId);
        }

        self::settle($comment, ReviewDraftComment::SAVED, ['github_node_id' => $nodeId]);

        return $reviewId;
    }

    /**
     * @return array{string|null, array<string, bool>} why GitHub did not answer, and the marks it refused, which stay for the next try
     */
    private function pushViewed(User $user, string $pullRequestId, ReviewDraft $draft): array
    {
        /** @var array<string, bool> $changes */
        $changes = $draft->refresh()->viewed_changes ?? [];

        $refused = [];

        // One request at a time, so a failure later on keeps only what GitHub has not taken.
        foreach (array_chunk($changes, GitHubReviewsAsPerson::VIEWED_PER_REQUEST, preserve_keys: true) as $chunk) {
            try {
                $refusedNow = $this->github->setViewed($user, $pullRequestId, $chunk);
            } catch (GitHubRequestFailed $failure) {
                return [$failure->getMessage(), $refused];
            }

            self::forgetViewed($draft, array_diff_key($chunk, array_flip($refusedNow)));
            $refused = array_replace($refused, array_intersect_key($chunk, array_flip($refusedNow)));
        }

        return [null, $refused];
    }

    /**
     * @param  array<string, bool>  $answered  the marks that GitHub took, or can never take
     */
    private static function forgetViewed(ReviewDraft $draft, array $answered): void
    {
        DB::transaction(function () use ($draft, $answered): void {
            $stored = ReviewDraft::query()->lockForUpdate()->findOrFail($draft->id);
            // A mark the person changed again meanwhile stays for the next job.
            $left = array_filter($stored->viewed_changes ?? [], fn (bool $isViewed, string|int $path): bool => ($answered[$path] ?? null) !== $isViewed, ARRAY_FILTER_USE_BOTH);
            $stored->forceFill(['viewed_changes' => $left === [] ? null : $left, 'viewed_error' => null])->save();
        });
    }

    /**
     * Writes the outcome of one comment, unless the person changed it while GitHub was asked: the next job sends that change.
     *
     * @param  array<string, string|null>  $attributes
     */
    private static function settle(ReviewDraftComment $comment, string $state, array $attributes = []): void
    {
        $isSame = self::ifUnchanged($comment, fn (ReviewDraftComment $stored) => $stored->forceFill(['state' => $state, ...$attributes])->save());

        if (! $isSame && isset($attributes['github_node_id'])) {
            ReviewDraftComment::query()->whereKey($comment->id)->update(['github_node_id' => $attributes['github_node_id']]);
        }
    }

    /**
     * Runs the write only while the stored comment has the same words. PHP compares them: for MariaDB "Id" equals "ID".
     *
     * @param  Closure(ReviewDraftComment): mixed  $write
     */
    private static function ifUnchanged(ReviewDraftComment $comment, Closure $write): bool
    {
        return DB::transaction(function () use ($comment, $write): bool {
            $stored = ReviewDraftComment::query()->lockForUpdate()->find($comment->id);

            if ($stored === null || $stored->state !== $comment->state || $stored->body !== $comment->body) {
                return false;
            }

            $write($stored);

            return true;
        });
    }

    /**
     * How to find the row of a comment: a page can still name a comment by its uuid when GitHub has it by now.
     *
     * @return array{uuid: string}|array{github_node_id: string}
     */
    private static function keys(ReviewDraft $draft, string $id): array
    {
        if (! Str::isUuid($id)) {
            return ['github_node_id' => $id];
        }

        $nodeId = $draft->comments()->where('uuid', $id)->exists() ? null : Cache::get(self::idKey($draft->id, $id));

        return $nodeId === null ? ['uuid' => $id] : ['github_node_id' => $nodeId];
    }

    private static function idKey(int $draftId, string $uuid): string
    {
        return "review-comment-id:{$draftId}:{$uuid}";
    }

    private static function deletedKey(ReviewDraft $draft, string $uuid): string
    {
        return "review-comment-deleted:{$draft->id}:{$uuid}";
    }

    /**
     * One job at a time per review: two at once would each start a pending review.
     */
    private static function lock(ReviewDraft $draft): Lock
    {
        return Cache::lock("review-draft:{$draft->id}", self::LOCK_SECONDS);
    }

    /**
     * Ends the comments that still wait for GitHub, after a job that could not reach it at all.
     */
    public static function failWaiting(ReviewDraft $draft, string $reason): void
    {
        $draft->comments()->where('state', ReviewDraftComment::SAVING)->update(['state' => ReviewDraftComment::FAILED, 'error' => $reason]);
        $draft->comments()->where('state', ReviewDraftComment::DELETING)->update(['state' => ReviewDraftComment::DELETE_FAILED, 'error' => 'GitHub did not delete this comment.']);

        if ($draft->refresh()->viewed_changes !== null) {
            $draft->forceFill(['viewed_error' => $reason])->save();
        }
    }

    public static function reason(Throwable $exception): string
    {
        return $exception instanceof GitHubNeedsToken || $exception instanceof GitHubRequestFailed ? $exception->getMessage() : 'GitHub did not answer.';
    }
}
