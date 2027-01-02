<?php

namespace App\Jobs\Reviews;

use App\Channels\GitHub\AppService;
use App\Exceptions\ReviewCopyRefused;
use App\Models\Repository;
use App\Models\ReviewBuild;
use App\Services\PreviewManifestResolver;
use App\Services\Reviews\App\ReviewBuilds;
use App\Services\Reviews\App\ReviewPullRequest;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Asks for a build before somebody needs it: of a pull request, or without a number of the default branch. */
class RequestReviewBuildJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public int $backoff = 30;

    public function __construct(public int $repositoryId, public ?int $number = null, public ?string $headSha = null) {}

    public function handle(AppService $github, ReviewPullRequest $pullRequests, PreviewManifestResolver $manifests, ReviewBuilds $builds): void
    {
        $repository = Repository::query()->withoutVisibilityScope()->find($this->repositoryId);

        if ($repository === null || ! $repository->is_active || empty($repository->sandbox_snapshot)) {
            return;
        }

        if ($this->number === null) {
            $commit = (string) $github->getBranchHeadShaOrFail((int) config('yak.channels.github.installation_id'), Repository::githubNameFor($repository->slug), (string) $repository->default_branch);
        } else {
            try {
                $commit = $pullRequests->read($repository, $this->number)['headSha'];
            } catch (ReviewCopyRefused) {
                return;
            }

            // A later push has a job of its own.
            if ($commit !== $this->headSha) {
                return;
            }
        }

        // The commit goes into a shell command, so only a commit gets through.
        if (preg_match('/^[0-9a-f]{40,64}$/', $commit) !== 1) {
            return;
        }

        $recipe = $manifests->manifestFor(new ReviewBuild(['repository_id' => $repository->id, 'pr_number' => $this->number]), $commit);

        if (ReviewBuilds::saves($repository, $recipe)) {
            $builds->giveUpPendingBefore($builds->request($repository, $this->number, $commit, $recipe));
        }
    }
}
