<?php

namespace App\Jobs\Threads;

use App\Models\ActionRun;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Threads\PullRequests\PullRequestMerger;

/**
 * "Merge" on one pull request, as the person who clicked. The run ends `done` with the merge result
 * (see {@see PullRequestMerger}); the outcome says whether it merged.
 */
class MergePullRequestJob extends ThreadActionJob
{
    public const KIND = 'pull-request.merge';

    /** Not promoted: a job that an older release queued has no value for it. */
    public ?bool $keepsOpen = null;

    public function __construct(int $actionRunId, public readonly int $userId, public readonly int $rowId, public readonly string $seenHeadSha, public readonly ?string $method, public readonly bool $bypass, public readonly bool $force = false, ?bool $keepsOpen = null)
    {
        parent::__construct($actionRunId);
        $this->keepsOpen = $keepsOpen;
    }

    public static function kindFor(int $rowId): string
    {
        return self::KIND . ":{$rowId}";
    }

    protected function failureMessage(): string
    {
        return 'Yak could not merge the pull request. Try again in a moment.';
    }

    protected function perform(ActionRun $run): void
    {
        $run->heartbeat('Asking GitHub');

        $result = app(PullRequestMerger::class)->attempt(
            User::query()->findOrFail($this->userId),
            ThreadRepository::query()->findOrFail($this->rowId),
            $this->seenHeadSha,
            $this->method,
            $this->bypass,
            $this->force,
            $this->keepsOpen,
        );

        $run->succeed($result);
    }
}
