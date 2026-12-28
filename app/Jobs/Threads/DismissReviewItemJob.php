<?php

namespace App\Jobs\Threads;

use App\Channels\GitHub\AppService;
use App\Models\PrReviewFinding;
use App\Models\Repository;
use App\Models\ReviewAddressItem;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Services\Threads\Reviews\ReviewReplyBody;
use App\Services\Threads\ThreadPageRevision;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;
use Throwable;

/**
 * The GitHub side of a person's "Don't fix" on a finding: the finding stays settled for the lines it was raised on, and
 * its review thread gets a reply and is resolved. The earlier findings that raised the same problem close with it. A teammate's item needs nothing here: a won't-fix answer to a teammate
 * waits for a person to write it.
 */
class DismissReviewItemJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public readonly int $itemId)
    {
        $this->onQueue('yak-interactive');
    }

    public function handle(AppService $github): void
    {
        $item = ReviewAddressItem::query()->find($this->itemId);
        $finding = $item === null || $item->kind !== ReviewAddressItem::KIND_FINDING ? null : PrReviewFinding::query()->find($item->subjectId());

        if ($item === null || $finding === null || $item->status !== 'wont_fix') {
            return;
        }

        $installationId = (int) config('yak.channels.github.installation_id');
        $repoFullName = Repository::githubNameFor($item->repo);
        $earlier = PrReviewFinding::query()->with('comment')->findMany(PrReviewFinding::earlierIds($finding->id, PrReviewFinding::repeatsOf($item->pr_url)))
            ->filter(fn (PrReviewFinding $earlier): bool => $earlier->isOpen());
        $commentIds = array_values($earlier->map(fn (PrReviewFinding $earlier): ?int => $earlier->comment?->github_comment_id)->filter()->map(fn (mixed $id): int => (int) $id)->all());
        $sha = ThreadRepository::query()->where('thread_id', $item->thread_id)->where('pull_request_url', $item->pr_url)->value('pull_request_head_sha');

        // The pressed finding closes last: while it is open, the page shows the problem once.
        foreach ([...$earlier, $finding] as $settled) {
            $content = $sha === null ? null : rescue(fn (): ?string => $github->getFileContents($installationId, $repoFullName, $settled->file_path, (string) $sha), null, false);
            $content === null ? $settled->update(['resolution_status' => PrReviewFinding::STATUS_WONT_FIX]) : $settled->markWontFix($content);
            // An open comment holds Yak's approval, also when the file could not be read.
            $settled->comment?->update(['resolution_status' => PrReviewFinding::STATUS_WONT_FIX]);
        }

        $github->resolveReviewThreadsOf($installationId, $repoFullName, $item->pr_number, $commentIds);
        $comment = $finding->comment;

        if ($comment === null || $item->reply_status === 'posted') {
            ThreadPageRevision::bump($item->thread_id);

            return;
        }

        $body = ReviewReplyBody::isLimited(Thread::query()->withoutGlobalScopes()->find($item->thread_id), $item->repo)
            ? ReviewReplyBody::NOT_FIXING
            : 'Not fixing this: decided in the thread.';

        try {
            $reply = $github->replyToReviewComment($installationId, $repoFullName, $item->pr_number, (int) $comment->github_comment_id, $body);
            $comment->update(['resolution_reply_github_id' => isset($reply['id']) ? (int) $reply['id'] : null]);
            $item->update(['reply_status' => 'posted', 'reply_body' => $body]);
            $github->resolveReviewThreadsOf($installationId, $repoFullName, $item->pr_number, [(int) $comment->github_comment_id]);
        } catch (Throwable $exception) {
            report($exception);
            $item->update(['reply_status' => 'failed', 'reply_error' => Str::limit($exception->getMessage(), 250)]);
        }

        ThreadPageRevision::bump($item->thread_id);
    }
}
