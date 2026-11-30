<?php

namespace App\Http\Controllers\Repositories;

use App\Actions\ApplyPrReviewToOpenPulls;
use App\Actions\DispatchRepositorySetupTask;
use App\Actions\OpenConfigMigrationPullRequest;
use App\Http\Controllers\Controller;
use App\Http\Requests\Repositories\RiskProfileRequest;
use App\Jobs\Deployments\RebuildRepositoryDeploymentsJob;
use App\Models\Repository;
use App\Services\RepositoryConfig;
use App\Services\RepositoryRiskProfiles;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class RepositoryActionController extends Controller
{
    public function riskProfile(RiskProfileRequest $request, Repository $repository, RepositoryRiskProfiles $profiles): RedirectResponse
    {
        abort_unless($repository->is_active, 422, 'Repository is inactive.');
        $data = $request->validated();
        $user = $request->user();
        abort_if($user === null, 403);
        try {
            if ($data['action'] === 'generate') {
                $task = $profiles->generate($repository, 'dashboard');

                return redirect()->route('repos.runs.show', [$repository, $task])->with('success', 'Risk profile research queued. If it finishes and .yak/ can be read, Yak opens a PR with .yak/risk-profile.yml.');
            }
            if ($data['action'] === 'import') {
                $content = json_decode($data['content'], true, 64, JSON_THROW_ON_ERROR);
                $profiles->draft($repository->slug, (string) ($content['source_sha'] ?? ''), $data['content']);
            } else {
                $profiles->approve($repository->slug, $data['version'], 'user:' . $user->id . ' (' . $user->name . ')');
            }
        } catch (\Throwable $e) {
            report($e);

            return back()->with('error', 'Could not save the risk profile. Check the draft format and version, then retry.');
        }

        return back()->with('success', $data['action'] === 'approve' ? 'Risk profile approved.' : 'Draft saved. Review it before approving.');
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

        return redirect()->route('repos.runs.show', [$repository, $task])
            ->with('success', $alreadyRunning ? 'Setup is already running.' : 'Setup task dispatched.');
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
            default => 'No PRs to review. ' . self::openPrs($skipped) . ($skipped === 1 ? ' is a draft or opened by Yak.' : ' are drafts or opened by Yak.'),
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
