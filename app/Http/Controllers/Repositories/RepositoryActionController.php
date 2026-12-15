<?php

namespace App\Http\Controllers\Repositories;

use App\Actions\ApplyPrReviewToOpenPulls;
use App\Actions\DispatchRepositorySetupTask;
use App\Actions\OpenConfigMigrationPullRequest;
use App\Http\Controllers\Controller;
use App\Jobs\Deployments\RebuildRepositoryDeploymentsJob;
use App\Models\Repository;
use App\Services\ConcernsDraft;
use App\Services\RepositoryConfig;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class RepositoryActionController extends Controller
{
    public function draftConcerns(Repository $repository, ConcernsDraft $concernsDraft): RedirectResponse
    {
        abort_unless($repository->is_active, 422, 'Repository is inactive.');
        $task = $concernsDraft->start($repository, 'dashboard');

        return redirect()->route('repos.runs.show', [$repository, $task])->with('success', 'Concerns research queued. If it finishes and .yak/ can be read, Yak opens a PR with .yak/risk-profile.yml.');
    }

    /** Old risk profile links land on the Approvals page, where the concerns live. */
    public function showConcerns(Repository $repository): RedirectResponse
    {
        return redirect()->route('repos.approvals.show', $repository);
    }

    public function toggleActive(Repository $repository): RedirectResponse
    {
        $repository->update(['is_active' => ! $repository->is_active]);

        return back()
            ->with('success', $repository->is_active ? 'Repository activated.' : 'Repository deactivated.');
    }

    public function rerunSetup(Request $request, Repository $repository, DispatchRepositorySetupTask $dispatchSetup): RedirectResponse
    {
        $alreadyRunning = $repository->inFlightSetupTask() !== null;
        $task = $dispatchSetup($repository, $request->user());
        $message = $alreadyRunning ? 'Setup is already running.' : 'Setup task dispatched.';

        // The setup progress page re-runs from its own list and stays on it.
        if ($request->boolean('stay')) {
            return back()->with('success', $message);
        }

        return redirect()->route('repos.runs.show', [$repository, $task])
            ->with('success', $message);
    }

    public function refreshConfig(Repository $repository, RepositoryConfig $config): RedirectResponse
    {
        $config->forget($repository);

        return back()->with('success', 'Yak will read .yak/ again.');
    }

    public function migrateConfig(Repository $repository, OpenConfigMigrationPullRequest $migrate): RedirectResponse
    {
        try {
            $pullRequest = $migrate->handle($repository);
        } catch (\Throwable $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', "Opened #{$pullRequest['number']} {$pullRequest['url']}");
    }

    public function reviewOpenPrs(Repository $repository, ApplyPrReviewToOpenPulls $applyPrReview): RedirectResponse
    {
        ['queued' => $queued, 'alreadyReviewing' => $already, 'skipped' => $skipped, 'totalOpen' => $totalOpen] = $applyPrReview($repository);

        $queuedSentence = $queued === 1 ? 'Queued a review for 1 open PR.' : "Queued reviews for {$queued} open PRs.";

        $redirect = back()->with('success', match (true) {
            $totalOpen === 0 => "{$repository->github_full_name} has no open pull requests.",
            $queued > 0 && $already > 0 => "{$queuedSentence} {$already} more " . ($already === 1 ? 'is' : 'are') . ' already being reviewed.',
            $queued > 0 => $queuedSentence,
            $already > 0 => self::openPrs($already) . ($already === 1 ? ' is' : ' are') . ' already being reviewed. Nothing new to queue.',
            default => 'No PRs to review. ' . self::openPrs($skipped) . ($skipped === 1 ? ' is a draft, a fork or opened by Yak.' : ' are drafts, forks or opened by Yak.'),
        });

        if ($queued + $already > 0) {
            $redirect->with('flashLink', ['label' => 'See reviews in progress', 'href' => route('pr-reviews', ['repo' => $repository->slug])]);
        }

        return $redirect;
    }

    private static function openPrs(int $count): string
    {
        return $count === 1 ? '1 open PR' : "{$count} open PRs";
    }

    public function rebuildDeployments(Repository $repository): RedirectResponse
    {
        RebuildRepositoryDeploymentsJob::dispatch($repository->id);

        return back()->with('success', 'Bulk rebuild queued for all active deployments.');
    }
}
