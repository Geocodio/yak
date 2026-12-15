<?php

namespace App\Jobs\Repositories;

use App\Channels\GitHub\AppService;
use App\Exceptions\RepositoryActionRefused;
use App\Http\Resources\ApprovalSettingsPageData;
use App\Models\ActionRun;
use App\Models\Repository;
use App\Services\Remote\RemoteAudience;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Arms auto-approval at a level once GitHub confirms the default branch requires status checks. Nothing
 * changes while the read fails or finds no checks.
 */
class ArmApprovalsJob extends RepositoryActionJob
{
    public const KIND = 'arm-approvals';

    /**
     * One run per level, so a click for another level never joins the run of this one.
     */
    public static function kind(int $level): string
    {
        return self::KIND . ":{$level}";
    }

    /**
     * The approval settings a click saw, as `[level, mode, changedAt timestamp]`. The job arms only while they
     * still hold, so a change made while it waited on GitHub is never overwritten.
     *
     * @return array{level: int, mode: string, changedAt: ?int}
     */
    public static function settingsOf(Repository $repository): array
    {
        return [
            'level' => $repository->approvalLevel(),
            'mode' => $repository->approvalMode(),
            'changedAt' => $repository->approval_changed_at?->getTimestamp(),
        ];
    }

    /**
     * @param  array{level: int, mode: string, changedAt: ?int}  $expectedSettings
     */
    public function __construct(int $actionRunId, public readonly int $level, public readonly array $expectedSettings)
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

            throw new RepositoryActionRefused('Could not check branch protection on GitHub. Try again.', previous: $exception);
        }

        if (! $hasChecks) {
            throw new RepositoryActionRefused("Arming is locked: {$repository->default_branch} has no required status checks.");
        }

        DB::transaction(function () use ($repository, $run): void {
            $locked = Repository::query()->lockForUpdate()->findOrFail($repository->id);

            if (self::settingsOf($locked) !== $this->expectedSettings) {
                throw new RepositoryActionRefused('The approval settings changed meanwhile.');
            }

            $locked->setApproval($this->level, 'enforce', $run->startedBy);
        });
        RemoteAudience::forRepository($repository, ['approval', 'header', 'actionRuns'])->notify();

        return [
            'level' => $this->level,
            'mode' => 'enforce',
            'message' => "DEFCON {$this->level} " . ApprovalSettingsPageData::CODENAMES[$this->level] . ', armed is live.',
        ];
    }
}
