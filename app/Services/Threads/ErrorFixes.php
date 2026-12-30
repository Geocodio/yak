<?php

namespace App\Services\Threads;

use App\Enums\BuiltInAutomation;
use App\Enums\DecisionState;
use App\Enums\ErrorFixSection;
use App\Enums\NeedsYouReason;
use App\Enums\StackThreadMessageKind;
use App\Enums\ThreadListStatus;
use App\Enums\ThreadOwnerSide;
use App\Enums\ThreadSource;
use App\Enums\ThreadState;
use App\Enums\ThreadVisibility;
use App\Enums\TurnState;
use App\Models\StackThreadMessage;
use App\Models\StepHold;
use App\Models\Thread;
use App\Models\ThreadConnectionRequest;
use App\Models\ThreadDecision;
use App\Models\ThreadPlan;
use App\Models\ThreadRepository;
use App\Models\ThreadSecretRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * The threads that Yak started for an error: a Sentry alert, a failed check or a preview that did not start. The team
 * sees them in one place, also after somebody claimed one.
 *
 * @phpstan-type QuietErrorThread array{id: string, title: string, repo: string, kind: 'alert'|'check'|'preview', at: ?string, owner: ?array{name: string, isYou: bool}}
 */
final class ErrorFixes
{
    /** shortcut: the group and the page look at the newest errors that still ask for something; page them once a team has this many. */
    public const int LIMIT = 100;

    /** shortcut: the page lists the newest threads with nothing to merge; closing them brings up the older ones. */
    public const int QUIET_LIMIT = 300;

    /**
     * Keeps the root threads of the whole team that Yak started for an error.
     *
     * @param  Builder<covariant Thread>  $query
     */
    public static function startedByError(Builder $query): void
    {
        $query->whereNull('threads.created_by_user_id')
            ->where('threads.visibility', ThreadVisibility::Team)
            ->where(fn (Builder $threads) => $threads
                ->whereIn('threads.source', [ThreadSource::Sentry, ThreadSource::PreviewRepair])
                ->orWhereHas('tasks', fn (Builder $tasks) => $tasks->withoutGlobalScopes()->whereIn('source', [BuiltInAutomation::CiFailures->value, BuiltInAutomation::FlakyTests->value])));
    }

    /**
     * Keeps the threads whose row may ask for something, so the many that led to nothing are never built as rows. The
     * row itself decides, in {@see section()}.
     *
     * @param  Builder<covariant Thread>  $query
     */
    public static function mayAskForSomething(Builder $query): void
    {
        $query->where(fn (Builder $threads) => $threads
            ->where('threads.created_at', '>=', now()->subDay())
            ->orWhere('threads.last_activity_at', '>=', now()->subDay())
            ->orWhere('threads.last_pull_request_event_at', '>=', now()->subDay())
            ->orWhere(self::isUnfinished(...))
            ->orWhereIn('threads.id', Thread::query()->withoutGlobalScopes()->whereNotNull('parent_thread_id')->where('status', 'open')->where(self::isUnfinished(...))->select('parent_thread_id'))
            ->orWhereIn('threads.id', ThreadRepository::query()->join('threads as members', 'members.id', '=', 'thread_repositories.thread_id')->where('merge_keeps_open', true)->selectRaw('coalesce(members.root_thread_id, members.id)'))
            ->orWhereIn('threads.id', StackThreadMessage::query()->where('kind', StackThreadMessageKind::Question)->select('root_thread_id')));
    }

    /**
     * A thread or a sub-thread with work, a question or a problem of its own. Everything that {@see ThreadWaits} can ask
     * for is in here too, as a thread that this leaves out is offered for closing.
     *
     * @param  Builder<covariant Thread>  $query
     */
    private static function isUnfinished(Builder $query): void
    {
        $query->whereNotNull('open_questions')
            ->orWhereNotNull('blocked_reason')
            ->orWhereNotNull('unpushed_commits_error')
            ->orWhereNotNull('remaining_work')
            ->orWhere('owner_side', ThreadOwnerSide::Device)
            ->orWhere(fn (Builder $threads) => ThreadRequestStatus::scope($threads, ['waiting_for_co_owner', 'needs_you', 'stopped', 'working']))
            ->orWhereHas('tasks', fn (Builder $tasks) => $tasks->withoutGlobalScopes()->whereNotNull('clarification_rounds')->orWhereIn('early_warning->state', ['shown', 'tagged']))
            ->orWhereIn('threads.id', StepHold::query()->whereNull('answer')->select('thread_id'))
            ->orWhereIn('threads.id', ThreadConnectionRequest::query()->where('state', 'open')->select('thread_id'))
            ->orWhereIn('threads.id', ThreadSecretRequest::query()->where('state', 'open')->select('thread_id'))
            ->orWhereIn('threads.id', ThreadDecision::query()->where('kind', 'choice')->where('state', DecisionState::Variants)->select('thread_id'))
            ->orWhereIn('threads.id', ThreadPlan::query()->whereNull('started_at')->select('thread_id'))
            ->orWhereHas('repositories', fn (Builder $repositories) => $repositories->where(fn (Builder $open) => $open
                ->where(fn (Builder $pullRequest) => $pullRequest->whereNotNull('pull_request_url')->where(fn (Builder $state) => $state->whereNull('pull_request_state')->orWhereNotIn('pull_request_state', ['merged', 'closed'])))
                ->orWhere(fn (Builder $pushed) => $pushed->whereNotNull('last_pushed_sha')->whereNull('pull_request_state'))));
    }

    /**
     * Where the thread of a list row stands, the same for everybody.
     *
     * @param  array<string, mixed>  $row
     * @param  bool  $isKeptOpen  whether a person kept the thread open at its last merge
     */
    public static function section(array $row, Thread $thread, bool $isKeptOpen): ErrorFixSection
    {
        $state = ThreadState::from($row['viewerState']);
        // The work of a sub-thread is work of the error too.
        $members = collect([$thread])->concat($thread->children);
        $pullRequestStates = array_column($row['pullRequests'], 'state');

        return match (true) {
            $row['isAsking'] || ! in_array($row['needsYouReason'], [null, NeedsYouReason::Blocked->value], true) => ErrorFixSection::Asks,
            array_diff($pullRequestStates, ['merged', 'closed']) !== [] => ErrorFixSection::Ready,
            in_array($state, [ThreadState::Working, ThreadState::ChecksRunning], true) || $members->contains('owner_side', ThreadOwnerSide::Device) => ErrorFixSection::Working,
            $row['needsYouReason'] !== null || filled($thread->remaining_work) || $isKeptOpen,
            array_any([$row, ...$row['children']], fn (array $member): bool => $member['isFailed'] || $member['status'] === ThreadListStatus::Blocked->value || $member['lastTurnState'] === TurnState::StoppedByGuard),
            $members->contains(fn (Thread $member): bool => $member->unpushed_commits_error !== null || $member->repositories->contains(fn (ThreadRepository $repository): bool => $repository->hasPushWithoutPullRequest())) => ErrorFixSection::Look,
            $thread->getAttribute('latest_run_id') === null && $thread->created_at?->greaterThan(now()->subDay()) === true => ErrorFixSection::Working,
            in_array('merged', $pullRequestStates, true) && ($row['idleDays'] ?? 0) < 1 => ErrorFixSection::Done,
            default => ErrorFixSection::Nothing,
        };
    }

    /** @return 'alert'|'check'|'preview' */
    public static function kind(Thread $thread): string
    {
        return match ($thread->source) {
            ThreadSource::Sentry => 'alert',
            ThreadSource::PreviewRepair => 'preview',
            default => 'check',
        };
    }

    /**
     * How many open error threads the viewer may see.
     */
    public static function openCount(User $viewer): int
    {
        return self::open($viewer)->count();
    }

    /**
     * The open threads that cannot ask for anything, the newest first, and how many there are.
     *
     * @return array{threads: list<QuietErrorThread>, count: int}
     */
    public static function quiet(User $viewer): array
    {
        $quiet = self::open($viewer)->whereNotIn('threads.id', self::open($viewer)->where(self::mayAskForSomething(...))->select('threads.id'));

        $threads = [];

        foreach ($quiet->clone()->with('owner:id,name')->latest('threads.created_at')->latest('threads.id')->limit(self::QUIET_LIMIT)->get() as $thread) {
            $threads[] = self::quietRow($thread, $viewer, $thread->owner);
        }

        return ['threads' => $threads, 'count' => $quiet->count()];
    }

    /**
     * @return QuietErrorThread
     */
    public static function quietRow(Thread $thread, User $viewer, ?User $owner): array
    {
        return [
            'id' => $thread->public_id,
            'title' => Str::limit($thread->title, 120),
            'repo' => $thread->repo,
            'kind' => self::kind($thread),
            'at' => ($thread->last_activity_at ?? $thread->created_at)?->toIso8601String(),
            'owner' => self::ownerOf($owner, $viewer),
        ];
    }

    /**
     * @return ?array{name: string, isYou: bool}
     */
    public static function ownerOf(?User $owner, User $viewer): ?array
    {
        return $owner === null ? null : ['name' => $owner->name, 'isYou' => $owner->id === $viewer->id];
    }

    /**
     * @return Builder<Thread>
     */
    public static function open(User $viewer): Builder
    {
        return ThreadList::withoutClosing(Thread::query()->withoutVisibilityScope()->visibleTo($viewer)->listed()->whereNull('parent_thread_id')->where('threads.status', 'open')->where(self::startedByError(...)));
    }
}
