<?php

namespace App\Http\Controllers\PrReviews;

use App\Http\Controllers\Controller;
use App\Jobs\Repositories\OpenReviewExcludesPullRequestJob;
use App\Models\ActionRun;
use App\Models\ReviewTuningSuggestion;
use App\Models\User;
use App\Services\Remote\ActionRuns;
use App\Services\ReviewTuning\ReviewTuningSuggestions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * An admin's answers to the suggestions of the weekly "Tune PR reviews" check. The routes are behind the admin gate, and
 * nothing a suggestion proposes happens before one of these runs. A prompt suggestion is answered in the prompt editor.
 */
class ReviewTuningSuggestionController extends Controller
{
    public function apply(Request $request, ReviewTuningSuggestion $suggestion, ReviewTuningSuggestions $suggestions): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        // A suggestion for a repository that the admin cannot open answers like one that does not exist.
        abort_unless($suggestions->visible()->whereKey($suggestion->id)->exists(), 404);

        try {
            $suggestions->apply($suggestion, $user);
        } catch (\InvalidArgumentException $refused) {
            return back()->with('error', $refused->getMessage());
        }

        return back()->with('success', 'Applied.');
    }

    public function dismiss(Request $request, ReviewTuningSuggestion $suggestion, ReviewTuningSuggestions $suggestions): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        // A suggestion for a repository that the admin cannot open answers like one that does not exist.
        abort_unless($suggestions->visible()->whereKey($suggestion->id)->exists(), 404);

        try {
            $suggestions->dismiss($suggestion, $user);
        } catch (\InvalidArgumentException $refused) {
            return back()->with('error', $refused->getMessage());
        }

        return back()->with('success', 'Dismissed.');
    }

    /**
     * The path filters of a repository are set in its `.yak/config.yml`, so the change goes in a pull request, opened by a
     * queued job.
     */
    public function openPullRequest(Request $request, ReviewTuningSuggestion $suggestion, ReviewTuningSuggestions $suggestions): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        // A suggestion for a repository that the admin cannot open answers like one that does not exist.
        abort_unless($suggestions->visible()->whereKey($suggestion->id)->exists(), 404);
        $repository = $suggestions->repositoryOf($suggestion);

        if ($suggestion->state !== 'new' || $suggestion->kind !== 'path_excludes' || $repository === null || ! $suggestions->isLockedByFile($repository)) {
            return back()->with('error', 'This suggestion cannot be opened as a pull request.');
        }

        ActionRuns::startAndDispatch($repository, OpenReviewExcludesPullRequestJob::kindFor($suggestion), $user, fn (ActionRun $run) => OpenReviewExcludesPullRequestJob::dispatch($run->id, $suggestion->id, $user->id));

        return back();
    }
}
