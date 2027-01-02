<?php

namespace App\Jobs\Threads;

use App\Channels\Linear\LinearIssueClient;
use App\Exceptions\ThreadActionRefused;
use App\Models\ActionRun;
use App\Models\Thread;
use App\Models\User;
use App\Services\Linear\LinearIssueSync;
use App\Services\Linear\LinearTickets;
use App\Services\Linear\ThreadLinearIssues;

/**
 * "Link Linear ticket": reads the ticket from Linear, links it to the thread family and brings it in step with the work.
 */
class LinkThreadLinearIssueJob extends ThreadActionJob
{
    public const KIND = 'linear-issue.link';

    /**
     * One run per ticket: picking a second ticket while the first is still linking starts its own run.
     */
    public static function kindFor(string $reference): string
    {
        return self::KIND . ':' . strtoupper(trim($reference));
    }

    public function __construct(int $actionRunId, public readonly int $threadId, public readonly int $userId, public readonly string $reference)
    {
        parent::__construct($actionRunId);
    }

    protected function failureMessage(): string
    {
        return 'Yak could not link the Linear ticket. Try again in a moment.';
    }

    protected function perform(ActionRun $run): void
    {
        $thread = Thread::query()->withoutGlobalScopes()->findOrFail($this->threadId);
        $user = User::query()->findOrFail($this->userId);

        $run->heartbeat('Reading the ticket from Linear');
        $lookup = app(LinearIssueClient::class)->lookup($this->reference);

        if ($lookup->outcome === 'failed') {
            throw ThreadActionRefused::because('linear_unreachable', 'Linear could not be reached.');
        }

        $snapshot = $lookup->snapshot;

        if ($snapshot === null || ! app(LinearTickets::class)->canSee($user, $snapshot)) {
            throw ThreadActionRefused::because('linear_issue_not_found', 'Linear has no ticket for that reference.');
        }

        $row = app(ThreadLinearIssues::class)->link($thread, $snapshot, 'linked', $user);
        app(LinearIssueSync::class)->linked($row);

        $run->succeed();
    }
}
