<?php

namespace App\Services\Stacks;

use App\Enums\RepositoryRole;
use App\Enums\StackThreadMessageKind;
use App\Enums\TaskStatus;
use App\Enums\ThreadBlockReason;
use App\Enums\TurnState;
use App\Http\Resources\Redesign\PullRequestLinkData;
use App\Models\StackThreadMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Threads\Reviews\ReviewWork;
use App\Services\Threads\ThreadPublishGuard;
use App\Services\Threads\ThreadRequestStatus;
use App\Services\Threads\ThreadWaits;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * The one state of a sub-thread, in the words of the plan board. The board with its bar and count, the Work list, the
 * tabs between sub-threads and the thread list all show this answer. A running turn wins over the result, the failure
 * and the checks of an earlier one; what a person must do comes before all of them.
 *
 * @phpstan-import-type Wait from ThreadWaits
 * @phpstan-import-type PullRequestLink from PullRequestLinkData
 * @phpstan-import-type ReviewWorkState from ReviewWork
 *
 * @phpstan-type BoardRowState 'planned'|'starting'|'waiting'|'working'|'needs_you'|'checks'|'ready'|'merged'|'closed'|'failed'|'stopped'|'done'
 * @phpstan-type SubThread array{state: BoardRowState, text: string, stackState: string, question: ?array{id: string, text: string}, pullRequest: ?PullRequestLink, takenOver: ?string}
 */
final class SubThreadState
{
    /** The work is over, so nothing in the sub-thread waits for anybody. */
    public const array OVER_STATES = ['merged', 'closed', 'stopped'];

    /** The checks of a pull request never answered, so nobody can say that it is ready. */
    private const string NO_ANSWER = 'No answer from CI';

    /** The work ended, but Yak stopped on its review and left findings to a person. */
    public const string FINDINGS_OPEN = 'Review findings open';

    /** Its first turn never began, because its sandbox could not be built. */
    public const string COULD_NOT_START = 'Could not start';

    /** The thread waits for its turn and goes on by itself. */
    private const array QUEUED_REASONS = [ThreadBlockReason::WaitingForSandbox, ThreadBlockReason::WaitingForAccount];

    /**
     * @param  Collection<int, Thread>  $children
     * @param  array<int, Wait|null>|null  $waits  what `ThreadWaits::for` answered for them, when the caller has it
     * @param  array<int, ReviewWorkState>|null  $reviewWork  what `ReviewWork::for` answered for their pull requests, when the caller has it
     * @return array<int, SubThread> by thread id
     */
    public static function for(Collection $children, User $viewer, ?array $waits = null, ?array $reviewWork = null): array
    {
        if ($children->isEmpty()) {
            return [];
        }

        (new EloquentCollection($children->all()))->loadMissing(['root', 'repositories', 'tasks:id,thread_id,status,completed_at,clarification_rounds', 'takenOverBy:id,name']);
        $waits ??= ThreadWaits::for($children, $viewer);
        ThreadRepository::loadChecksSettings($children->flatMap(fn (Thread $child) => $child->repositories));
        $stackStates = StackListing::states($children);
        $failedStarts = self::failedStarts($children, $stackStates);
        $claudeWaits = self::claudeWaits($children, $stackStates);
        $reviewWork ??= ReviewWork::for($children->filter(fn (Thread $child): bool => ! in_array($stackStates[$child->id], ['closed', 'working'], true))->flatMap(fn (Thread $child) => $child->repositories));
        $states = [];

        foreach ($children as $child) {
            $wait = $waits[$child->id] ?? null;
            $rows = $child->repositories->filter(fn (ThreadRepository $row): bool => $row->role !== RepositoryRole::Context && $row->pull_request_url !== null && $row->pull_request_number !== null)->sortBy('id')->values();
            /** @var Collection<int, PullRequestLink> $pullRequests */
            $pullRequests = $rows->map(fn (ThreadRepository $row): array => PullRequestLinkData::fromRow($row));
            $takenOver = self::takenOver($child, $viewer);
            [$state, $text] = self::decide($child, $stackStates[$child->id], $wait, $pullRequests, $takenOver, isset($failedStarts[$child->id]), isset($claudeWaits[$child->id]), array_values(array_intersect_key($reviewWork, $rows->keyBy('id')->all())));
            $states[$child->id] = ['state' => $state, 'text' => $text, 'stackState' => $stackStates[$child->id], 'question' => $wait['question'] ?? null, 'pullRequest' => $pullRequests->first(), 'takenOver' => $takenOver];
        }

        return $states;
    }

    /**
     * The open sub-threads whose first start failed, with the time of it. One that starts again, that a person took over, or
     * that another reason holds is none of them: a new try would not help it.
     *
     * @param  Collection<int, Thread>  $children
     * @param  array<int, string>  $stackStates  what `StackListing::states` answered for them
     * @return array<int, CarbonInterface|null> by thread id
     */
    public static function failedStarts(Collection $children, array $stackStates): array
    {
        $candidates = $children->filter(fn (Thread $child): bool => $child->isOpen() && $child->start_requested_at === null && $child->taken_over_at === null
            && ($child->blocked_reason === ThreadBlockReason::RestoreFailed || ($child->blocked_reason === null && $stackStates[$child->id] === 'failed')));

        if ($candidates->isEmpty()) {
            return [];
        }

        $hasRuns = TaskRun::query()->whereIn('thread_id', $candidates->pluck('id'))->distinct()->pluck('thread_id')->flip();
        $failedStarts = $candidates->reject(fn (Thread $child): bool => $hasRuns->has($child->id));
        $failures = $failedStarts->isEmpty() ? collect() : StackThreadMessage::query()->whereIn('from_thread_id', $failedStarts->pluck('id'))->where('kind', StackThreadMessageKind::Failure)->orderBy('id')->get(['from_thread_id', 'created_at'])->keyBy('from_thread_id');

        /** @var array<int, CarbonInterface|null> $times */
        $times = $failedStarts->mapWithKeys(fn (Thread $child): array => [$child->id => $child->blocked_at ?? $failures->get($child->id)?->created_at])->all();

        return $times;
    }

    /**
     * The working sub-threads whose turn stands still because Claude's API does not answer.
     *
     * @param  Collection<int, Thread>  $children
     * @param  array<int, string>  $stackStates  what `StackListing::states` answered for them
     * @return array<int, int> by thread id
     */
    private static function claudeWaits(Collection $children, array $stackStates): array
    {
        $working = $children->filter(fn (Thread $child): bool => $stackStates[$child->id] === 'working');

        if ($working->isEmpty()) {
            return [];
        }

        return TaskRun::query()->whereIn('thread_id', $working->pluck('id'))->where('turn_state', TurnState::Running)->whereNotNull('claude_wait')->get(['id', 'thread_id', 'claude_wait'])
            ->filter(fn (TaskRun $run): bool => ($run->claude_wait['retryAt'] ?? null) !== null)
            ->pluck('id', 'thread_id')->all();
    }

    /**
     * @param  ?Wait  $wait
     * @param  Collection<int, PullRequestLink>  $pullRequests
     * @param  list<ReviewWorkState>  $reviewWork
     * @return array{0: BoardRowState, 1: string}
     */
    private static function decide(Thread $child, string $stackState, ?array $wait, Collection $pullRequests, ?string $takenOver, bool $couldNotStart, bool $waitsForClaude, array $reviewWork): array
    {
        $headTask = $child->tasks->sortByDesc('id')->first();
        $head = $headTask?->status;
        $isWorking = $stackState === 'working';
        $isQueued = in_array($child->blocked_reason, self::QUEUED_REASONS, true);
        $live = $pullRequests->whereIn('state', ['open', 'draft']);
        $hasNoAnswer = $live->contains('ciStatus', 'no_answer');
        $hasEnded = $pullRequests->isNotEmpty() && $live->isEmpty();
        $isHeld = $child->unpushed_commits_error !== null && ThreadPublishGuard::waitsForOwner($child);

        return match (true) {
            $hasEnded && ! $isWorking && $pullRequests->contains('state', 'merged') => ['merged', 'Merged'],
            $child->rootThread()->stack_stopped_at !== null && in_array($stackState, ['closed', 'waiting', 'queued', 'starting'], true) => ['stopped', 'Stopped'],
            $stackState === 'closed' => ['closed', 'Closed'],
            $wait !== null && $wait['isForViewer'] => ['needs_you', $wait['text']],
            $isQueued => ['waiting', 'Waits for a free place'],
            $stackState === 'queued' => ['waiting', $child->current_step ?: 'Waits for a free place'],
            // The turn stands still until somebody answers the question that it holds open.
            $wait !== null && $headTask?->hasOpenQuestion() === true => ['waiting', $wait['text']],
            $isWorking && $waitsForClaude => ['working', 'Waits for Claude'],
            $isWorking => ['working', $child->current_step ?: 'Working'],
            $couldNotStart => ['failed', self::COULD_NOT_START],
            // A try that failed marks the thread, and the next one follows by itself.
            $stackState === 'starting' && $child->start_requested_at !== null => ['starting', 'Starting'],
            ! $isHeld && ThreadRequestStatus::isFailedTask($child, $headTask) => ['failed', 'Failed'],
            $stackState === 'failed' => ['failed', match (true) {
                $hasNoAnswer => self::NO_ANSWER,
                // The turn ended well and only the checks stay red: the page of the sub-thread does not say Failed either.
                $live->contains('ciStatus', 'failing') && ! ThreadRequestStatus::hasFailed($child) => 'Checks failed',
                default => 'Failed',
            }],
            $child->blocked_reason === ThreadBlockReason::WaitingForRepository => ['waiting', 'Waits for the repository setup'],
            $child->blocked_reason === ThreadBlockReason::ServerUnreachable => ['waiting', 'Waits for its server'],
            $child->blocked_reason !== null => ['failed', $child->blocked_reason === ThreadBlockReason::RepositorySetupFailed ? 'Repository setup failed' : 'Blocked'],
            $wait !== null => ['waiting', $wait['text']],
            $live->contains('ciStatus', 'failing') => ['failed', 'Checks failed'],
            $hasNoAnswer => ['failed', self::NO_ANSWER],
            $live->contains('ciStatus', 'pending') => ['checks', 'Checks are running'],
            // No turn runs, so this is no `working`, which offers to stop one.
            in_array('fixing', $reviewWork, true) => ['checks', 'Fixing review feedback'],
            in_array('reviewing', $reviewWork, true) => ['checks', 'Yak reviewing'],
            $reviewWork !== [] => ['waiting', self::FINDINGS_OPEN],
            $live->isNotEmpty() => ['ready', 'Ready to merge'],
            $hasEnded => ['closed', 'Pull request closed'],
            $isHeld => ['waiting', 'Waits for the owner to publish'],
            $child->unpushed_commits_error !== null => ['waiting', 'Not on GitHub yet'],
            // The work is pushed, and its pull request opens only after the checks or the co-owner.
            $head === TaskStatus::AwaitingCi => ['checks', 'Checks are running'],
            $head === TaskStatus::AwaitingCoOwner => ['waiting', 'Waits for a co-owner'],
            $stackState === 'done' && $head === TaskStatus::Running && $child->opens_pull_request => ['working', 'Opens the pull request'],
            $stackState === 'done' => ['done', 'Done'],
            $stackState === 'starting' => ['starting', 'Starting'],
            default => ['waiting', $takenOver ?? 'Waits for the main thread'],
        };
    }

    /**
     * Who works with the sub-thread directly since somebody took it over; null while the main thread drives it.
     */
    public static function takenOver(Thread $child, User $viewer): ?string
    {
        return match (true) {
            $child->taken_over_at === null => null,
            $child->taken_over_by_user_id === $viewer->id => 'You drive this now',
            $child->takenOverBy !== null => Str::before($child->takenOverBy->name, ' ') . ' drives this now',
            default => 'A person drives this now',
        };
    }
}
