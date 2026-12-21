<?php

namespace App\Services\Threads;

use App\Ai\Agents\TaskTitleAgent;
use App\Enums\ThreadTitleSource;
use App\Models\Thread;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The one place that asks the title agent for a thread title and saves it.
 * A title a person typed is never replaced, and a failed call changes nothing.
 */
class ThreadTitleWriter
{
    public const int MAX_LENGTH = 120;

    public function isEnabled(): bool
    {
        return (bool) config('yak.thread_title_writer.enabled', true);
    }

    /**
     * The cleaned title the agent wrote for the prompt, or null when the call failed or came back empty.
     */
    public function generate(string $prompt): ?string
    {
        try {
            $title = trim(rtrim(trim((string) (new TaskTitleAgent)->prompt($prompt), " \t\n\r\"'`"), '.'));
        } catch (\Throwable $exception) {
            Log::channel('yak')->warning('Thread title generation failed', ['error' => $exception->getMessage()]);

            return null;
        }

        return $title === '' ? null : Str::limit($title, self::MAX_LENGTH, '');
    }

    /**
     * Saves a generated title unless the person typed one. `$onlyFirstLine` keeps a title that was already
     * generated, so a repeated start does not rename the thread. A thread that had a name already says in its
     * conversation that Yak renamed it. True when the title changed.
     */
    public function apply(int $threadId, string $title, bool $onlyFirstLine = false): bool
    {
        $before = Thread::query()->withoutGlobalScopes()->find($threadId);
        $query = Thread::query()->withoutGlobalScopes()->whereKey($threadId);
        $onlyFirstLine
            ? $query->where('title_source', ThreadTitleSource::FirstLine)
            : $query->where('title_source', '!=', ThreadTitleSource::Typed);

        $changed = $query->update(['title' => $title, 'title_source' => ThreadTitleSource::Generated]) > 0;

        if ($changed) {
            ThreadPageRevision::bump($threadId);

            if ($before?->title_source === ThreadTitleSource::Generated && $before->title !== $title) {
                app(ThreadActions::class)->recordByYak($before, 'thread.renamed', $title, $before->title);
            }
        }

        return $changed;
    }
}
