<?php

namespace App\Http\Controllers\PrReviews;

use App\Http\Controllers\Controller;
use App\Http\Requests\PrReviews\RateFindingRequest;
use App\Jobs\Threads\PostFindingReactionJob;
use App\Models\ActionRun;
use App\Models\PrReviewFinding;
use App\Models\User;
use App\Services\Remote\ActionRuns;
use App\Services\ReviewFindings\ReviewRatings;
use Illuminate\Http\RedirectResponse;

class FindingRatingController extends Controller
{
    /**
     * Saves the rating in Yak at once and queues the GitHub reaction, which only a linked person can post. The same
     * request again is the retry of a reaction that GitHub did not take.
     */
    public function store(RateFindingRequest $request, PrReviewFinding $finding, ReviewRatings $ratings): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $rating = $ratings->record($user, $finding, $request->string('value')->toString(), $request->input('reason'), $request->input('note'));

        if ($rating->github_status === 'pending') {
            ActionRuns::startAndDispatch($rating, PostFindingReactionJob::kindFor($rating->id), $user, fn (ActionRun $run) => PostFindingReactionJob::dispatch($run->id, $rating->id));
        }

        return back();
    }
}
