<?php

namespace App\Http\Resources\Redesign;

use App\Enums\JointTestState;
use App\Enums\StackThreadMessageKind;
use App\Models\StackThreadMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\ThreadPlan;
use App\Models\ThreadPlanPart;
use App\Models\ThreadRepository;
use App\Models\ThreadWalkthrough;
use App\Models\User;
use App\Services\ClaudeAccounts\ClaudeModelCatalog;
use App\Services\Stacks\StackListing;
use App\Services\Threads\ThreadPublishGuard;
use App\Services\Threads\ThreadTurns;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Throwable;

/**
 * The plan board of a main thread: one row for each part of its plan, or for each sub-thread when there is no plan.
 * A row of a sub-thread the viewer cannot open is left out. The array shapes here are the source of truth for `resources/js/types/redesign.ts`.
 *
 * @phpstan-type Step array{title: string, state: 'pending'|'active'|'done'}
 * @phpstan-type PullRequestLink array{number: int, url: string, state: 'open'|'draft'|'merged'|'closed', ciStatus: 'pending'|'passing'|'failing'|'none', repo: string, additions: ?int, deletions: ?int, changedFiles: ?int}
 * @phpstan-type BoardMessage array{id: int, direction: 'sent'|'received', kind: string, text: string, at: string}
 * @phpstan-type BoardSpan array{kind: 'waiting'|'working'|'checks'|'recording', from: string, to: ?string}
 * @phpstan-type BoardRowState 'planned'|'starting'|'waiting'|'working'|'needs_you'|'checks'|'ready'|'merged'|'closed'|'failed'|'stopped'|'done'
 * @phpstan-type BoardRow array{key: string, threadId: ?string, position: ?int, name: string, title: string, repo: ?string, model: ?string, modelLabel: ?string, effort: ?string, brief: string, why: ?string, state: BoardRowState, stateText: string, steps: list<Step>, pullRequest: ?PullRequestLink, resultSummary: ?string, messages: list<BoardMessage>, spans: list<BoardSpan>, question: ?array{id: string, text: string}, createdAt: ?string, startedAt: ?string, finishedAt: ?string, seconds: ?int, actions: array{canRerun: bool, canEdit: bool, canLeaveOut: bool, canStop: bool}}
 * @phpstan-type ThreadBoard array{headline: ?string, isPlan: bool, isWaitingForStart: bool, canStart: bool, readyCount: int, totalCount: int, anchorSequence: ?int, rows: list<BoardRow>, jointTest: ?array{state: 'waiting'|'running'|'passed'|'failed', summary: ?string}}
 */
final class ThreadBoardData
{
    private const int MESSAGES_PER_ROW = 20;

    /** The states in which the sub-thread does not work and waits for nobody inside Yak. */
    private const array ENDED_STATES = ['ready', 'merged', 'done', 'closed', 'failed', 'checks', 'stopped'];

    /** A sub-thread in one of these states can start again. A closed or merged one is over, and one that works is busy. */
    private const array RERUN_STATES = ['failed', 'done', 'ready', 'checks'];

    /** A pause between two turns that is shorter than this is not drawn as waiting. */
    private const int SHORTEST_WAIT_SECONDS = 2;

    /** A recording without a finished video is drawn as running for this long; after that its render has failed. */
    private const int RECORDING_LIMIT_MINUTES = 60;

    /**
     * Null while the thread has no plan and no sub-thread.
     *
     * @return ThreadBoard|null
     */
    public static function for(Thread $thread, User $viewer): ?array
    {
        if ($thread->isChild() || ! Gate::forUser($viewer)->allows('view', $thread)) {
            return null;
        }

        $plan = $thread->plan;
        $children = Thread::query()->where('parent_thread_id', $thread->id)->orderBy('id')->get();
        $parts = $plan === null ? collect() : $plan->parts()->whereNull('left_out_at')->get();

        if ($children->isEmpty() && $parts->isEmpty()) {
            return null;
        }

        $context = self::context($thread, $children);
        $canDrive = Gate::forUser($viewer)->allows('drive', $thread);
        $rows = [];
        $listed = [];

        foreach ($parts as $part) {
            $child = $part->child_thread_id === null ? null : $children->firstWhere('id', $part->child_thread_id);

            // A part whose sub-thread the viewer cannot open is not named.
            if ($part->child_thread_id !== null && $child === null) {
                continue;
            }

            $listed[] = $child?->id;
            $rows[] = self::row($thread, $plan, $part, $child, $context, $canDrive);
        }

        foreach ($children as $child) {
            if (! in_array($child->id, $listed, true)) {
                $rows[] = self::row($thread, $plan, null, $child, $context, $canDrive);
            }
        }

        usort($rows, fn (array $first, array $second): int => [$first['position'] ?? PHP_INT_MAX] <=> [$second['position'] ?? PHP_INT_MAX]);

        $isPlan = $parts->isNotEmpty();
        $isWaitingForStart = $plan !== null && $isPlan && ! $plan->isStarted();
        $ready = array_filter($rows, fn (array $row): bool => in_array($row['state'], ['ready', 'merged', 'done'], true));

        return [
            'headline' => $plan !== null && $plan->headline !== '' ? $plan->headline : null,
            'isPlan' => $isPlan,
            'isWaitingForStart' => $isWaitingForStart,
            'canStart' => $isWaitingForStart && $canDrive,
            'readyCount' => count($ready),
            'totalCount' => count($rows),
            'anchorSequence' => self::anchorSequence($thread, $plan, $children),
            'rows' => $rows,
            'jointTest' => $plan !== null && $isPlan && $plan->needs_joint_test
                ? ['state' => ($plan->joint_test_state ?? JointTestState::Waiting)->value, 'summary' => $plan->joint_test_summary]
                : null,
        ];
    }

    /**
     * Everything the rows read from other tables, in one query each for all rows.
     *
     * @param  Collection<int, Thread>  $children
     * @return array{repositories: Collection<int, ThreadRepository>, states: array<int, string>, runs: Collection<int, Collection<int, TaskRun>>, messages: Collection<int, Collection<int, StackThreadMessage>>, walkthroughs: Collection<int, ThreadWalkthrough>, labels: array<string, string>, stopped: bool, rootWorks: bool}
     */
    private static function context(Thread $thread, Collection $children): array
    {
        $ids = $children->pluck('id');

        return [
            'repositories' => $ids->isEmpty() ? collect() : ThreadRepository::query()->whereIn('thread_id', $ids)->where('role', '!=', 'context')->orderBy('id')->get()->unique('thread_id')->keyBy('thread_id'),
            'states' => StackListing::states($children),
            'runs' => $ids->isEmpty() ? collect() : TaskRun::query()->whereIn('thread_id', $ids)->whereNotNull('started_at')->orderBy('started_at')->orderBy('id')->get(['id', 'thread_id', 'started_at', 'finished_at'])->groupBy('thread_id'),
            'messages' => $ids->isEmpty() ? collect() : StackThreadMessage::query()->where('root_thread_id', $thread->id)->orderBy('id')->get()->groupBy(fn (StackThreadMessage $message): int => $message->from_thread_id === $thread->id ? $message->to_thread_id : $message->from_thread_id),
            'walkthroughs' => $ids->isEmpty() ? collect() : ThreadWalkthrough::query()->whereIn('thread_id', $ids)->orderBy('id')->get()->groupBy('thread_id')->map(fn (Collection $rows) => $rows->last()),
            'labels' => self::modelLabels(),
            'stopped' => $thread->stack_stopped_at !== null,
            'rootWorks' => $ids->isNotEmpty() && ThreadTurns::activeTurn($thread) !== null,
        ];
    }

    /**
     * @param  array<string, mixed>  $context
     * @return BoardRow
     */
    private static function row(Thread $root, ?ThreadPlan $plan, ?ThreadPlanPart $part, ?Thread $child, array $context, bool $canDrive): array
    {
        $repository = $child === null ? null : $context['repositories']->get($child->id);
        $pullRequest = $repository === null ? null : self::pullRequest($repository);
        $runs = $child === null ? collect() : $context['runs']->get($child->id, collect());
        $question = $child === null ? null : self::question($child, $runs, $context);
        [$state, $stateText] = self::state($root, $plan, $part, $child, $pullRequest, $question, $context);
        $startedAt = $runs->first()?->started_at;
        $hasEnded = in_array($state, self::ENDED_STATES, true);
        $finishedAt = $hasEnded ? ($runs->max('finished_at') ?? $child?->closed_at) : null;
        $hasStarted = $child !== null;

        return [
            'key' => $part->key ?? (string) $child?->name,
            'threadId' => $child?->public_id,
            'position' => $part->position ?? $repository?->merge_position,
            'name' => $part->name ?? Str::ucfirst(str_replace('-', ' ', (string) $child?->name)),
            'title' => $part->title ?? (string) $child?->title,
            'repo' => $part->repo ?? $child?->repo,
            'model' => $child->model ?? $part?->model,
            'modelLabel' => ($model = $child->model ?? $part?->model) === null ? null : ($context['labels'][$model] ?? $model),
            'effort' => $child->effort ?? $part?->effort,
            'brief' => (string) ($child->brief ?? $part?->brief),
            'why' => $part->why ?? $repository?->merge_reason,
            'state' => $state,
            'stateText' => $stateText,
            'steps' => $child->steps ?? [],
            'pullRequest' => $pullRequest,
            'resultSummary' => $child?->result_summary,
            'messages' => $child === null ? [] : self::messages($child, $context['messages']->get($child->id, collect())),
            'spans' => $child === null ? [] : self::spans($child, $runs, $hasEnded, $repository, $context['walkthroughs']->get($child->id)),
            'question' => $question,
            'createdAt' => $child?->created_at?->toIso8601String(),
            'startedAt' => $startedAt?->toIso8601String(),
            'finishedAt' => $finishedAt?->toIso8601String(),
            'seconds' => $startedAt !== null && $finishedAt !== null ? max(0, (int) $startedAt->diffInSeconds($finishedAt)) : null,
            'actions' => [
                'canRerun' => $canDrive && $hasStarted && in_array($state, self::RERUN_STATES, true) && Route::has('threads.rerun'),
                'canEdit' => $canDrive && $part !== null && ! $hasStarted,
                'canLeaveOut' => $canDrive && $part !== null && ! $hasStarted,
                'canStop' => $canDrive && $hasStarted && in_array($state, ['starting', 'waiting', 'working', 'needs_you'], true),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  PullRequestLink|null  $pullRequest
     * @param  array{id: string, text: string}|null  $question
     * @return array{0: BoardRowState, 1: string}
     */
    private static function state(Thread $root, ?ThreadPlan $plan, ?ThreadPlanPart $part, ?Thread $child, ?array $pullRequest, ?array $question, array $context): array
    {
        if ($child === null) {
            return match (true) {
                $part?->start_error !== null => ['failed', (string) $part->start_error],
                $plan?->isStarted() => ['starting', 'Starting'],
                default => ['planned', 'Not started'],
            };
        }

        $listed = $context['states'][$child->id] ?? 'waiting';

        return match (true) {
            $pullRequest !== null && $pullRequest['state'] === 'merged' => ['merged', 'Merged'],
            $context['stopped'] && in_array($listed, ['closed', 'waiting', 'queued', 'starting'], true) => ['stopped', 'Stopped'],
            $listed === 'closed' => ['closed', 'Closed'],
            $listed === 'failed' => ['failed', 'Failed'],
            $question !== null => ['needs_you', 'Asks a question'],
            // A sub-thread that works on its open pull request again is not ready, whatever the last checks said.
            $pullRequest !== null && $listed === 'working' => ['working', $child->current_step ?: 'Working'],
            $pullRequest !== null && $pullRequest['ciStatus'] === 'failing' => ['failed', 'Checks failed'],
            $pullRequest !== null && $pullRequest['ciStatus'] === 'pending' => ['checks', 'Checks are running'],
            $pullRequest !== null => ['ready', 'Ready to merge'],
            $child->unpushed_commits_error === ThreadPublishGuard::HELD_MESSAGE && in_array($listed, ['done', 'waiting'], true) => ['waiting', 'Waits for the owner to publish'],
            $listed === 'done' => ['done', 'Done'],
            $listed === 'queued' => ['waiting', 'Waits for a free place'],
            $listed === 'starting' => ['starting', 'Starting'],
            $listed === 'working' => ['working', $child->current_step ?: 'Working'],
            default => ['waiting', 'Waits for the main thread'],
        };
    }

    private static function time(mixed $value): ?CarbonInterface
    {
        return $value === null ? null : Carbon::parse($value);
    }

    /**
     * @return PullRequestLink|null
     */
    private static function pullRequest(ThreadRepository $repository): ?array
    {
        if ($repository->pull_request_url === null || $repository->pull_request_number === null) {
            return null;
        }

        return [
            'number' => (int) $repository->pull_request_number,
            'url' => $repository->pull_request_url,
            'state' => match (true) {
                $repository->pull_request_state === 'merged' => 'merged',
                $repository->pull_request_state === 'closed' => 'closed',
                $repository->pull_request_is_draft => 'draft',
                default => 'open',
            },
            'ciStatus' => match ($repository->ci_status) {
                null, '' => 'none',
                'passing' => 'passing',
                'failing' => 'failing',
                default => 'pending',
            },
            'repo' => $repository->repo,
            'additions' => $repository->additions,
            'deletions' => $repository->deletions,
            'changedFiles' => $repository->changed_files,
        ];
    }

    /**
     * The first question of the sub-thread that a person has to answer: one it wrote in its own reply, or one it sent to
     * the main thread and the main thread left open. While the main thread works it may still answer by itself, and a
     * turn of the sub-thread after the question means that somebody answered in the sub-thread.
     *
     * @param  Collection<int, TaskRun>  $runs
     * @param  array<string, mixed>  $context
     * @return array{id: string, text: string}|null
     */
    private static function question(Thread $child, Collection $runs, array $context): ?array
    {
        $entry = ($child->open_questions ?? [])[0] ?? null;

        if (! is_array($entry)) {
            $messages = $context['messages']->get($child->id, collect());
            $asked = $messages->last(fn (StackThreadMessage $message): bool => $message->kind === StackThreadMessageKind::Question && $message->from_thread_id === $child->id);
            $isOpen = $asked !== null && ! $context['rootWorks'] && $child->isOpen() && $child->result_summary === null
                && ! $messages->contains(fn (StackThreadMessage $message): bool => $message->to_thread_id === $child->id && $message->id > $asked->id)
                && ! $runs->contains(fn (TaskRun $run): bool => $run->started_at > $asked->created_at);

            return $isOpen ? ['id' => "message-{$asked->id}", 'text' => Str::limit($asked->text, 300)] : null;
        }

        $text = $entry['questions'][0]['text'] ?? null;

        return is_string($text) && $text !== '' ? ['id' => $entry['id'], 'text' => Str::limit($text, 300)] : null;
    }

    /**
     * What went between the main thread and the row: the brief first, then every message in order.
     *
     * @param  Collection<int, StackThreadMessage>  $rows
     * @return list<BoardMessage>
     */
    private static function messages(Thread $child, Collection $rows): array
    {
        $messages = [['id' => 0, 'direction' => 'sent', 'kind' => 'brief', 'text' => Str::limit((string) $child->brief, 300), 'at' => (string) $child->created_at?->toIso8601String()]];

        foreach ($rows->take(self::MESSAGES_PER_ROW) as $row) {
            $messages[] = [
                'id' => $row->id,
                'direction' => $row->from_thread_id === $child->id ? 'received' : 'sent',
                'kind' => $row->kind === StackThreadMessageKind::Failure ? 'failure' : $row->kind->value,
                'text' => Str::limit($row->text, 300),
                'at' => (string) $row->created_at?->toIso8601String(),
            ];
        }

        return $messages;
    }

    /**
     * Waiting, working, checks and recording, from the real times: one working span for each turn, and waiting for
     * the time before the first turn, between turns, and after the last one while the row has not ended.
     *
     * @param  Collection<int, TaskRun>  $runs  the turns that started, oldest first
     * @return list<BoardSpan>
     */
    private static function spans(Thread $child, Collection $runs, bool $hasEnded, ?ThreadRepository $repository, ?ThreadWalkthrough $walkthrough): array
    {
        $spans = [];
        $add = function (string $kind, CarbonInterface $from, ?CarbonInterface $to) use (&$spans): void {
            $spans[] = ['kind' => $kind, 'from' => $from->toIso8601String(), 'to' => $to?->toIso8601String()];
        };
        /** @var ?CarbonInterface $waitsSince */
        $waitsSince = $child->created_at;

        foreach ($runs as $run) {
            if ($waitsSince !== null && $waitsSince->diffInSeconds($run->started_at) >= self::SHORTEST_WAIT_SECONDS) {
                $add('waiting', $waitsSince, $run->started_at);
            }

            $add('working', $run->started_at, $run->finished_at);
            $waitsSince = $run->finished_at;
        }

        if (! $hasEnded && $waitsSince !== null) {
            $add('waiting', $waitsSince, null);
        }

        if (($checksStarted = self::time($repository?->getAttribute('ci_started_at'))) !== null) {
            $add('checks', $checksStarted, self::time($repository?->getAttribute('ci_finished_at')));
        }

        // The row is made when the recording is stored; it is changed when the video is ready.
        if ($walkthrough?->created_at !== null) {
            if ($walkthrough->duration_seconds !== null) {
                $add('recording', $walkthrough->created_at, self::time($walkthrough->getAttribute('updated_at')));
            } elseif ($walkthrough->created_at->gt(now()->subMinutes(self::RECORDING_LIMIT_MINUTES))) {
                $add('recording', $walkthrough->created_at, null);
            }
        }

        /** @var list<BoardSpan> $spans */
        return $spans;
    }

    /**
     * The last event of the main thread before the plan was made, or before the first sub-thread started: the board sits there in the conversation.
     *
     * @param  Collection<int, Thread>  $children
     */
    private static function anchorSequence(Thread $thread, ?ThreadPlan $plan, Collection $children): ?int
    {
        $at = $plan->created_at ?? $children->first()->created_at ?? null;

        if (! $at instanceof CarbonInterface) {
            return null;
        }

        $sequence = ThreadEvent::query()->where('thread_id', $thread->id)->where('created_at', '<=', $at)->max('sequence');

        return $sequence === null ? null : (int) $sequence;
    }

    /**
     * @return array<string, string>
     */
    private static function modelLabels(): array
    {
        try {
            return app(ClaudeModelCatalog::class)->labels();
        } catch (Throwable) {
            return [];
        }
    }
}
