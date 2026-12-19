<?php

namespace App\Jobs\Threads;

use App\Models\ActionRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Threads\PullRequests\PullRequestMerger;
use App\Services\Threads\Reviews\ReviewLoop;
use App\Services\Threads\ThreadTurns;

/**
 * "Merge" on one pull request, as the person who clicked. The run ends `done` with the merge result
 * (see {@see PullRequestMerger}); the outcome says whether it merged.
 */
class MergePullRequestJob extends ThreadActionJob
{
    public const KIND = 'pull-request.merge';

    public function __construct(int $actionRunId, public readonly int $userId, public readonly int $rowId, public readonly string $seenHeadSha, public readonly ?string $method, public readonly bool $bypass, public readonly bool $force = false)
    {
        parent::__construct($actionRunId);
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
        $user = User::query()->findOrFail($this->userId);
        $row = ThreadRepository::query()->findOrFail($this->rowId);
        $thread = Thread::query()->withoutGlobalScopes()->find($row->thread_id);

        // A fix turn that runs now would push after the merge was asked for: it stops, and stays stopped for this person.
        if ($thread !== null && ReviewLoop::isFixTurn(ThreadTurns::activeTurn($thread))) {
            app(ThreadTurns::class)->stop($thread, $user, pausesQueue: false);
        }

        $run->heartbeat('Asking GitHub');

        $result = app(PullRequestMerger::class)->attempt(
            $user,
            $row,
            $this->seenHeadSha,
            $this->method,
            $this->bypass,
            $this->force,
        );

        $run->succeed($result);
    }
}
