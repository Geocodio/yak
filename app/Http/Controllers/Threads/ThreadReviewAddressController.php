<?php

namespace App\Http\Controllers\Threads;

use App\Exceptions\ThreadActionRefused;
use App\Http\Controllers\Controller;
use App\Http\Requests\Threads\Reviews\AddressReviewRequest;
use App\Http\Requests\Threads\Reviews\PostReviewReplyRequest;
use App\Http\Requests\Threads\Reviews\ReviewItemActionRequest;
use App\Http\Requests\Threads\Reviews\ReviewLoopActionRequest;
use App\Http\Requests\Threads\Reviews\ReviewPullRequestOnceRequest;
use App\Http\Requests\Threads\Reviews\SaveReviewDraftRequest;
use App\Http\Requests\Threads\Reviews\SendReviewAnswersRequest;
use App\Http\Requests\Threads\Reviews\TakeOffReviewItemRequest;
use App\Http\Requests\Threads\Reviews\UpdateReviewReplyRequest;
use App\Jobs\Threads\DismissReviewItemJob;
use App\Jobs\Threads\PostReviewReplyJob;
use App\Jobs\Threads\ResumeDeepReviewJob;
use App\Jobs\Threads\ReviewPullRequestOnceJob;
use App\Models\ActionRun;
use App\Models\ReviewAddressItem;
use App\Models\ReviewQuestionCard;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Remote\ActionRuns;
use App\Services\Threads\Reviews\FeedbackActions;
use App\Services\Threads\Reviews\ReviewAddressFlow;
use App\Services\Threads\Reviews\ReviewAddressItems;
use App\Services\Threads\Reviews\ReviewLoop;
use App\Services\Threads\Reviews\ReviewLoopActions;
use App\Services\Threads\Reviews\ReviewQuestionCards;
use App\Services\Threads\ThreadPageRevision;
use App\Services\Threads\ThreadReviews;
use App\Services\Threads\ThreadTurns;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;

/**
 * The buttons of addressing review feedback in a thread: Address, Apply, the review question card, taking an item off
 * the plan, the replies to teammates, "Review this PR once" and "Resume" of a held deep review. Anyone who can drive the thread may press them; the
 * job behind "Review this PR once" also checks write access to the repository. Nothing here calls GitHub: a turn
 * starts, or a job is queued.
 */
class ThreadReviewAddressController extends Controller
{
    public function address(AddressReviewRequest $request, Thread $thread, ReviewAddressFlow $flow): RedirectResponse
    {
        $number = $request->validated('number');

        return $this->attempt(fn (): string => $flow->address($thread, $this->person(), $number === null ? null : (int) $number, $request->validated('repo'))->notice ?? 'Yak is addressing the review feedback.');
    }

    /**
     * Keeps the person's unsent pick and note; answers JSON so typing never reloads the page.
     */
    public function draft(SaveReviewDraftRequest $request, Thread $thread, ReviewQuestionCard $card, ReviewQuestionCards $cards): JsonResponse
    {
        $this->guard($thread, $card->thread_id);

        try {
            $cards->saveDraft($card, $this->person(), (string) $request->validated('step'), ['choices' => $request->validated('choices'), 'other' => $request->validated('other')]);
        } catch (ThreadActionRefused $refusal) {
            return response()->json(['message' => $refusal->getMessage()], 422);
        }

        return response()->json(['saved' => true]);
    }

    public function send(SendReviewAnswersRequest $request, Thread $thread, ReviewQuestionCard $card, ReviewQuestionCards $cards): RedirectResponse
    {
        $this->guard($thread, $card->thread_id);

        try {
            $cards->send($thread, $card, $this->person(), (int) $request->validated('version'), $request->validated('steps'));
        } catch (ThreadActionRefused $refusal) {
            return back()->withErrors(['answers' => $refusal->getMessage()]);
        }

        return back()->with('success', 'Answers sent.');
    }

    /**
     * A person's press on one review item. It writes rows and wakes the loop; GitHub work waits for a job.
     */
    public function item(ReviewItemActionRequest $request, Thread $thread, ReviewAddressItems $items, ReviewLoop $loop): RedirectResponse
    {
        $row = $this->pullRequest($thread, $request->validated('repo'), (int) $request->validated('number'), $items);
        $url = (string) $row['pullRequest']['url'];
        // A main thread also shows the pull requests of its sub-threads; the press belongs to the one that fixes it.
        $holder = Thread::query()->withoutGlobalScopes()->findOrFail((int) $row['threadId']);
        $key = (string) $request->validated('key');
        $person = $this->person();

        match ($action = (string) $request->validated('action')) {
            'undo' => $items->undo($holder, $key),
            'dismiss' => $this->dismiss($items->dismiss($holder, $person, $url, $key)),
            default => $items->request($holder, $person, $url, $key, match ($action) {
                'option' => 'option:' . $request->validated('option'),
                'revert' => 'revert',
                default => 'fix',
            }, $request->validated('hash')),
        };

        match ($action) {
            'undo' => null,
            'dismiss' => $loop->itemDismissed($url),
            default => $loop->personActed($url),
        };

        return back()->with('success', match ($action) {
            'undo' => 'Request taken back.',
            'dismiss' => 'Yak will not fix it.',
            default => 'Yak will take it up.',
        });
    }

    /**
     * A press on a whole pull request: Fix everything, Continue or Review again.
     */
    public function loop(ReviewLoopActionRequest $request, Thread $thread, ReviewAddressItems $items, ReviewLoopActions $actions): RedirectResponse
    {
        $row = $this->pullRequest($thread, $request->validated('repo'), (int) $request->validated('number'), $items);
        $holder = Thread::query()->withoutGlobalScopes()->findOrFail((int) $row['threadId']);
        $held = ThreadRepository::query()->where('thread_id', $holder->id)->where('pull_request_url', $row['pullRequest']['url'])->firstOrFail();

        /** @var 'fix_all'|'continue'|'review' $action */
        $action = $request->validated('action');
        $actions->run($holder, $held, $action, $this->person());

        return back()->with('success', 'Done.');
    }

    private function dismiss(ReviewAddressItem $item): void
    {
        if ($item->kind === ReviewAddressItem::KIND_FINDING) {
            DismissReviewItemJob::dispatch($item->id);
        }
    }

    /**
     * The pull request of the thread the press is about: one it holds as primary.
     *
     * @return array<string, mixed>
     */
    private function pullRequest(Thread $thread, string $repo, int $number, ReviewAddressItems $items): array
    {
        return collect($items->pullRequests($thread, $number))->first(fn (array $row): bool => $row['pullRequest']['repo'] === $repo) ?? abort(404);
    }

    public function takeOff(TakeOffReviewItemRequest $request, Thread $thread, ReviewAddressItem $item, ReviewAddressItems $items, ThreadTurns $turns): RedirectResponse
    {
        $this->guard($thread, $item->thread_id);

        return $this->attempt(function () use ($thread, $item, $items, $turns): string {
            $items->takeOff($item, $this->person());

            if (ThreadTurns::runningTurn($thread)?->id === $item->task_run_id) {
                $turns->steer($thread, "{$this->person()->name} took {$item->item_key} off the plan. Leave it as it is.", null, null);
            }

            return 'Taken off the plan.';
        });
    }

    public function updateReply(UpdateReviewReplyRequest $request, Thread $thread, ReviewAddressItem $item): RedirectResponse
    {
        $this->guard($thread, $item->thread_id);
        $changed = ReviewAddressItem::query()->whereKey($item->id)
            ->where(fn (Builder $query) => $query->whereNull('reply_status')->orWhereNotIn('reply_status', ['posting', 'posted']))
            ->update(['reply_body' => (string) $request->validated('body'), 'reply_status' => 'ready', 'reply_error' => null, 'reply_decided_by_user_id' => $this->person()->id]);
        abort_if($changed === 0, 422, 'The reply is already posted.');
        ThreadPageRevision::bump($thread->id);

        return back();
    }

    public function postReply(PostReviewReplyRequest $request, Thread $thread, ReviewAddressItem $item): RedirectResponse
    {
        $this->guard($thread, $item->thread_id);
        $person = $this->person();
        $body = $request->validated('body');
        $asComment = $request->boolean('as_comment');
        $seen = $item->reply_body;

        // One press at a time: the check, the text that goes out and the run belong together.
        DB::transaction(function () use ($thread, $item, $person, $body, $asComment, $seen): void {
            Thread::query()->withoutGlobalScopes()->whereKey($thread->id)->lockForUpdate()->first();
            // An edit of the text takes only the row of the item, so it waits here too.
            ReviewAddressItem::query()->whereKey($item->id)->lockForUpdate()->first();
            $item->refresh();
            abort_unless($item->isFromTeammate() && $item->reply_body !== null && $item->reply_status !== 'posted', 422, 'There is no reply to post.');

            if (FeedbackActions::isSameOnItsWay($thread, $item, $person, $body)) {
                return;
            }

            // An older page sends no text; then the stored one must be the one the request found.
            abort_if($body === null && $item->reply_body !== $seen, 422, 'The reply changed. Read it again before you send it.');
            $item->update(['reply_body' => $body ?? $item->reply_body, 'reply_status' => 'posting', 'reply_error' => null, 'reply_decided_by_user_id' => $person->id]);
            ActionRuns::startAndDispatch($thread, PostReviewReplyJob::kind($item->id), $person, fn (ActionRun $run) => PostReviewReplyJob::dispatch($run->id, $item->id, $person->id, $asComment)->afterCommit());
        });

        return back();
    }

    public function once(ReviewPullRequestOnceRequest $request, Thread $thread, int $number, ThreadReviews $reviews): RedirectResponse
    {
        $repo = (string) $request->validated('repo');
        abort_if($reviews->rowFor($thread, $number, $repo) === null, 404);

        $person = $this->person();
        ActionRuns::startAndDispatch($thread, ReviewPullRequestOnceJob::kind($repo, $number), $person, fn (ActionRun $run) => ReviewPullRequestOnceJob::dispatch($run->id, $person->id, $repo, $number));

        return back();
    }

    public function resumeDeep(ReviewPullRequestOnceRequest $request, Thread $thread, int $number, ThreadReviews $reviews): RedirectResponse
    {
        $repo = (string) $request->validated('repo');
        abort_unless(($reviews->rowFor($thread, $number, $repo)['state'] ?? null) === 'deep_held', 404);

        ActionRuns::startAndDispatch($thread, ResumeDeepReviewJob::kind($repo, $number), $this->person(), fn (ActionRun $run) => ResumeDeepReviewJob::dispatch($run->id, $repo, $number));

        return back();
    }

    private function guard(Thread $thread, int $ownerThreadId): void
    {
        abort_unless($ownerThreadId === $thread->id, 404);
    }

    private function person(): User
    {
        return request()->user() ?? abort(401);
    }

    /**
     * @param  callable(): string  $action
     */
    private function attempt(callable $action): RedirectResponse
    {
        try {
            return back()->with('success', $action());
        } catch (ThreadActionRefused $refusal) {
            return back()->with('error', $refusal->getMessage());
        }
    }
}
