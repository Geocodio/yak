<?php

namespace App\Services\Automations\Steps;

use App\DataTransferObjects\CiFailureQualification;
use App\Models\CiJobFailure;
use App\Models\Repository;
use App\Services\CiFailure\CiFailureQualifier;
use Closure;

/**
 * The CI jobs that failed on the default branch and have not passed since, which qualify for a fix. One item for each job.
 */
class CiFailuresStep implements CodeStep
{
    public function __construct(private readonly CiFailureQualifier $qualifier) {}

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

            if (isset($seen[$key]) || ! $this->qualify($repository, $failure)->qualifies) {
                continue;
            }

            $seen[$key] = true;
            $items[] = new WorkItem("ci-failure:{$repository->slug}:{$key}", "{$failure->job_name} is failing on {$repository->default_branch}", $failure->job_url, array_filter([
                'job_name' => $failure->job_name,
                'workflow_name' => $failure->workflow_name,
                'workflow_path' => $failure->workflow_path,
                'failed_step' => $failure->failed_step,
                'head_sha' => $failure->head_sha,
            ]));

            if (count($items) >= $limit) {
                break;
            }
        }

        return $items;
    }
}
