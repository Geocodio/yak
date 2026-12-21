<?php

namespace App\Services\Automations\Steps;

use App\Channels\GitHub\AppService;
use App\DataTransferObjects\CiFailureQualification;
use App\Models\CiFailureClaim;
use App\Models\CiJobFailure;
use App\Models\Repository;
use App\Services\CiFailure\CiFailureQualifier;
use App\Services\CiFailure\CiFailureTaskCreator;
use Closure;

/**
 * The CI jobs that failed on the default branch and have not passed since, which qualify for a fix. One item for each job.
 */
class CiFailuresStep implements CodeStep
{
    public function __construct(
        private readonly CiFailureQualifier $qualifier,
        private readonly CiFailureTaskCreator $creator,
        private readonly AppService $github,
    ) {}

    public function name(): string
    {
        return 'ci_failures';
    }

    public function label(): string
    {
        return 'CI failures on the default branch';
    }

    public function defaults(): array
    {
        return ['limit' => 3];
    }

    /**
     * Whether one recorded failure has enough evidence to be worked on: the check the webhook job and this step share.
     */
    public function qualify(Repository $repository, CiJobFailure $failure): CiFailureQualification
    {
        return $this->qualifier->qualify($repository, $failure);
    }

    public function items(Repository $repository, array $settings, bool $isDryRun, Closure $say): array
    {
        $limit = max(1, (int) ($settings['limit'] ?? $this->defaults()['limit']));
        $items = [];
        $seen = [];

        $failures = CiJobFailure::query()->unresolved()->where('repo', $repository->slug)->where('branch', $repository->default_branch)->latest('failed_at')->get();

        foreach ($failures as $failure) {
            $key = "{$failure->workflow_path}:{$failure->job_name}";

            if (isset($seen[$key])) {
                continue;
            }

            $qualification = $this->qualify($repository, $failure);

            if (! $qualification->qualifies) {
                continue;
            }

            $seen[$key] = true;
            $items[] = $this->item($repository, $failure, $qualification);

            if (count($items) >= $limit) {
                break;
            }
        }

        return $items;
    }

    /**
     * The complete item of a qualified failure: its facts and the evidence the fix needs, which takes GitHub calls
     * (log excerpts, the author of the commit, whether the head holds the fix of each live claim). The job that
     * creates the task calls this before it takes its lock, so the locked part only touches the database.
     *
     * @return WorkItem facts hold `excerpts` (by job id), `author` and `contains_fix` (by merge sha) besides the job's own
     */
    public function item(Repository $repository, CiJobFailure $failure, CiFailureQualification $qualification): WorkItem
    {
        $key = "{$failure->workflow_path}:{$failure->job_name}";
        $gathered = $this->creator->gather($repository, $qualification);

        return new WorkItem("ci-failure:{$repository->slug}:{$key}", "{$failure->job_name} is failing on {$repository->default_branch}", $failure->job_url, array_filter([
            'job_name' => $failure->job_name,
            'workflow_name' => $failure->workflow_name,
            'workflow_path' => $failure->workflow_path,
            'failed_step' => $failure->failed_step,
            'head_sha' => $failure->head_sha,
        ]) + [
            'excerpts' => $gathered['excerpts'],
            'author' => $gathered['author'],
            'contains_fix' => $this->fixAncestry($repository, $failure),
        ]);
    }

    /**
     * Whether the failure's head contains each live claim's fix merge sha.
     *
     * @return array<string, bool>
     */
    private function fixAncestry(Repository $repository, CiJobFailure $failure): array
    {
        $installationId = (int) config('yak.channels.github.installation_id');
        $ancestry = [];

        foreach (CiFailureClaim::liveFor($repository->slug)->pluck('fix_merge_sha')->filter()->unique() as $sha) {
            $ancestry[$sha] = $this->github->isAncestor($installationId, $repository->github_full_name, $sha, $failure->head_sha);
        }

        return $ancestry;
    }
}
