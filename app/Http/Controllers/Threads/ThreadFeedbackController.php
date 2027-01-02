<?php

namespace App\Http\Controllers\Threads;

use App\Exceptions\ThreadActionRefused;
use App\Http\Controllers\Controller;
use App\Http\Requests\Threads\Reviews\FeedbackRequest;
use App\Jobs\SyncPullRequestReviewThreadsJob;
use App\Jobs\Threads\RerequestTeammatesJob;
use App\Models\ActionRun;
use App\Models\Repository;
use App\Models\ReviewAddressRound;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Remote\ActionRuns;
use App\Services\Threads\Reviews\FeedbackActions;
use App\Services\Threads\Reviews\ReviewAddressItems;
use App\Services\Threads\Reviews\ReviewLoop;
use App\Services\Threads\Reviews\TeammateFeedback;
use Illuminate\Http\RedirectResponse;

/**
 * What a person does in the Feedback tab about what people said: reply, choose between two people, ask somebody to look
 * again, and read GitHub again. Nothing here waits for GitHub: a row is written and a job is queued.
 */
class ThreadFeedbackController extends Controller
{
    public function __construct(private readonly ReviewAddressItems $items, private readonly ReviewLoop $loop) {}

    public function reply(FeedbackRequest $request, Thread $thread, FeedbackActions $actions): RedirectResponse
    {
        [$holder, $held] = $this->held($request, $thread);
        $actions->reply($holder, $this->person($request), self::pullRequest($held), (string) $request->validated('key'), (string) $request->validated('body'));
        $this->loop->itemDismissed((string) $held->pull_request_url);

        return back();
    }

    public function choose(FeedbackRequest $request, Thread $thread, FeedbackActions $actions): RedirectResponse
    {
        [$holder, $held] = $this->held($request, $thread);
        $actions->choose($holder, $this->person($request), self::pullRequest($held), (string) $request->validated('clash'), $request->validated('login'), (string) $request->validated('reason'));
        $this->loop->personActed((string) $held->pull_request_url);

        return back();
    }

    public function askAgain(FeedbackRequest $request, Thread $thread, TeammateFeedback $feedback): RedirectResponse
    {
        [$holder, $held] = $this->held($request, $thread);
        $login = (string) $request->validated('login');
        $isTeammate = array_any($feedback->subjects((string) $held->pull_request_url, $held->repo), fn (array $subject): bool => $subject['isPermitted'] && strcasecmp($subject['author'], $login) === 0)
            || array_key_exists(strtolower($login), $held->pull_request_reviews ?? []);

        if (! $isTeammate || strcasecmp($login, (string) $held->pull_request_author_login) === 0) {
            throw new ThreadActionRefused(ThreadActionRefused::REVIEW_ADDRESS, 'This person did not review the pull request.', [], 422);
        }

        $person = $this->person($request);
        $roundId = (int) ReviewAddressRound::query()->where('pr_url', $held->pull_request_url)->max('id');
        ActionRuns::startAndDispatch($holder, RerequestTeammatesJob::kind($held->id, $login), $person, fn (ActionRun $run) => RerequestTeammatesJob::dispatch($roundId, false, $run->id, $held->id, $person->id, $login));

        return back();
    }

    public function sync(FeedbackRequest $request, Thread $thread): RedirectResponse
    {
        [$holder, $held] = $this->held($request, $thread, mayBeOver: true);
        ActionRuns::startAndDispatch($holder, SyncPullRequestReviewThreadsJob::kind($held->id), $this->person($request), fn (ActionRun $run) => SyncPullRequestReviewThreadsJob::dispatch(Repository::githubNameFor($held->repo), (int) $held->pull_request_number, $run->id));

        return back();
    }

    /**
     * The thread that fixes the pull request, which can be a sub-thread of the one on the screen, with its row.
     *
     * @return array{0: Thread, 1: ThreadRepository}
     */
    private function held(FeedbackRequest $request, Thread $thread, bool $mayBeOver = false): array
    {
        $row = array_find($this->items->pullRequests($thread, (int) $request->validated('number')), fn (array $row): bool => $row['pullRequest']['repo'] === $request->validated('repo')) ?? abort(404);
        $holder = Thread::query()->withoutGlobalScopes()->findOrFail((int) $row['threadId']);
        $held = ThreadRepository::query()->where('thread_id', $holder->id)->where('pull_request_url', $row['pullRequest']['url'])->firstOrFail();

        if (! $mayBeOver && $held->pull_request_state !== 'open') {
            throw new ThreadActionRefused(ThreadActionRefused::REVIEW_ADDRESS, 'This pull request is closed.', [], 422);
        }

        return [$holder, $held];
    }

    /**
     * @return array{number: int, repo: string, url: string}
     */
    private static function pullRequest(ThreadRepository $held): array
    {
        return ['number' => (int) $held->pull_request_number, 'repo' => $held->repo, 'url' => (string) $held->pull_request_url];
    }

    private function person(FeedbackRequest $request): User
    {
        return $request->user() ?? abort(401);
    }
}
