<?php

namespace App\Http\Controllers\Reviews;

use App\Exceptions\ThreadActionRefused;
use App\Http\Controllers\Controller;
use App\Http\Requests\Reviews\SubmitReviewRequest;
use App\Http\Resources\ActionRunData;
use App\Http\Resources\ReviewPageData;
use App\Jobs\Reviews\AskForReviewJob;
use App\Jobs\Reviews\LinkReviewIssueJob;
use App\Jobs\Reviews\MergeReviewedPullRequestJob;
use App\Jobs\Reviews\SubmitReviewJob;
use App\Jobs\Reviews\UnlinkReviewIssueJob;
use App\Models\ActionRun;
use App\Services\Remote\ActionRuns;
use App\Services\Reviews\ReviewDrafts;
use App\Services\Reviews\ReviewReads;
use App\Services\Reviews\SelfReviews;
use App\Services\Threads\ThreadAccountUnavailable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * What ends a review: sending it, or for an author asking Yak for fixes, calling it good, asking somebody else and
 * merging. Whatever GitHub or Linear does runs in a job; a second click joins the run that is pending.
 */
class ReviewActionController extends Controller
{
    private const SHA_RULE = ['required', 'string', 'regex:/^[0-9a-f]{7,64}$/i'];

    private const ISSUE_RULE = ['required', 'string', 'regex:/^[A-Z][A-Z0-9]*-\d+$/'];

    public function submit(SubmitReviewRequest $request, string $repoSlug, int $number): JsonResponse
    {
        [$user, $repository] = ReviewController::resolve($request, $repoSlug);
        $draft = ReviewDrafts::open($user, $repository, $number);
        /** @var array{event: 'COMMENT'|'APPROVE'|'REQUEST_CHANGES', message?: string|null, head_sha: string} $input */
        $input = $request->validated();

        $run = ActionRuns::startAndDispatch($user, SubmitReviewJob::kindFor($repository->id, $number), $user, fn (ActionRun $run) => SubmitReviewJob::dispatch($run->id, $draft->id, $input['head_sha'], $input['event'], (string) ($input['message'] ?? '')));

        return response()->json(ActionRunData::for($run), 202);
    }

    public function askForReview(Request $request, string $repoSlug, int $number): JsonResponse
    {
        [$user, $repository] = ReviewController::resolve($request, $repoSlug);
        $login = (string) $request->validate(['login' => ['required', 'string', 'regex:/^[A-Za-z0-9](?:[A-Za-z0-9-]{0,38})$/']])['login'];

        $run = ActionRuns::startAndDispatch($user, AskForReviewJob::kindFor($repository->id, $number), $user, fn (ActionRun $run) => AskForReviewJob::dispatch($run->id, $user->id, $repository->id, $number, $login));

        return response()->json(ActionRunData::for($run), 202);
    }

    public function merge(Request $request, string $repoSlug, int $number): JsonResponse
    {
        [$user, $repository] = ReviewController::resolve($request, $repoSlug);
        $headSha = (string) $request->validate(['head_sha' => self::SHA_RULE])['head_sha'];

        $run = ActionRuns::startAndDispatch($user, MergeReviewedPullRequestJob::kindFor($repository->id, $number), $user, fn (ActionRun $run) => MergeReviewedPullRequestJob::dispatch($run->id, $user->id, $repository->id, $number, $headSha));

        return response()->json(ActionRunData::for($run), 202);
    }

    public function linkIssue(Request $request, string $repoSlug, int $number): JsonResponse
    {
        [$user, $repository] = ReviewController::resolve($request, $repoSlug);
        $identifier = (string) $request->validate(['identifier' => self::ISSUE_RULE])['identifier'];

        $run = ActionRuns::startAndDispatch($user, LinkReviewIssueJob::kindFor($repository->id, $number), $user, fn (ActionRun $run) => LinkReviewIssueJob::dispatch($run->id, $user->id, $repository->id, $number, $identifier));

        return response()->json(ActionRunData::for($run), 202);
    }

    public function unlinkIssue(Request $request, string $repoSlug, int $number): JsonResponse
    {
        [$user, $repository] = ReviewController::resolve($request, $repoSlug);
        $identifier = (string) $request->validate(['identifier' => self::ISSUE_RULE])['identifier'];

        $run = ActionRuns::startAndDispatch($user, UnlinkReviewIssueJob::kindFor($repository->id, $number), $user, fn (ActionRun $run) => UnlinkReviewIssueJob::dispatch($run->id, $user->id, $repository->id, $number, $identifier), ['identifier' => $identifier]);
        // A click joins the pending run, which can be the one of another issue.
        abort_if($run->status === 'pending' && ($run->result['identifier'] ?? $identifier) !== $identifier, 422, 'Yak is still unlinking another issue. Try again in a moment.');

        return response()->json(ActionRunData::for($run), 202);
    }

    /** "It is good": the author keeps the commit they looked at. */
    public function approveOwn(Request $request, string $repoSlug, int $number): JsonResponse
    {
        [$user, $repository] = ReviewController::resolve($request, $repoSlug);
        $headSha = (string) $request->validate(['head_sha' => self::SHA_RULE])['head_sha'];
        abort_unless(ReviewReads::knownPull($user, $repository, $number)['isAuthor'] ?? false, 403, 'Only the author can review their own pull request.');
        $draft = ReviewDrafts::open($user, $repository, $number);

        SelfReviews::approve($draft, $user, $repository, $headSha);

        return response()->json(ReviewPageData::draft($user, $repository, $number, $draft));
    }

    /** "Ask Yak to fix this": the author's comments become a message in the thread of the pull request. */
    public function askForFixes(Request $request, string $repoSlug, int $number, SelfReviews $selfReviews): JsonResponse
    {
        [$user, $repository] = ReviewController::resolve($request, $repoSlug);
        /** @var array{message?: string|null, send_key: string} $input */
        $input = $request->validate(['message' => ['nullable', 'string', 'max:60000'], 'send_key' => ['required', 'uuid']]);
        $pull = ReviewReads::knownPull($user, $repository, $number);
        abort_unless($pull['isAuthor'] ?? false, 403, 'Only the author can review their own pull request.');
        $draft = ReviewDrafts::open($user, $repository, $number);
        $comments = ReviewPageData::draft($user, $repository, $number, $draft)['comments'];
        $message = (string) ($input['message'] ?? '');

        // The first try took the comments away, so a second one after a lost answer comes without them.
        if ($comments === [] && trim($message) === '' && SelfReviews::earlier($user, $input['send_key']) === null) {
            return response()->json(['message' => 'Write what Yak should fix first.'], 422);
        }

        try {
            $thread = $selfReviews->askForFixes($draft, $user, $repository, $pull, $comments, $message, $input['send_key']);
        } catch (ThreadActionRefused|ThreadAccountUnavailable $refused) {
            return response()->json(['message' => $refused->getMessage()], 422);
        }

        return response()->json(['threadUrl' => route('threads.show', $thread, absolute: false)]);
    }
}
