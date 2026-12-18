<?php

namespace App\Http\Controllers\Threads;

use App\Exceptions\ThreadActionRefused;
use App\Http\Controllers\Controller;
use App\Http\Requests\Threads\Reviews\AddressReviewRequest;
use App\Http\Requests\Threads\Reviews\AnswerReviewQuestionsRequest;
use App\Http\Requests\Threads\Reviews\ApplyReviewFixesRequest;
use App\Http\Requests\Threads\Reviews\PostReviewReplyRequest;
use App\Http\Requests\Threads\Reviews\SendReviewAnswersRequest;
use App\Http\Requests\Threads\Reviews\TakeOffReviewItemRequest;
use App\Http\Requests\Threads\Reviews\UpdateReviewReplyRequest;
use App\Jobs\Threads\PostReviewReplyJob;
use App\Models\ActionRun;
use App\Models\ReviewAddressItem;
use App\Models\ReviewQuestionCard;
use App\Models\Thread;
use App\Models\User;
use App\Services\Remote\ActionRuns;
use App\Services\Threads\Reviews\ReviewAddressFlow;
use App\Services\Threads\Reviews\ReviewAddressItems;
use App\Services\Threads\Reviews\ReviewQuestionCards;
use App\Services\Threads\ThreadPageRevision;
use App\Services\Threads\ThreadReviewFlow;
use App\Services\Threads\ThreadTurns;
use Illuminate\Http\RedirectResponse;

/**
 * The buttons of addressing review feedback in a thread: Address, Apply, the review question card, taking an item off
 * the plan, and the replies to teammates. Anyone who can drive the thread may press them. Nothing here calls GitHub:
 * a turn starts, or a job is queued.
 */
class ThreadReviewAddressController extends Controller
{
    public function address(AddressReviewRequest $request, Thread $thread, ReviewAddressFlow $flow): RedirectResponse
    {
        $number = $request->validated('number');

        return $this->attempt(fn (): string => $flow->address($thread, $this->person(), $number === null ? null : (int) $number, $request->validated('repo'))->notice ?? 'Yak is addressing the review feedback.');
    }

    public function apply(ApplyReviewFixesRequest $request, Thread $thread, int $number, ReviewAddressFlow $flow): RedirectResponse
    {
        return $this->attempt(function () use ($request, $thread, $number, $flow): string {
            $flow->apply($thread, $this->person(), $number, $request->validated('repo'), array_values(array_map(intval(...), (array) $request->validated('findings'))));

            return 'Yak is applying the fixes.';
        });
    }

    public function answer(AnswerReviewQuestionsRequest $request, Thread $thread, ReviewQuestionCard $card, ReviewQuestionCards $cards): RedirectResponse
    {
        $this->guard($thread, $card->thread_id);

        try {
            /** @var array<string, array{choices?: mixed, other?: mixed}> $answers */
            $answers = (array) $request->validated('answers');
            $cards->answer($card, $this->person(), $answers);
        } catch (ThreadActionRefused $refusal) {
            return back()->withErrors(['answers' => $refusal->getMessage()]);
        }

        return back();
    }

    public function send(SendReviewAnswersRequest $request, Thread $thread, ReviewQuestionCard $card, ReviewQuestionCards $cards): RedirectResponse
    {
        $this->guard($thread, $card->thread_id);

        try {
            $cards->send($thread, $card, $this->person(), (int) $request->validated('version'));
        } catch (ThreadActionRefused $refusal) {
            return back()->withErrors(['answers' => $refusal->getMessage()]);
        }

        return back()->with('success', 'Answers sent.');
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
        abort_if($item->reply_status === 'posted' || $item->reply_status === 'posting', 422, 'The reply is already posted.');

        $item->update(['reply_body' => (string) $request->validated('body'), 'reply_status' => 'ready', 'reply_error' => null]);
        ThreadPageRevision::bump($thread->id);

        return back();
    }

    public function postReply(PostReviewReplyRequest $request, Thread $thread, ReviewAddressItem $item): RedirectResponse
    {
        $this->guard($thread, $item->thread_id);
        abort_unless($item->isFromTeammate() && $item->reply_body !== null && $item->reply_status !== 'posted', 422, 'There is no reply to post.');

        $person = $this->person();
        $asComment = $request->boolean('as_comment');
        ActionRuns::startAndDispatch($thread, PostReviewReplyJob::kind($item->id), $person, fn (ActionRun $run) => PostReviewReplyJob::dispatch($run->id, $item->id, $person->id, $asComment));

        return back();
    }

    private function guard(Thread $thread, int $ownerThreadId): void
    {
        abort_unless(ThreadReviewFlow::enabled() && $ownerThreadId === $thread->id, 404);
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
