<?php

namespace App\Http\Controllers\PrReviews;

use App\Http\Controllers\Controller;
use App\Jobs\Repositories\OpenReviewExcludesPullRequestJob;
use App\Jobs\Repositories\OpenReviewRulePullRequestJob;
use App\Models\ActionRun;
use App\Models\ReviewTuningSuggestion;
use App\Models\User;
use App\Services\Remote\ActionRuns;
use App\Services\ReviewTuning\ReviewTuningSuggestions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * An admin's answers to the suggestions of the weekly "Tune PR reviews" check. The routes are behind the admin gate, and
 * nothing a suggestion proposes happens before one of these runs, or before a save in the prompt editor.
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
     * Applies the prompt suggestions the page showed, oldest first. One for every repository changes the prompt, one for
     * a single repository opens a pull request there. What no longer fits stays open.
     */
    public function applyAllPrompts(Request $request, ReviewTuningSuggestions $suggestions): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        /** @var array{ids: list<int>} $validated */
        $validated = $request->validate(['ids' => ['required', 'array', 'max:100'], 'ids.*' => ['integer']]);
        $applied = 0;
        $opening = 0;
        $left = 0;

        foreach ($suggestions->visible()->new()->where('kind', 'prompt')->whereKey($validated['ids'])->orderBy('id')->get() as $suggestion) {
            if (! $suggestion->isGlobal()) {
                $this->startPullRequest($suggestion, $suggestions, $user) ? $opening++ : $left++;

                continue;
            }

            try {
                $suggestions->apply($suggestion, $user);
                $applied++;
            } catch (\InvalidArgumentException) {
                $left++;
            }
        }

        $parts = array_filter([
            $applied > 0 ? "Applied {$applied} prompt " . Str::plural('change', $applied) . '.' : null,
            $opening > 0 ? "Changing {$opening} " . Str::plural('rule', $opening) . ' through pull requests.' : null,
            $left > 0 ? "{$left} could not be applied and " . ($left === 1 ? 'is' : 'are') . ' still open.' : null,
        ]);

        return back()->with($left > 0 ? 'error' : 'success', $parts === [] ? 'These suggestions were already answered.' : implode(' ', $parts));
    }

    /**
     * For a change that belongs in a file of the repository: path filters its `.yak/config.yml` sets, or a rule in its
     * `.yak/AGENTS.md`. A queued job opens the pull request.
     */
    public function openPullRequest(Request $request, ReviewTuningSuggestion $suggestion, ReviewTuningSuggestions $suggestions): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        // A suggestion for a repository that the admin cannot open answers like one that does not exist.
        abort_unless($suggestions->visible()->whereKey($suggestion->id)->exists(), 404);

        if (! $this->startPullRequest($suggestion, $suggestions, $user)) {
            return back()->with('error', 'This suggestion cannot be opened as a pull request.');
        }

        return back();
    }

    private function startPullRequest(ReviewTuningSuggestion $suggestion, ReviewTuningSuggestions $suggestions, User $user): bool
    {
        $repository = $suggestions->repositoryOf($suggestion);

        if ($suggestion->state !== 'new' || $repository === null) {
            return false;
        }

        if (($suggestions->repositoryRule($suggestion) ?? $suggestions->undoneRule($suggestion)) !== null) {
            ActionRuns::startAndDispatch($repository, OpenReviewRulePullRequestJob::kindFor($suggestion), $user, fn (ActionRun $run) => OpenReviewRulePullRequestJob::dispatch($run->id, $suggestion->id, $user->id));

            return true;
        }

        if ($suggestion->kind === 'path_excludes' && $suggestions->isLockedByFile($repository)) {
            ActionRuns::startAndDispatch($repository, OpenReviewExcludesPullRequestJob::kindFor($suggestion), $user, fn (ActionRun $run) => OpenReviewExcludesPullRequestJob::dispatch($run->id, $suggestion->id, $user->id));

            return true;
        }

        return false;
    }
}
