<?php

namespace App\Services\Threads;

use App\Enums\CoOwnerRequestStatus;
use App\Enums\DecisionState;
use App\Enums\NeedsYouReason;
use App\Enums\StackThreadMessageKind;
use App\Enums\TaskStatus;
use App\Enums\ThreadVisibility;
use App\Models\Artifact;
use App\Models\CoOwnerRequest;
use App\Models\Repository;
use App\Models\StackThreadMessage;
use App\Models\StepHold;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadConnectionRequest;
use App\Models\ThreadDecision;
use App\Models\ThreadPlan;
use App\Models\ThreadShare;
use App\Models\User;
use App\Models\YakTask;
use App\Services\RepoClarificationResolver;
use App\Services\Threads\Holds\HoldAnswerers;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * What an open thread waits for from a person. The thread list, its count, the header and the plan board all read it
 * here, so they name the same reason. `text` names the person to everybody else: "Asks you" for one is "Asks Jane" for the others.
 * `questionText` holds the words of every question; `question` only the ones that can be answered by their id.
 *
 * @phpstan-type Wait array{reason: NeedsYouReason, isForViewer: bool, label: string, text: string, question: ?array{id: string, text: string}, questionText: ?string}
 * @phpstan-type Candidate array{reason: NeedsYouReason, userIds: list<int>, isForViewer: bool, subject: string, question: ?array{id: string, text: string}}
 */
final class ThreadWaits
{
    private const int QUESTION_LENGTH = 300;

    /**
     * One wait for each thread, or null: the first that the viewer can end, else the first that somebody else can. A
     * thread the viewer cannot see reads null. The number of queries does not grow with the number of threads.
     *
     * @param  Collection<int, Thread>  $threads
     * @return array<int, Wait|null> by thread id
     */
    public static function for(Collection $threads, User $viewer): array
    {
        $waits = $threads->mapWithKeys(fn (Thread $thread): array => [$thread->id => null])->all();
        $open = self::visibleOpenThreads($threads, $viewer);

        if ($open->isEmpty()) {
            return $waits;
        }

        $chosen = [];

        foreach (self::candidates($open, $viewer) as $threadId => $candidates) {
            $chosen[$threadId] = Arr::first($candidates, fn (array $candidate): bool => $candidate['isForViewer']) ?? $candidates[0];
        }

        $otherIds = array_merge(...array_map(fn (array $candidate): array => $candidate['isForViewer'] ? [] : $candidate['userIds'], array_values($chosen)));
        $names = $otherIds === [] ? collect() : User::query()->whereKey(array_unique($otherIds))->pluck('name', 'id');

        foreach ($chosen as $threadId => $candidate) {
            $waits[$threadId] = [
                'reason' => $candidate['reason'],
                'isForViewer' => $candidate['isForViewer'],
                'label' => self::label($candidate),
                'text' => $candidate['isForViewer'] ? self::textForViewer($candidate) : self::textForOthers($candidate, $names),
                'question' => $candidate['question'],
                'questionText' => $candidate['reason'] === NeedsYouReason::Question ? $candidate['question']['text'] ?? $candidate['subject'] : null,
            ];
        }

        return $waits;
    }

    /**
     * @param  Collection<int, Thread>  $threads
     * @return EloquentCollection<int, Thread>
     */
    private static function visibleOpenThreads(Collection $threads, User $viewer): EloquentCollection
    {
        $open = new EloquentCollection($threads->filter(fn (Thread $thread): bool => $thread->isOpen() && ! $thread->is_legacy)->values()->all());

        if ($open->isEmpty()) {
            return $open;
        }

        $open->loadMissing('root');
        $privateRootIds = $open->map(fn (Thread $thread): Thread => $thread->rootThread())
            ->filter(fn (Thread $root): bool => $root->visibility === ThreadVisibility::Private && $root->owner_user_id !== $viewer->id)
            ->pluck('id')->unique()->all();
        $sharedRootIds = $privateRootIds === [] ? [] : ThreadShare::query()->whereIn('thread_id', $privateRootIds)->where('user_id', $viewer->id)->pluck('thread_id')->all();

        return $open->filter(fn (Thread $thread): bool => ! in_array($thread->rootThread()->id, $privateRootIds, true) || in_array($thread->rootThread()->id, $sharedRootIds, true))->values();
    }

    /**
     * Everything each thread waits for, the most important first.
     *
     * @param  EloquentCollection<int, Thread>  $threads
     * @return array<int, non-empty-list<Candidate>> by thread id
     */
    private static function candidates(EloquentCollection $threads, User $viewer): array
    {
        $ids = $threads->pluck('id')->all();
        $requests = CoOwnerRequest::query()
            ->join('tasks', 'tasks.id', '=', 'co_owner_requests.task_id')
            ->whereIn('tasks.thread_id', $ids)
            ->get(['tasks.thread_id as thread_id', 'co_owner_requests.id', 'co_owner_requests.status', 'co_owner_requests.asked_user_ids'])
            ->groupBy('thread_id');
        $tasks = YakTask::query()->withoutGlobalScopes()
            ->whereIn('thread_id', $ids)
            ->orderBy('id')
            ->get(['id', 'status', 'thread_id', 'parent_task_id', 'started_by_user_id', 'slack_user_id', 'early_warning', 'tagged_co_owner_user_id', 'repo', 'session_id', 'clarification_options', 'clarification_rounds'])
            ->groupBy('thread_id');
        $connections = ThreadConnectionRequest::query()->with('connection:id,name')->whereIn('thread_id', $ids)->where('state', 'open')->orderBy('id')->get()->groupBy('thread_id');
        // A choice is between two shared pages, so a thread without any has none to make.
        $withPages = Artifact::query()->shared()->join('tasks', 'tasks.id', '=', 'artifacts.yak_task_id')->whereIn('tasks.thread_id', $ids)->groupBy('tasks.thread_id')->havingRaw('count(*) > 1')->pluck('tasks.thread_id');
        $choices = $withPages->isEmpty() ? collect() : ThreadDecision::query()->whereIn('thread_id', $withPages)->where('kind', 'choice')->where('state', DecisionState::Variants)->get(['id', 'thread_id', 'raised_by_user_id'])->keyBy('thread_id');
        $plans = ThreadPlan::query()->whereIn('thread_id', $threads->whereNull('parent_thread_id')->pluck('id'))->whereNull('started_at')->whereHas('parts', fn ($parts) => $parts->whereNull('left_out_at'))->get(['id', 'thread_id', 'requested_by_user_id'])->keyBy('thread_id');
        $leftOpen = self::questionsLeftOpen($threads);
        $holds = StepHold::query()->whereIn('thread_id', $ids)->whereNull('answer')->orderBy('id')->get(['id', 'thread_id', 'title', 'tool_name', 'answerable_by', 'answerer_ids'])->groupBy('thread_id');
        $holdRepositories = $holds->isEmpty() ? collect() : Repository::query()->whereIn('slug', $threads->whereIn('id', $holds->keys())->pluck('repo')->filter()->unique())->get()->keyBy('slug');
        // Only a handed over thread needs to know who asked from Slack.
        $slackIds = $threads->filter(fn (Thread $thread): bool => $thread->rootThread()->former_owner_ids !== null)
            ->flatMap(fn (Thread $thread): Collection => $tasks->get($thread->id, collect())->whereNull('started_by_user_id')->pluck('slack_user_id'))->filter()->unique();
        $slackUserIds = $slackIds->isEmpty() ? collect() : User::query()->whereIn('slack_user_id', $slackIds)->pluck('id', 'slack_user_id');
        $activeSlugs = null;
        $found = [];

        foreach ($threads as $thread) {
            $threadTasks = $tasks->get($thread->id, collect());
            $asker = ActiveRequester::personIdFor($thread, $threadTasks);
            $latestRequest = $requests->get($thread->id, collect())->sortByDesc('id')->first();
            $openHolds = $holds->get($thread->id);
            [$choice, $plan, $message] = [$choices->get($thread->id), $plans->get($thread->id), $leftOpen->get($thread->id)];
            $candidates = [
                $latestRequest?->status === CoOwnerRequestStatus::Pending ? self::candidate(NeedsYouReason::CoOwner, $latestRequest->asked_user_ids, $viewer, isForEveryone: false) : null,
                $latestRequest === null ? self::earlyWarning($thread, $threadTasks, $viewer, $slackUserIds) : null,
                self::repositoryQuestion($thread, $threadTasks, $viewer, $slackUserIds, $activeSlugs),
                $threadTasks->last()?->status === TaskStatus::AwaitingClarification || $threadTasks->last()?->hasOpenQuestion() === true ? self::candidate(NeedsYouReason::Question, [$asker], $viewer, ($threadTasks->last()->pendingClarificationQuestions()[0] ?? null)->question ?? '') : null,
                ...array_map(fn (array $entry): array => self::candidate(NeedsYouReason::Question, [$entry['userId'] ?? null], $viewer, question: ['id' => $entry['id'], 'text' => Str::limit((string) ($entry['questions'][0]['text'] ?? ''), self::QUESTION_LENGTH)]), $thread->open_questions ?? []),
                ...array_values($connections->get($thread->id, collect())->map(fn (ThreadConnectionRequest $request): array => self::candidate(NeedsYouReason::Connection, [$request->kind === 'sign_in' ? $request->user_id : $thread->standInFor($request->user_id)], $viewer, ($request->kind === 'sign_in' ? 'sign in to ' : 'decide about ') . $request->connection?->name))->all()),
                $openHolds === null ? null : self::heldStep($thread, $openHolds, $thread->hasRepository() ? $holdRepositories->get($thread->repo) : null, $viewer),
                $choice === null ? null : self::candidate(NeedsYouReason::Choice, [$thread->standInFor($choice->raised_by_user_id) ?? $asker], $viewer),
                $plan === null ? null : self::candidate(NeedsYouReason::Plan, [$thread->standInFor($plan->requested_by_user_id) ?? $asker], $viewer),
                $message === null ? null : self::candidate(NeedsYouReason::Question, [$asker], $viewer, question: ['id' => "message-{$message->id}", 'text' => Str::limit($message->text, self::QUESTION_LENGTH)]),
            ];
            $candidates = array_values(array_filter($candidates));

            if ($candidates !== []) {
                $found[$thread->id] = $candidates;
            }
        }

        return $found;
    }

    /**
     * An open held step waits for everybody who may answer it, as far as the cache knows. The cache is the only source:
     * this runs on page loads, which never wait on GitHub, and a job keeps it fresh while the step is held.
     *
     * @param  EloquentCollection<int, StepHold>  $openHolds
     * @return Candidate
     */
    private static function heldStep(Thread $thread, EloquentCollection $openHolds, ?Repository $repository, User $viewer): array
    {
        $isForViewer = HoldAnswerers::openHoldsWaitFor($thread, $viewer, $openHolds, $repository);
        $latest = $openHolds->last();
        $subject = (string) $latest?->displayTitle();
        $ownerId = $thread->effectiveOwnerUserId();

        return ['reason' => NeedsYouReason::HeldStep, 'userIds' => $ownerId === null ? [] : [$ownerId], 'isForViewer' => $isForViewer, 'subject' => $subject, 'question' => null];
    }

    /**
     * @param  array<int, int|null>  $userIds
     * @param  ?array{id: string, text: string}  $question
     * @param  bool  $isForEveryone  whether everybody who sees the thread may act when no person is known
     * @return Candidate
     */
    private static function candidate(NeedsYouReason $reason, array $userIds, User $viewer, string $subject = '', ?array $question = null, bool $isForEveryone = true): array
    {
        $userIds = array_values(array_filter($userIds));

        return ['reason' => $reason, 'userIds' => $userIds, 'isForViewer' => $userIds === [] ? $isForEveryone : in_array($viewer->id, $userIds, true), 'subject' => $subject, 'question' => $question];
    }

    /**
     * The words of the thread list.
     *
     * @param  Candidate  $candidate
     */
    private static function label(array $candidate): string
    {
        return match ($candidate['reason']) {
            NeedsYouReason::Question => 'Asked you a question',
            NeedsYouReason::CoOwner => 'Waiting for your co-owner decision',
            NeedsYouReason::EarlyWarning => 'Pick a co-owner or decline',
            NeedsYouReason::RepositoryQuestion => 'Which repository?',
            NeedsYouReason::Connection => Str::ucfirst($candidate['subject']),
            NeedsYouReason::Choice => 'Pick a page',
            NeedsYouReason::Plan => 'Plan waits for Start',
            NeedsYouReason::HeldStep => 'Step held · ' . $candidate['subject'],
            default => 'Needs you',
        };
    }

    /**
     * @param  Candidate  $candidate
     */
    private static function textForViewer(array $candidate): string
    {
        return match ($candidate['reason']) {
            NeedsYouReason::Question => 'Asks you',
            NeedsYouReason::CoOwner => 'Decide as co-owner',
            default => self::label($candidate),
        };
    }

    /**
     * @param  Candidate  $candidate
     * @param  Collection<int, string>  $names
     */
    private static function textForOthers(array $candidate, Collection $names): string
    {
        $people = array_values(array_filter(array_map(fn (int $id): string => Str::before((string) $names->get($id), ' '), $candidate['userIds'])));
        $who = $people === [] ? 'a person' : Arr::join($people, ', ', ' or ');

        return match ($candidate['reason']) {
            NeedsYouReason::Question => "Asks {$who}",
            NeedsYouReason::CoOwner => $people === [] ? 'Waits for a co-owner' : "Waits for a co-owner: {$who}",
            NeedsYouReason::EarlyWarning => "Waits for {$who} to pick a co-owner",
            NeedsYouReason::RepositoryQuestion => "Waits for {$who} to pick a repository",
            NeedsYouReason::Connection => "Waits for {$who} to {$candidate['subject']}",
            NeedsYouReason::Choice => "Waits for {$who} to pick a page",
            NeedsYouReason::Plan => "Waits for {$who} to start the plan",
            default => "Waits for {$who}",
        };
    }

    /**
     * The question each sub-thread sent to its main thread and the main thread left open. While the main thread works it
     * may still answer by itself, and a turn of the sub-thread after the question means that somebody answered there.
     *
     * @param  EloquentCollection<int, Thread>  $threads
     * @return Collection<int, StackThreadMessage> by thread id
     */
    private static function questionsLeftOpen(EloquentCollection $threads): Collection
    {
        $ids = $threads->filter(fn (Thread $thread): bool => $thread->isChild() && $thread->result_summary === null)->pluck('id');

        if ($ids->isEmpty()) {
            return collect();
        }

        return StackThreadMessage::query()
            ->whereIn('from_thread_id', $ids)
            ->where('kind', StackThreadMessageKind::Question)
            ->whereNotExists(StackThreadMessage::query()->from('stack_thread_messages as later')->selectRaw('1')->whereColumn('later.to_thread_id', 'stack_thread_messages.from_thread_id')->whereColumn('later.id', '>', 'stack_thread_messages.id'))
            ->whereNotExists(TaskRun::query()->selectRaw('1')->whereColumn('task_runs.thread_id', 'stack_thread_messages.from_thread_id')->whereColumn('task_runs.started_at', '>', 'stack_thread_messages.created_at'))
            ->whereNotExists(TaskRun::query()->selectRaw('1')->whereColumn('task_runs.thread_id', 'stack_thread_messages.root_thread_id')->whereIn('turn_state', ThreadTurns::ACTIVE_STATES))
            ->orderBy('id')
            ->get(['id', 'from_thread_id', 'text'])
            ->keyBy('from_thread_id');
    }

    /**
     * The requester owes the early warning an answer while it is shown and no co-owner request exists.
     *
     * @param  Collection<int, YakTask>  $tasks
     * @param  Collection<string, int>  $slackUserIds
     * @return ?Candidate
     */
    private static function earlyWarning(Thread $thread, Collection $tasks, User $viewer, Collection $slackUserIds): ?array
    {
        $request = $tasks->first(fn (YakTask $task): bool => $task->early_warning !== null && $task->parent_task_id === null);
        $state = $request->early_warning['state'] ?? null;

        if ($request === null || ! ($state === 'shown' || ($state === 'tagged' && $request->tagged_co_owner_user_id === null))) {
            return null;
        }

        return self::forRequester(NeedsYouReason::EarlyWarning, $thread->standInFor($request->started_by_user_id ?? $slackUserIds->get((string) $request->slack_user_id)), $request->slack_user_id, $viewer, isForEveryone: false);
    }

    /**
     * Only when the page shows the repository card: the head task offers repositories or awaits the choice.
     *
     * @param  Collection<int, YakTask>  $tasks
     * @param  Collection<string, int>  $slackUserIds
     * @param  list<string>|null  $activeSlugs  loaded on first use
     * @return ?Candidate
     */
    private static function repositoryQuestion(Thread $thread, Collection $tasks, User $viewer, Collection $slackUserIds, ?array &$activeSlugs): ?array
    {
        $head = $tasks->last();

        if ($thread->hasRepository() || $head === null || $head->status === TaskStatus::Cancelled) {
            return null;
        }

        $offered = array_values(array_filter((array) ($head->clarification_options ?? []), 'is_string'));

        if ($offered === [] && ! RepoClarificationResolver::awaitingRepoChoice($head)) {
            return null;
        }

        $activeSlugs ??= Repository::selectable()->where('is_active', true)->pluck('slug')->map(fn (mixed $slug): string => (string) $slug)->pipe(fn ($slugs): array => array_values($slugs->all()));

        if (array_intersect($offered === [] ? $activeSlugs : $offered, $activeSlugs) === []) {
            return null;
        }

        $first = $tasks->first();

        return self::forRequester(NeedsYouReason::RepositoryQuestion, $thread->standInFor($thread->created_by_user_id ?? $first->started_by_user_id ?? $slackUserIds->get((string) $first?->slack_user_id)), $first?->slack_user_id, $viewer, isForEveryone: true);
    }

    /**
     * A requester without an account is known by the Slack id alone.
     *
     * @param  bool  $isForEveryone  whether a request without any known requester is for everybody
     * @return Candidate
     */
    private static function forRequester(NeedsYouReason $reason, ?int $userId, ?string $slackUserId, User $viewer, bool $isForEveryone): array
    {
        $isForViewer = match (true) {
            $userId !== null => $userId === $viewer->id,
            filled($slackUserId) => $slackUserId === $viewer->slack_user_id,
            default => $isForEveryone,
        };

        return ['reason' => $reason, 'userIds' => $userId === null ? [] : [$userId], 'isForViewer' => $isForViewer, 'subject' => '', 'question' => null];
    }
}
