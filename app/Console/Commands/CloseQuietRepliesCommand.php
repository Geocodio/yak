<?php

namespace App\Console\Commands;

use App\Enums\ThreadStatus;
use App\Jobs\Threads\CloseEndedThreadJob;
use App\Models\Thread;
use App\Services\Threads\ThreadReopener;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Closes merged threads that a reply opened again once they have been quiet for a day. The close job asks the family
 * guard first, so a thread with a new pull request, a running turn or a waiting question stays open.
 */
#[Signature('threads:close-quiet-replies')]
#[Description('Closes merged threads that a reply opened again after a quiet day')]
class CloseQuietRepliesCommand extends Command
{
    public function handle(): int
    {
        Thread::query()->withoutGlobalScopes()
            ->where('status', ThreadStatus::Open)
            ->whereNotNull('reopened_by_reply_at')
            ->where('last_activity_at', '<', now()->subHours(ThreadReopener::REPLY_HOURS))
            ->pluck('id')
            ->each(fn (int $threadId) => CloseEndedThreadJob::dispatch($threadId, false));

        return self::SUCCESS;
    }
}
