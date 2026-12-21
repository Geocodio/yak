<?php

namespace App\Jobs\Threads;

use App\Models\Thread;
use App\Services\Threads\ThreadTitleWriter;
use App\Support\AttachmentReferences;
use App\Support\TaskContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;

/**
 * Writes a short title for a thread: once when work starts (`start`) and again when its first plan
 * is proposed (`plan`). A typed title never changes, a failed call keeps the first line, and a
 * repeated `start` leaves a generated title alone.
 */
class GenerateThreadTitleJob implements ShouldQueue
{
    use Queueable;

    public const string REASON_START = 'start';

    public const string REASON_PLAN = 'plan';

    public function __construct(public int $threadId, public string $reason = self::REASON_START)
    {
        $this->afterCommit = true;
    }

    /**
     * Queues the title of a thread that just started, unless the title writer is off.
     */
    public static function startFor(int $threadId): void
    {
        if (app(ThreadTitleWriter::class)->isEnabled()) {
            self::dispatch($threadId, self::REASON_START);
        }
    }

    public function handle(ThreadTitleWriter $writer): void
    {
        if (! $writer->isEnabled()) {
            return;
        }

        $thread = Thread::query()->withoutGlobalScopes()->find($this->threadId);
        $rootTask = $thread?->messagesRootTaskOrNull();

        if ($thread === null || $thread->title_source->value === 'typed') {
            return;
        }

        $isPlan = $this->reason === self::REASON_PLAN;
        $prompt = $isPlan ? $this->planPrompt($thread) : $this->requestPrompt((string) $rootTask?->description);

        if ($prompt === null || $prompt === '') {
            return;
        }

        $title = $rootTask === null ? $writer->generate($prompt) : TaskContext::run($rootTask, fn (): ?string => $writer->generate($prompt));

        if ($title !== null) {
            $writer->apply($thread->id, $title, onlyFirstLine: ! $isPlan);
        }
    }

    private function requestPrompt(string $description): string
    {
        return Str::limit(AttachmentReferences::stripFromText($description), 2000, '');
    }

    private function planPrompt(Thread $thread): ?string
    {
        $plan = $thread->plan;

        if ($plan === null) {
            return null;
        }

        return "Plan:\n{$plan->headline}\n\nParts:\n" . $plan->parts()->orderBy('position')->pluck('title')->map(fn (string $title): string => "- {$title}")->implode("\n");
    }
}
