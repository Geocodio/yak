<?php

namespace App\Jobs\Threads;

use App\Channels\GitHub\AppService;
use App\Enums\TaskMode;
use App\Enums\ThreadBlockReason;
use App\Enums\TurnMessageKind;
use App\Enums\TurnState;
use App\Models\Repository;
use App\Models\ReviewAddressItem;
use App\Models\ReviewAddressRound;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadComment;
use App\Models\ThreadRepository;
use App\Models\ThreadTurnMessage;
use App\Models\YakTask;
use App\Services\Threads\PullRequests\PullRequestFacts;
use App\Services\Threads\Reviews\FeedbackNotices;
use App\Services\Threads\Reviews\ReviewAddressRounds;
use App\Services\Threads\Reviews\ReviewFixTurn;
use App\Services\Threads\ThreadReviews;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The end of a fix turn, read by the server and not trusted to the agent: the commits the turn pushed (from GitHub,
 * between the head before and after the turn), the round when the agent forgot to ask for it, and a stop when the turn
 * failed, was stopped by a person, or pushed nothing with items open. A pull request that ended meanwhile gets nothing.
 */
class FinishFixTurnJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /** Waiting for GitHub to show a push takes tries too; errors end the job after three. */
    public int $tries = 20;

    public int $maxExceptions = 3;

    /** GitHub can show the old head of a pull request for most of a minute after a push. */
    private const PUSH_SHOWS_MINUTES = 2;

    /** A lock whose job was lost must not keep the sweep from sending it again. */
    public int $uniqueFor = 900;

    public function __construct(public readonly int $taskRunId)
    {
        $this->onQueue('yak-interactive');
    }

    public function uniqueId(): string
    {
        return (string) $this->taskRunId;
    }

    public function handle(AppService $github, ReviewAddressRounds $rounds, ThreadReviews $reviews, PullRequestFacts $facts): void
    {
        $run = TaskRun::query()->find($this->taskRunId);
        $thread = $run === null ? null : Thread::query()->withoutGlobalScopes()->find($run->thread_id);

        if ($run === null || $thread === null) {
            return;
        }

        foreach (ThreadRepository::query()->where('thread_id', $thread->id)->where('review_fix_run_id', $run->id)->get() as $row) {
            if (! $this->finish($github, $rounds, $reviews, $facts, $thread, $run, $row)) {
                $this->release(10);

                continue;
            }

            // Last and together: who asked for the fixes is read from the items of the run, also when the job is tried again.
            DB::transaction(function () use ($run, $row): void {
                $this->releasePresses($run, $row);
                ThreadRepository::query()->whereKey($row->id)->where('review_fix_run_id', $run->id)->update(['review_fix_run_id' => null]);
            });
            AdvanceReviewLoopJob::dispatch((string) $row->pull_request_url);
            rescue(fn () => app(FeedbackNotices::class)->answersReady($run, $row));
        }
    }

    /**
     * A turn that did not get to what a person pressed gives it back, so the next fix turn takes it up. A turn that ran
     * to its end and left it does so once: after that a fix is held with the reason, and a revert or a switch goes away,
     * so the item shows its last result and can be pressed again.
     */
    private function releasePresses(TaskRun $run, ThreadRepository $row): void
    {
        $endedEarly = $run->turn_state !== TurnState::Completed || $run->endedInError() || ReviewFixTurn::wasAskedToFinish($run);
        $left = ReviewAddressItem::query()->where('task_run_id', $run->id)->where('pr_url', $row->pull_request_url)->whereNotNull('request')
            ->whereIn('status', ['queued', 'fixing'])->get();

        foreach ($left as $item) {
            match (true) {
                $endedEarly || Cache::add("review-press-again:{$item->id}", true, now()->addDay()) => $item->update(['task_run_id' => null, 'status' => 'queued']),
                $item->request === 'fix' => $item->update(['status' => 'held', 'why' => 'Yak did not finish this in two tries.']),
                default => $item->delete(),
            };
        }
    }

    /** @return bool false when GitHub does not show the push of the turn yet, so the job must look again */
    private function finish(AppService $github, ReviewAddressRounds $rounds, ThreadReviews $reviews, PullRequestFacts $facts, Thread $thread, TaskRun $run, ThreadRepository $row): bool
    {
        if ($run->turn_state === TurnState::Interrupted) {
            if (! $this->reopenUnpushedFixes($github, $run, $row)) {
                return false;
            }

            $row->forceFill(['review_stopped_for' => $run->stopped_by_user_id !== null ? 'person' : 'failed'])->save();

            return true;
        }

        if ($run->endedInError() || $run->turn_state !== TurnState::Completed) {
            if (! $this->reopenUnpushedFixes($github, $run, $row)) {
                return false;
            }

            // A usage limit waits for Continue, also when a person writes to the thread before that.
            $row->forceFill(['review_stopped_for' => $thread->blocked_reason === ThreadBlockReason::UsageLimit ? 'usage_limit' : 'failed'])->save();

            return true;
        }

        $installationId = (int) config('yak.channels.github.installation_id');
        $pullRequest = $github->getPullRequestOrFail($installationId, Repository::githubNameFor($row->repo), (int) $row->pull_request_number);

        // Merged or closed while the turn ran: no reply, no review.
        if ($pullRequest === null || ($pullRequest['state'] ?? null) !== 'open' || ! isset($pullRequest['head']['sha'])) {
            return true;
        }

        if ($this->isPushStillHidden($run, $row, (string) $pullRequest['head']['sha'])) {
            return false;
        }

        $facts->recordPullRequest($pullRequest, Repository::githubNameFor($row->repo));
        $head = (string) $pullRequest['head']['sha'];
        $base = $row->review_fix_base_sha;
        $hasPushed = $base !== null && $head !== $base;
        $items = ReviewAddressItem::query()->where('task_run_id', $run->id)->where('pr_url', $row->pull_request_url)->get();
        // Without a push nothing was fixed, whatever the plan says. An item that waits on a question is the person's.
        $hasOpenItems = $items->whereIn('status', ['queued', 'fixing', 'fixed'])->isNotEmpty();
        $round = ReviewAddressRound::query()->where('task_run_id', $run->id)->where('pr_url', $row->pull_request_url)->latest('id')->first();

        if (! $hasPushed && $hasOpenItems) {
            $reopened = $this->reopenFixes($github, $run, $row, $head);

            if (ReviewFixTurn::wasAskedToFinish($run)) {
                // The loop takes the items up again after the person's message.
                return true;
            }

            // A turn that found its items fixed already pushes nothing and still got on: the loop goes on with the rest.
            $hasSettled = ReviewAddressItem::query()->whereKey($items->modelKeys())->whereNotIn('status', ReviewAddressItem::OPEN_STATUSES)->exists();

            if ($reopened > 0 || ! $hasSettled) {
                $row->forceFill(['review_stopped_for' => 'no_push'])->save();

                return true;
            }
        }

        if ($round === null) {
            $reviewRow = $reviews->rowFor($thread, (int) $row->pull_request_number, $row->repo);

            if ($reviewRow === null) {
                return true;
            }

            $round = $rounds->finish($thread, $run, null, $reviewRow, $hasPushed ? $head : null, null, startsReview: $hasPushed);
        }

        // Yak can name a commit that is not the one it pushed.
        if ($hasPushed && filled($round->sha) && ! str_starts_with($head, $round->sha)) {
            $round->update(['sha' => $head]);
        }

        $round->update(['pushed_shas' => $this->pushedShas($github, $installationId, $row, $run, $base, $head, $hasPushed)]);

        return true;
    }

    /**
     * Yak marks an item fixed when its commit exists, before the push at the end of the turn. A turn that
     * stopped early reopens its fixes only when GitHub's head is still the base of the turn: fixes it pushed before it
     * stopped stay fixed.
     *
     * @return bool false when GitHub does not show the push of the turn yet, so the job must look again
     */
    private function reopenUnpushedFixes(AppService $github, TaskRun $run, ThreadRepository $row): bool
    {
        $installationId = (int) config('yak.channels.github.installation_id');
        $head = $github->getPullRequestOrFail($installationId, Repository::githubNameFor($row->repo), (int) $row->pull_request_number)['head']['sha'] ?? null;

        if ($head !== null && $this->isPushStillHidden($run, $row, (string) $head)) {
            return false;
        }

        if ($head === null || $row->review_fix_base_sha === null || $head === $row->review_fix_base_sha) {
            $this->reopenFixes($github, $run, $row, $head === null ? null : (string) $head);
        }

        return true;
    }

    /**
     * Opens the fixes of a turn without a push again, and returns how many. A fix whose commit is in the head already was
     * pushed by an earlier turn and stays fixed; a commit GitHub does not know was never pushed.
     */
    private function reopenFixes(AppService $github, TaskRun $run, ThreadRepository $row, ?string $head): int
    {
        $installationId = (int) config('yak.channels.github.installation_id');
        $lost = ReviewAddressItem::query()->where('task_run_id', $run->id)->where('pr_url', $row->pull_request_url)->where('status', 'fixed')->get()
            ->reject(fn (ReviewAddressItem $item): bool => $head !== null && filled($item->sha)
                && (str_starts_with($head, $item->sha) || rescue(fn (): bool => $github->isAncestor($installationId, Repository::githubNameFor($row->repo), $item->sha, $head), false, false)));

        return ReviewAddressItem::query()->whereKey($lost->modelKeys())->update(['status' => 'fixing']);
    }

    /**
     * Whether the turn says it pushed a commit that is not the head GitHub shows. After the wait GitHub is right: the
     * push did not happen, or somebody pushed on top of it.
     */
    private function isPushStillHidden(TaskRun $run, ThreadRepository $row, string $head): bool
    {
        if ($run->finished_at === null || $run->finished_at->lessThan(now()->subMinutes(self::PUSH_SHOWS_MINUTES))) {
            return false;
        }

        $pushed = ReviewAddressRound::query()->where('task_run_id', $run->id)->where('pr_url', $row->pull_request_url)->latest('id')->value('sha');

        if (filled($pushed)) {
            return ! str_starts_with($head, (string) $pushed);
        }

        return $head === $row->review_fix_base_sha
            && ReviewAddressItem::query()->where('task_run_id', $run->id)->where('pr_url', $row->pull_request_url)->where('status', 'fixed')->exists();
    }

    /**
     * Whether a fix answers a comment of the pull request's own author, also one inside a teammate's thread. The author
     * then steered Yak's commits, and their own pull request needs somebody else's approval. An unknown author counts. A choice among
     * the options Yak itself offered does not: its words are Yak's, and Yak reviews the result.
     */
    private function hasAuthorRequest(ThreadRepository $row, TaskRun $run): bool
    {
        $author = $row->pull_request_author_login;
        $items = ReviewAddressItem::query()->where('task_run_id', $run->id)->where('pr_url', $row->pull_request_url)->where('source', 'teammate')->get();

        return $items->isNotEmpty() && ($author === null || $items->contains(fn (ReviewAddressItem $item): bool => $item->comment_authors === null || $item->comment_authors === []
            || in_array(strtolower($author), array_map(strtolower(...), $item->comment_authors), true)));
    }

    /**
     * The commits between the head before and after the turn, read from GitHub. Null when anything is uncertain: no
     * base, the sandbox held other work at the start, a person spoke in the turn, another turn started since, the list
     * is cut short, or a commit is older than the turn. An approval depends on it.
     *
     * @return list<string>|null
     */
    private function pushedShas(AppService $github, int $installationId, ThreadRepository $row, TaskRun $run, ?string $base, string $head, bool $hasPushed): ?array
    {
        $didPersonSpeak = ThreadTurnMessage::query()->where('task_run_id', $run->id)->whereNotNull('author_user_id')->exists()
            || ThreadTurnMessage::query()->where('task_run_id', $run->id)->where('kind', TurnMessageKind::Prompt)->where('source', '!=', 'system')->exists()
            // Comments and notes ride in front of the turn's text, and they can ask for other work.
            || ThreadComment::query()->where('delivered_task_run_id', $run->id)->exists()
            || ThreadTurnMessage::query()->where('task_run_id', $run->id)->whereNotNull('pending_steering_message_id')->exists();

        // The head was read before this, so another turn that pushed into the range exists by now.
        $hasLaterTurn = TaskRun::query()->where('thread_id', $run->thread_id)->where('id', '>', $run->id)->exists();
        // Another thread, or a request on GitHub, can push to the same pull request at the same time.
        $hasOtherTurn = TaskRun::query()
            ->whereKeyNot($run->id)
            ->where(fn ($runs) => $runs->whereNull('mode')->orWhere('mode', '!=', TaskMode::Review))
            ->where(fn ($runs) => $runs
                ->whereIn('thread_id', ThreadRepository::query()->where('pull_request_url', $row->pull_request_url)->where('thread_id', '!=', $run->thread_id)->select('thread_id'))
                ->orWhereIn('yak_task_id', YakTask::query()->withoutGlobalScopes()->where('pr_url', $row->pull_request_url)->select('id')))
            ->where(fn ($runs) => $runs->whereNull('finished_at')->orWhere('finished_at', '>=', $run->started_at))
            ->exists();

        if ($base === null || $didPersonSpeak || $this->hasAuthorRequest($row, $run) || $hasLaterTurn || $hasOtherTurn || $run->finished_at === null || $row->review_fix_is_clean !== true) {
            return null;
        }

        if (! $hasPushed) {
            return [];
        }

        if (! $github->isAncestor($installationId, Repository::githubNameFor($row->repo), $base, $head)) {
            return null;
        }

        $comparison = $github->compareForReview($installationId, Repository::githubNameFor($row->repo), $base, $head);

        if ($comparison['isTruncated'] || $comparison['commits'] === []) {
            return null;
        }

        foreach ($comparison['commits'] as $commit) {
            if ($commit['at'] === null || CarbonImmutable::parse($commit['at'])->lessThan($run->started_at->startOfSecond())) {
                return null;
            }
        }

        return array_map(fn (array $commit): string => $commit['sha'], $comparison['commits']);
    }
}
