<?php

namespace App\Jobs\Threads;

use App\Channels\Linear\LinearIssueClient;
use App\Models\LinearOauthConnection;
use App\Models\Thread;
use App\Models\ThreadLinearIssue;
use App\Services\Linear\LinearIssueSync;
use App\Services\Linear\ThreadLinearIssues;
use App\Services\Remote\RemoteAudience;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Reads the stale tickets of a thread family from Linear and stores their state and assignee. A ticket Linear no
 * longer knows is unlinked, unless it started the thread. The page reloads only when a row changed.
 */
class RefreshThreadLinearIssuesJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public const STALE_SECONDS = 60;

    public int $tries = 1;

    public int $timeout = 60;

    public int $uniqueFor = self::STALE_SECONDS;

    public function __construct(public readonly int $rootThreadId)
    {
        $this->onQueue('default');
    }

    public function uniqueId(): string
    {
        return (string) $this->rootThreadId;
    }

    public function handle(LinearIssueClient $client, ThreadLinearIssues $issues, LinearIssueSync $sync): void
    {
        if (LinearOauthConnection::active() === null) {
            return;
        }

        $rows = ThreadLinearIssue::query()
            ->where('thread_id', $this->rootThreadId)
            ->where(fn ($stale) => $stale->whereNull('refreshed_at')->orWhere('refreshed_at', '<', now()->subSeconds(self::STALE_SECONDS)))
            ->get();

        $hasChanged = false;

        try {
            foreach ($rows as $row) {
                $lookup = $client->lookup($row->linear_issue_id);
                $snapshot = $lookup->snapshot;

                if ($lookup->outcome === 'gone' && $row->origin !== 'started_thread') {
                    $issues->unlink($row);
                    $hasChanged = true;

                    continue;
                }

                if ($snapshot !== null) {
                    $row->fill([
                        'title' => $snapshot->title,
                        'team_id' => $snapshot->teamId,
                        'state_name' => $snapshot->stateName,
                        'state_type' => $snapshot->stateType,
                        'assignee_name' => $snapshot->assigneeName,
                        'assignee_email' => $snapshot->assigneeEmail,
                    ]);
                    $hasChanged = $hasChanged || $row->isDirty();
                }

                // A ticket Linear could not answer for waits out the stale window like any other, so a page never reloads in a loop.
                $row->update(['refreshed_at' => now()]);
                $sync->retryMissingAttachment($row);
            }
        } catch (Throwable $exception) {
            report($exception);
        } finally {
            if ($hasChanged) {
                RemoteAudience::forThread($this->rootThreadId)->notify();
            }
        }
    }
}
