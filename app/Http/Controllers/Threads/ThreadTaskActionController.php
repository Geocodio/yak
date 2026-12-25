<?php

namespace App\Http\Controllers\Threads;

use App\Exceptions\ThreadActionRefused;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Threads\Concerns\RespondsToThreadActions;
use App\Http\Requests\Api\App\StoreThreadClarificationAnswersRequest;
use App\Jobs\Threads\RunThreadTaskActionJob;
use App\Models\ActionRun;
use App\Models\Thread;
use App\Models\User;
use App\Services\ClarificationAnswerSubmitter;
use App\Services\Remote\ActionRuns;
use App\Services\Threads\Holds\HoldAnswerers;
use App\Services\Threads\ThreadLiveQuestions;
use App\Services\Threads\ThreadTaskActions;
use App\Services\Walkthroughs\WalkthroughTurn;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The task actions of the old task page, driven from the thread. Each route
 * finds the task of the thread the action belongs to and calls the same code
 * as the task routes; the thread routes add the thread's own guards.
 */
class ThreadTaskActionController extends Controller
{
    use RespondsToThreadActions;

    public function __construct(private readonly ThreadTaskActions $actions) {}

    public const RETRY_KIND = 'task.retry';

    public const REQUEST_REVIEW_KIND = 'task.request-review';

    /**
     * Retry may read GitHub to see whether CI can resume, so the work runs in a job.
     */
    public function retry(Request $request, Thread $thread): RedirectResponse
    {
        return $this->respond($thread, function () use ($request, $thread): null {
            $this->actions->guardRetry($thread);
            $this->queue($request, $thread, self::RETRY_KIND, RunThreadTaskActionJob::RETRY);

            return null;
        });
    }

    /**
     * Takes back a Retry that has not started, for instance one that waits for a Yak update to finish.
     */
    public function cancelRetry(Thread $thread): RedirectResponse
    {
        return $this->respond($thread, function () use ($thread): null {
            ActionRuns::latest($thread, self::RETRY_KIND)?->cancel();

            return null;
        });
    }

    public function setUpRepositoryAndContinue(Request $request, Thread $thread): RedirectResponse
    {
        return $this->respond($thread, fn (): string => $this->actions->setUpRepositoryAndContinue($thread, $this->user($request))->sentence);
    }

    public function cancel(Request $request, Thread $thread): RedirectResponse
    {
        return $this->respond($thread, fn (): string => $this->actions->cancel($thread, $this->user($request))->sentence);
    }

    public function move(Request $request, Thread $thread): RedirectResponse
    {
        $head = $this->guard($thread, fn () => $this->actions->guardMove($thread));

        if ($head instanceof RedirectResponse) {
            return $head;
        }
        $repo = $request->validate(ThreadTaskActions::MOVE_RULES)['repo'];

        return $this->respond($thread, function () use ($request, $thread, $head, $repo): RedirectResponse {
            $moved = $this->actions->move($head, $thread, $repo, $this->user($request));
            $redirect = redirect()->route('threads.show', $moved['thread']);

            return $moved['outcome']->sentence === '' ? $redirect : $redirect->with('success', $moved['outcome']->sentence);
        });
    }

    public function requestReview(Request $request, Thread $thread): RedirectResponse
    {
        return $this->respond($thread, function () use ($request, $thread): null {
            $this->actions->guardRequestReview($thread);
            $this->queue($request, $thread, self::REQUEST_REVIEW_KIND, RunThreadTaskActionJob::REQUEST_REVIEW);

            return null;
        });
    }

    public function retryRender(Thread $thread): RedirectResponse
    {
        return $this->respond($thread, fn (): string => $this->actions->retryRender($thread)->sentence);
    }

    public function skipFilming(Thread $thread, WalkthroughTurn $walkthrough): RedirectResponse
    {
        return $this->respond($thread, function () use ($thread, $walkthrough): string {
            $walkthrough->skipFilming($thread);

            return 'No video this time. Yak finishes the checks and takes screenshots.';
        });
    }

    public function answerClarification(StoreThreadClarificationAnswersRequest $request, Thread $thread, ClarificationAnswerSubmitter $submitter): RedirectResponse
    {
        return $this->respond($thread, function () use ($request, $submitter, $thread): string {
            $answeredBy = (string) ($request->user()->name ?? 'Someone');
            $submitted = match (true) {
                $request->wantsToCancel() => $submitter->cancel($request->head(), $answeredBy, 'dashboard', $request->user()),
                $request->wantsClaudeToDecide() => $submitter->decide($request->head(), $answeredBy, 'dashboard', $request->user()),
                default => $submitter->submit($request->head(), $request->answers(), $request->validated('note'), $answeredBy, 'dashboard', $request->user()),
            };

            if (! $submitted && ! $request->wantsToCancel() && ! ThreadLiveQuestions::mayReachClaude($request->head(), $request->user())) {
                throw HoldAnswerers::refusal($thread, $request->user());
            }

            if (! $submitted) {
                throw ThreadActionRefused::because(ThreadActionRefused::QUESTION_CLOSED, StoreThreadClarificationAnswersRequest::CLOSED_SENTENCE);
            }

            return 'Sent to Yak.';
        });
    }

    private function queue(Request $request, Thread $thread, string $kind, string $action): void
    {
        $user = $this->user($request);
        $run = ActionRuns::startAndDispatch($thread, $kind, $user, fn (ActionRun $run) => RunThreadTaskActionJob::dispatch($run->id, $thread->id, $user->id, $action));
    }

    private function user(Request $request): User
    {
        return $request->user() ?? abort(401);
    }
}
