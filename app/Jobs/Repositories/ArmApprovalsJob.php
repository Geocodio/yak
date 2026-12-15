<?php

namespace App\Jobs\Repositories;

use App\Channels\GitHub\AppService;
use App\Http\Resources\ApprovalSettingsPageData;
use App\Models\ActionRun;
use App\Models\Repository;
use App\Services\Remote\RemoteAudience;
use RuntimeException;
use Throwable;

/**
 * Arms auto-approval at a level once GitHub confirms the default branch requires status checks. Nothing
 * changes while the read fails or finds no checks.
 */
class ArmApprovalsJob extends RepositoryActionJob
{
    public const KIND = 'arm-approvals';

    public function __construct(int $actionRunId, public readonly int $level)
    {
        parent::__construct($actionRunId);
    }

    protected function perform(ActionRun $run, Repository $repository): array
    {
        $run->heartbeat("Reading branch protection on {$repository->default_branch}");

        try {
            $hasChecks = app(AppService::class)->hasRequiredStatusChecks(
                (int) config('yak.channels.github.installation_id'),
                $repository->github_full_name,
                $repository->default_branch,
            );
        } catch (Throwable $exception) {
            report($exception);

            throw new RuntimeException('Could not check branch protection on GitHub. Try again.', previous: $exception);
        }

        if (! $hasChecks) {
            throw new RuntimeException("Arming is locked: {$repository->default_branch} has no required status checks.");
        }

        $repository->setApproval($this->level, 'enforce', $run->startedBy);
        RemoteAudience::forRepository($repository, ['approval', 'header', 'actionRuns'])->notify();

        return [
            'level' => $this->level,
            'mode' => 'enforce',
            'message' => "DEFCON {$this->level} " . ApprovalSettingsPageData::CODENAMES[$this->level] . ', armed is live.',
        ];
    }
}
