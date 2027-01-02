<?php

namespace App\Services\Threads;

use App\Enums\TaskStatus;
use App\Enums\TurnState;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Tells every open thread page that something its cards show changed, by
 * publishing the thread state event with a fresh {@see key()}. The event
 * goes out after the surrounding transaction commits, so a page that
 * reloads on it sees the change. A failure is reported, never thrown.
 */
class ThreadShowChanged
{
    public static function publish(?int $threadId): void
    {
        if ($threadId === null) {
            return;
        }

        DB::afterCommit(function () use ($threadId): void {
            try {
                // The main thread shows its sub-threads on the board, in its cards and in its header.
                $parentId = DB::table('threads')->where('id', $threadId)->value('root_thread_id');

                foreach (array_filter([$threadId, $parentId]) as $shownOn) {
                    app(ThreadEventPublisher::class)->appendThreadState((int) $shownOn, withShowKey: true);
                }
            } catch (Throwable $exception) {
                report($exception);
            }
        });
    }

    /**
     * One short string that changes whenever the question, repository, early warning,
     * co-owner, stop or CI checks cards, the slash commands, the list or order of queued messages, the queue's pause, the open access requests, the state of the latest teleport, the page revision that cards with their own data bump or, once
     * the thread has shared work, its latest run change, the same for every viewer. For a main thread it also covers what its page shows of its sub-threads.
     */
    public static function key(int $threadId): string
    {
        $thread = DB::table('threads')->where('id', $threadId)->first(['repo', 'status', 'slash_commands_captured_at', 'queue_paused_reason', 'queue_paused_by_user_id', 'shared_work_started_at', 'page_revision']);
        $head = DB::table('tasks')->where('thread_id', $threadId)->orderByDesc('id')->first(['id', 'status', 'stop_kind', 'stop_summary', 'resume_after_setup_at']);
        $root = DB::table('tasks')->where('thread_id', $threadId)->orderBy('id')->first(['early_warning', 'tagged_co_owner_user_id']);
        $request = DB::table('co_owner_requests')
            ->join('tasks', 'tasks.id', '=', 'co_owner_requests.task_id')
            ->where('tasks.thread_id', $threadId)
            ->orderByDesc('co_owner_requests.id')
            ->first(['co_owner_requests.id', 'co_owner_requests.status', 'co_owner_requests.asked_user_ids']);

        $queued = DB::table('pending_steering_messages')
            ->whereIn('root_task_id', DB::table('tasks')->where('thread_id', $threadId)->select('id'))
            // Two conditions in place of one with an "or": the "or" uses no index and reads every turn message for each row.
            ->whereNotExists(fn ($delivered) => $delivered->from('thread_turn_messages')->whereColumn('thread_turn_messages.pending_steering_message_id', 'pending_steering_messages.id'))
            ->whereNotExists(fn ($delivered) => $delivered->from('thread_turn_messages')->whereColumn('thread_turn_messages.uuid', 'pending_steering_messages.uuid'))
            ->orderBy('id')
            ->get(['id', 'mode', 'text', 'position'])
            ->map(fn (object $message): array => [$message->id, $message->mode, md5((string) $message->text), $message->position])
            ->all();

        $teleport = DB::table('teleports')->where('thread_id', $threadId)->orderByDesc('id')->first(['id', 'state']);

        $sharedFiles = DB::table('artifacts')
            ->leftJoin('artifact_versions', 'artifact_versions.artifact_id', '=', 'artifacts.id')
            ->where('artifacts.role', 'shared')
            ->whereIn('artifacts.yak_task_id', DB::table('tasks')->where('thread_id', $threadId)->select('id'))
            ->selectRaw('max(artifacts.id) as file, max(artifact_versions.id) as version')
            ->first();

        $accessRequestIds = DB::table('thread_access_requests')->where('thread_id', $threadId)->where('status', 'pending')->orderBy('id')->pluck('id')->all();

        $warning = $root?->early_warning === null ? null : (json_decode((string) $root->early_warning, true)['state'] ?? null);

        return substr(md5(json_encode([
            $thread?->repo, $thread?->status, $thread?->slash_commands_captured_at,
            $head?->id, $head?->status, $head?->stop_kind, $head?->stop_summary, $head?->resume_after_setup_at !== null,
            $warning, $root?->tagged_co_owner_user_id,
            $request?->id, $request?->status, $request?->asked_user_ids, $queued,
            $teleport?->id, $teleport?->state,
            $thread?->queue_paused_reason, $thread?->queue_paused_by_user_id,
            $thread?->shared_work_started_at === null ? null : DB::table('task_runs')->where('thread_id', $threadId)->max('id'),
            ThreadCiChecks::fingerprint($threadId),
            $sharedFiles?->file, $sharedFiles?->version, $accessRequestIds, $thread?->page_revision,
            self::isStopAnswered($threadId, $head?->status), self::family($threadId),
        ], JSON_THROW_ON_ERROR)), 0, 12);
    }

    /**
     * A turn that starts after a stop takes the stop card and its Retry button away before the turn really runs.
     */
    private static function isStopAnswered(int $threadId, ?string $headStatus): bool
    {
        return in_array($headStatus, [TaskStatus::Failed->value, TaskStatus::Expired->value, TaskStatus::Cancelled->value], true)
            && DB::table('task_runs')->where('thread_id', $threadId)->whereIn('turn_state', ThreadTurns::ACTIVE_STATES)->exists();
    }

    /**
     * The pull requests of the thread and its sub-threads, and what each sub-thread waits for. The steps of a sub-thread
     * are left out: the board reads them again for a `child` event, and here each new step would load the whole page again.
     *
     * @return array<string, mixed>
     */
    private static function family(int $threadId): array
    {
        $children = DB::table('threads')->where('root_thread_id', $threadId)->orderBy('id')->get(['id', 'status', 'blocked_reason', 'open_questions', 'taken_over_at', 'unpushed_commits_error'])->keyBy('id');
        $ids = $children->keys();
        $facts = ['pullRequests' => DB::table('thread_repositories')->whereIn('thread_id', [$threadId, ...$ids])->whereNotNull('pull_request_number')->orderBy('id')->get(['id', 'pull_request_number', 'pull_request_state', 'pull_request_is_draft', 'ci_status', 'pull_request_mergeable_state', 'conflict_fix_state'])
            ->each(fn (object $row) => $row->pull_request_mergeable_state = $row->pull_request_mergeable_state === 'dirty')];

        if ($ids->isEmpty()) {
            return $facts;
        }

        return [
            ...$facts,
            'children' => $children->values()->map(fn (object $child): array => [$child->id, $child->status, $child->blocked_reason, md5((string) $child->open_questions), $child->taken_over_at, $child->unpushed_commits_error !== null]),
            'tasks' => DB::table('tasks')->whereIn('id', DB::table('tasks')->whereIn('thread_id', $ids)->groupBy('thread_id')->selectRaw('max(id)'))->orderBy('id')->get(['id', 'status', 'clarification_rounds'])
                ->map(fn (object $task): array => [$task->id, $task->status, md5((string) $task->clarification_rounds)]),
            'turns' => DB::table('task_runs')->whereIn('id', DB::table('task_runs')->whereIn('thread_id', $ids)->groupBy('thread_id')->selectRaw('max(id)'))->orderBy('thread_id')->get(['thread_id', 'turn_state'])
                ->map(fn (object $run): array => [$run->thread_id, in_array(TurnState::tryFrom((string) $run->turn_state), ThreadTurns::ACTIVE_STATES, true) ? 'active' : $run->turn_state]),
            'coOwners' => DB::table('co_owner_requests')->join('tasks', 'tasks.id', '=', 'co_owner_requests.task_id')->whereIn('tasks.thread_id', $ids)->orderBy('co_owner_requests.id')->get(['co_owner_requests.id', 'co_owner_requests.status', 'co_owner_requests.asked_user_ids']),
            'choices' => DB::table('thread_decisions')->whereIn('thread_id', $ids)->orderBy('id')->get(['id', 'state']),
            'connections' => DB::table('thread_connection_requests')->whereIn('thread_id', $ids)->orderBy('id')->get(['id', 'state']),
            'secretRequests' => DB::table('thread_secret_requests')->whereIn('thread_id', $ids)->orderBy('id')->get(['id', 'state']),
            'secrets' => DB::table('thread_secrets')->where('root_thread_id', $threadId)->whereNull('ended_at')->orderBy('id')->pluck('id'),
        ];
    }
}
