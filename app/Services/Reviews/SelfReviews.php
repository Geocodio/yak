<?php

namespace App\Services\Reviews;

use App\Channels\GitHub\GitHubReviewsAsPerson;
use App\DataTransferObjects\PendingExistingWork;
use App\DataTransferObjects\ThreadMessageInput;
use App\Enums\MessageDelivery;
use App\Enums\TaskMode;
use App\Enums\ThreadVisibility;
use App\Models\Repository;
use App\Models\ReviewDraft;
use App\Models\ReviewDraftComment;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Threads\ExistingWork\ResolveExistingWork;
use App\Services\Threads\ThreadAccess;
use App\Services\Threads\ThreadMessageSender;
use App\Services\Threads\ThreadStarter;
use Illuminate\Support\Facades\Cache;

/**
 * What an author does with the review of their own pull request. GitHub takes no approval of one's own work, so nothing of
 * it goes there: Yak keeps the commit they called good, or gives their fixes to the thread that made the pull request.
 *
 * @phpstan-import-type DraftComment from \App\Http\Resources\ReviewPageData
 * @phpstan-import-type ReviewedPullRequest from GitHubReviewsAsPerson
 */
final class SelfReviews
{
    public function __construct(private readonly ThreadAccess $access, private readonly ThreadMessageSender $sender, private readonly ThreadStarter $starter) {}

    /** The author looked at this commit and calls it good. */
    public static function approve(ReviewDraft $draft, User $user, Repository $repository, string $headSha): void
    {
        $draft->forceFill(['self_reviewed_sha' => $headSha, 'self_reviewed_at' => now()])->save();
        $draft->comments()->where('state', ReviewDraftComment::KEPT)->delete();
        UnsentComments::count($user, $repository, $draft->number);
        PullRequestSync::followHead($repository, $draft->number, $headSha);
        $login = strtolower((string) $user->github_login);

        if ($login === '') {
            return;
        }

        // The thread list reads it from here.
        foreach (ThreadRepository::query()->where('repo', $repository->slug)->where('pull_request_number', $draft->number)->get() as $row) {
            $row->forceFill(['pull_request_reviewed_marks' => [...$row->pull_request_reviewed_marks ?? [], $login => $headSha]])->save();
        }
    }

    /**
     * Gives the comments to Yak: the open thread that holds the pull request, or a new one that continues it.
     *
     * @param  ReviewedPullRequest  $pull
     * @param  list<DraftComment>  $comments
     * @param  string  $sendKey  the same key again answers with the same thread
     */
    public function askForFixes(ReviewDraft $draft, User $user, Repository $repository, array $pull, array $comments, string $message, string $sendKey): Thread
    {
        $text = self::request($pull['number'], $comments, $message);
        $thread = self::earlier($user, $sendKey);

        if ($thread === null) {
            $thread = $this->holder($user, $repository, $draft->number);
            $thread === null
                ? $thread = $this->start($user, $repository, $draft->number, $text, $sendKey)
                : $this->sender->send($thread, $user, new ThreadMessageInput($text, null, null, $sendKey, MessageDelivery::AfterTurn, null));
        }

        Cache::put(self::sentKey($user, $sendKey), $thread->id, now()->addDay());

        foreach ($comments as $comment) {
            ReviewDrafts::deleteComment($draft, $comment['id']);
        }

        return $thread;
    }

    /** The thread that got the points of an earlier try, whose answer the page did not hear. */
    public static function earlier(User $user, string $sendKey): ?Thread
    {
        return Thread::query()->find((int) Cache::get(self::sentKey($user, $sendKey)))
            ?? Thread::query()->where('created_by_user_id', $user->id)->where('send_key', $sendKey)->first();
    }

    private static function sentKey(User $user, string $sendKey): string
    {
        return "review-fixes:{$user->id}:{$sendKey}";
    }

    private function start(User $user, Repository $repository, int $number, string $text, string $sendKey): Thread
    {
        $continues = new PendingExistingWork($number);
        $thread = $this->starter->start(
            $user, $repository->slug, TaskMode::Fix, $text, null, null,
            sendKey: $sendKey,
            visibility: $user->default_thread_visibility,
            pendingExistingWork: $continues,
            isPublishConfirmed: $user->default_thread_visibility === ThreadVisibility::Private,
        );
        ResolveExistingWork::start($thread, $continues, $user);

        return $thread;
    }

    /** The open thread that has the pull request as its own work, and that this person may write in. */
    private function holder(User $user, Repository $repository, int $number): ?Thread
    {
        $threadIds = ThreadRepository::query()->where('repo', $repository->slug)->where('pull_request_number', $number)->latest('id')->get()
            ->filter(fn (ThreadRepository $row): bool => $row->isChangesRepo())->pluck('thread_id');

        return Thread::query()->visibleTo($user)->whereIn('id', $threadIds)->latest('id')->get()
            ->first(fn (Thread $thread): bool => $thread->isOpen() && $this->access->canDrive($user, $thread));
    }

    /**
     * @param  list<DraftComment>  $comments
     */
    private static function request(int $number, array $comments, string $message): string
    {
        $points = [];

        foreach ($comments as $index => $comment) {
            $place = ReviewPlace::parse($comment['place']);
            // The whole team can open the thread, also people who cannot open the issue.
            $isIssueHidden = $place?->isPrivateIssue() ?? false;
            $label = $place?->label($comment['startLine'], $isIssueHidden);
            $quote = $comment['quote'] === null || $isIssueHidden ? '' : "\n   > " . str_replace("\n", "\n   > ", trim($comment['quote']));
            $points[] = ($index + 1) . '. ' . ($label === null ? '' : "{$label}:") . "{$quote}\n   " . str_replace("\n", "\n   ", trim($comment['body']));
        }

        return implode("\n\n", array_filter(["Fix these points from my review of pull request #{$number}.", trim($message), implode("\n", $points)]));
    }
}
