<?php

namespace Database\Seeders\Redesign;

use App\Enums\StackThreadMessageKind;
use App\Enums\TaskStatus;
use App\Enums\ThreadSource;
use App\Enums\TurnMessageState;
use App\Enums\TurnState;
use App\Models\Repository;
use App\Models\StackThreadMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Stacks\StackEvents;
use App\Services\Threads\ThreadEventProjector;
use App\Services\Threads\ThreadEventPublisher;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * The building blocks every demo thread uses: threads with their first request, runs, conversation events and a clock
 * that makes each record carry the moment it happened at, `$start` plus some minutes.
 */
trait BuildsDemoThreads
{
    /**
     * A thread, its first request and its primary repository.
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $taskAttributes
     * @return array{0: Thread, 1: YakTask}
     */
    private function thread(string $title, string $repo, array $attributes, string $description, User $starter, array $taskAttributes = []): array
    {
        $isEmail = ($attributes['source'] ?? null) === ThreadSource::Email;
        $thread = Thread::factory()->create([
            'title' => $title, 'repo' => $repo, 'name' => Str::slug($title) . '-' . Str::lower(Str::random(4)), 'created_by_user_id' => $starter->id, 'claude_account_id' => $this->account->id,
            'last_activity_at' => $this->start, 'model' => 'sonnet', ...$attributes,
        ]);
        $task = YakTask::factory()->success()->create([
            'thread_id' => $thread->id, 'repo' => $repo, 'source' => $isEmail ? 'email' : ($thread->source->value ?? 'dashboard'), 'author_name' => $starter->name, 'started_by_user_id' => $starter->id,
            'description' => $description, 'status' => TaskStatus::Success, 'external_id' => 'DEMO-' . $thread->id, 'external_url' => null, 'pr_url' => null, 'result_summary' => null, ...$taskAttributes,
        ]);

        if ($repo !== Repository::WORKSPACE_SLUG) {
            $thread->repositories()->create(['repo' => $repo, 'role' => 'primary', 'sandbox_path' => '/workspace', 'branch' => 'yak/' . Str::slug($title)]);
        }

        return [$thread, $task];
    }

    private function run_(Thread $thread, YakTask $task, int $startMinute, ?int $endMinute, TurnState $state): TaskRun
    {
        return TaskRun::factory()->create([
            'yak_task_id' => $task->id, 'thread_id' => $thread->id, 'repo' => $thread->repo, 'turn_state' => $state, 'outcome' => $endMinute === null ? null : ($state === TurnState::Failed ? 'error' : 'success'),
            'started_at' => $this->start->addMinutes($startMinute), 'finished_at' => $endMinute === null ? null : $this->start->addMinutes($endMinute),
            // Work without a repository pushes nothing.
            ...($thread->repo === Repository::WORKSPACE_SLUG ? ['commits' => null, 'files_changed' => null, 'lines_added' => null, 'lines_removed' => null] : []),
        ]);
    }

    /**
     * One finished turn that answered the first request of a thread.
     */
    private function answered(Thread $thread, YakTask $task, int $startMinute, int $endMinute, User $author, TurnState $state = TurnState::Completed): void
    {
        $this->prompt($thread, $this->run_($thread, $task, $startMinute, $endMinute, $state), (string) $task->description, $author);
    }

    private function prompt(Thread $thread, TaskRun $run, string $text, User $author): void
    {
        ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'uuid' => (string) Str::uuid(), 'state' => TurnMessageState::Completed, 'text' => $text, 'author_user_id' => $author->id, 'author_name' => $author->name]);
        // The page finds where the work of a run begins by the event of its start.
        foreach (array_unique(['running', $run->turn_state->value]) as $state) {
            $this->publisher()->append($thread->id, 'turn', ['turnId' => $run->id, 'state' => $state]);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $extraBlocks
     * @return array<string, mixed>
     */
    private function assistant(string $text, array $extraBlocks = []): array
    {
        return ['type' => 'assistant', 'message' => ['id' => 'msg_' . Str::random(8), 'content' => [['type' => 'text', 'text' => $text], ...$extraBlocks]]];
    }

    /**
     * Stores the events a runner line becomes, the way the thread driver does.
     *
     * @param  array<string, mixed>  $line
     */
    private function say(Thread $thread, array $line): void
    {
        foreach (app(ThreadEventProjector::class)->project($line) as $event) {
            $this->publisher()->append($thread->id, $event['type'], $event['data']);
        }
    }

    private function work(Thread $thread, int $steps): void
    {
        $tools = [['Read', ['file_path' => 'app/Http/Controllers/InviteController.php']], ['Grep', ['pattern' => 'invite', 'path' => 'resources']], ['Bash', ['command' => 'vendor/bin/pest --filter=Invite']]];

        foreach (range(1, $steps) as $index) {
            [$name, $input] = $tools[$index % count($tools)];
            $id = "toolu_{$thread->id}_{$index}";
            $this->say($thread, ['type' => 'assistant', 'message' => ['id' => "msg_{$index}", 'content' => [['type' => 'tool_use', 'id' => $id, 'name' => $name, 'input' => $input]]]]);
            $this->say($thread, ['type' => 'user', 'message' => ['content' => [['type' => 'tool_result', 'tool_use_id' => $id, 'content' => 'ok']]]]);
        }
    }

    private function message(Thread $from, Thread $to, StackThreadMessageKind $kind, string $text): StackThreadMessage
    {
        $row = StackThreadMessage::query()->create([
            'root_thread_id' => $from->rootThread()->id, 'from_thread_id' => $from->id, 'to_thread_id' => $to->id, 'kind' => $kind, 'text' => $text, 'delivered_at' => now(),
        ]);
        $child = $from->isChild() ? $from : $to;

        // The card of a result is recorded by the publisher that shows it.
        if ($kind !== StackThreadMessageKind::Result) {
            $this->stackEvent($from->rootThread(), $child, $from->is($child) ? 'received' : 'sent', $kind->value, $text, 0);
        }

        return $row;
    }

    /**
     * @param  'sent'|'received'  $direction
     * @param  'brief'|'message'|'question'|'answer'|'result'|'failure'  $kind
     */
    private function stackEvent(Thread $root, Thread $child, string $direction, string $kind, string $text, int $seconds): void
    {
        app(StackEvents::class)->record($root, ['threadId' => $child->public_id, 'name' => $child->name ?? $child->title, 'direction' => $direction, 'kind' => $kind, 'text' => $text, 'at' => now()->toIso8601String(), 'seconds' => $seconds === 0 ? null : $seconds * 6]);
    }

    private function publisher(): ThreadEventPublisher
    {
        return app(ThreadEventPublisher::class);
    }

    private function setClock(int $minutes): void
    {
        $this->setNow($this->start->addMinutes($minutes));
    }

    private function setNow(?CarbonImmutable $moment): void
    {
        Carbon::setTestNow($moment);
        CarbonImmutable::setTestNow($moment);
    }
}
