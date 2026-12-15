<?php

namespace App\Http\Controllers\Repositories;

use App\Http\Controllers\Controller;
use App\Http\Requests\Repositories\UpdateApprovalSettingsRequest;
use App\Http\Resources\ActionRunData;
use App\Http\Resources\ApprovalSettingsPageData;
use App\Http\Resources\RepositorySettingsData;
use App\Jobs\CheckOpenPullRequestApprovalsJob;
use App\Jobs\Repositories\ArmApprovalsJob;
use App\Jobs\Repositories\OpenConfigMigrationPullRequestJob;
use App\Jobs\Repositories\ReviewPullRequestJob;
use App\Models\Repository;
use App\Services\Remote\ActionRuns;
use App\Services\Repositories\RepositoryRemoteReads;
use App\Services\RepositoryConfig;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;
use Inertia\Response;

class ApprovalSettingsController extends Controller
{
    public function show(Request $request, Repository $repository): Response
    {
        $snapshot = app(RepositoryConfig::class)->fromStorage($repository);
        $requiredChecks = RepositoryRemoteReads::requiredChecks($repository);

        return Inertia::render('Repositories/Approvals', [
            'header' => RepositorySettingsData::header($repository),
            ...RepositorySettingsData::yakConfigProp($repository),
            'repository' => ApprovalSettingsPageData::repository($repository),
            'approval' => ApprovalSettingsPageData::approval($repository),
            'concerns' => ApprovalSettingsPageData::concerns($repository, $snapshot),
            'shadow' => ApprovalSettingsPageData::shadow($repository),
            'openPullRequests' => fn (): array => ApprovalSettingsPageData::openPullRequests($repository),
            'requiredChecks' => $requiredChecks,
            'repositoryHolds' => RepositoryRemoteReads::repositoryHolds($repository, $requiredChecks),
            'concernsPullRequest' => RepositoryRemoteReads::concernsPullRequest($repository),
            'actionRuns' => ActionRunData::forKinds($repository, [ArmApprovalsJob::KIND, OpenConfigMigrationPullRequestJob::KIND, 'review-pr:*'], 10),
        ]);
    }

    public function update(UpdateApprovalSettingsRequest $request, Repository $repository): RedirectResponse
    {
        $level = $request->integer('level');
        $mode = $level === 1 ? 'shadow' : $request->string('mode')->toString();

        if ($mode === 'enforce' && $repository->approvalMode() !== 'enforce') {
            $run = ActionRuns::start($repository, ArmApprovalsJob::KIND, $request->user());

            if (! $run->wasRecentlyCreated) {
                return back()->with('error', 'Yak is already checking branch protection.');
            }

            ArmApprovalsJob::dispatch($run->id, $level);

            return back();
        }

        $repository->setApproval($level, $mode, $request->user());

        $label = match (true) {
            $level === 1 => 'review only',
            $mode === 'enforce' => 'armed',
            default => 'shadow',
        };

        return back()->with('success', "DEFCON {$level} " . ApprovalSettingsPageData::CODENAMES[$level] . ", {$label} is live.");
    }

    public function check(Repository $repository): RedirectResponse
    {
        if (! Cache::add(ApprovalSettingsPageData::checkRunningCacheKey($repository->id), true, 300)) {
            return back()->with('error', 'A check is already running.');
        }

        CheckOpenPullRequestApprovalsJob::dispatch($repository->id);

        return back()->with('success', 'Checking open pull requests.');
    }

    public function review(Request $request, Repository $repository, int $number): RedirectResponse
    {
        $run = ActionRuns::start($repository, ReviewPullRequestJob::kind($number), $request->user());

        if ($run->wasRecentlyCreated) {
            ReviewPullRequestJob::dispatch($run->id, $number);
        }

        return back();
    }
}
