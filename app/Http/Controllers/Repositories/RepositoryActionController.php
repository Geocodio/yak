<?php

namespace App\Http\Controllers\Repositories;

use App\Actions\DispatchRepositorySetupTask;
use App\Http\Controllers\Controller;
use App\Jobs\Deployments\RebuildRepositoryDeploymentsJob;
use App\Jobs\Repositories\OpenConfigMigrationPullRequestJob;
use App\Jobs\Repositories\ReviewOpenPullRequestsJob;
use App\Models\ActionRun;
use App\Models\Repository;
use App\Services\ConcernsDraft;
use App\Services\Remote\ActionRuns;
use App\Services\Repositories\RepositoryRemoteReads;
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

    public function refreshConfig(Repository $repository): RedirectResponse
    {
        RepositoryRemoteReads::invalidate($repository);

        return back()->with('success', 'Yak will read .yak/ again.');
    }

    public function migrateConfig(Request $request, Repository $repository): RedirectResponse
    {
        $run = ActionRuns::startAndDispatch($repository, OpenConfigMigrationPullRequestJob::KIND, $request->user(), fn (ActionRun $run) => OpenConfigMigrationPullRequestJob::dispatch($run->id));

        return back();
    }

    public function reviewOpenPrs(Request $request, Repository $repository): RedirectResponse
    {
        $run = ActionRuns::startAndDispatch($repository, ReviewOpenPullRequestsJob::KIND, $request->user(), fn (ActionRun $run) => ReviewOpenPullRequestsJob::dispatch($run->id));

        return back();
    }

    public function rebuildDeployments(Repository $repository): RedirectResponse
    {
        RebuildRepositoryDeploymentsJob::dispatch($repository->id);

        return back()->with('success', 'Bulk rebuild queued for all active deployments.');
    }
}
