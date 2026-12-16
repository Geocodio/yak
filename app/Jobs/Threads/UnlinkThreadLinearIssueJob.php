<?php

namespace App\Jobs\Threads;

use App\Channels\Linear\LinearIssueClient;
use App\Models\ActionRun;
use App\Models\ThreadLinearIssue;
use App\Services\Linear\ThreadLinearIssues;

/**
 * "Unlink Linear ticket": takes the thread link off the ticket in Linear and drops the row.
 */
class UnlinkThreadLinearIssueJob extends ThreadActionJob
{
    public static function kindFor(int $rowId): string
    {
        return "linear-issue.unlink:{$rowId}";
    }

    public function __construct(int $actionRunId, public readonly int $rowId)
    {
        parent::__construct($actionRunId);
    }

    protected function failureMessage(): string
    {
        return 'Yak could not unlink the Linear ticket. Try again in a moment.';
    }

    protected function perform(ActionRun $run): void
    {
        $row = ThreadLinearIssue::query()->find($this->rowId);

        if ($row === null) {
            return;
        }

        if ($row->attachment_id !== null) {
            app(LinearIssueClient::class)->removeAttachment($row->attachment_id);
        }

        app(ThreadLinearIssues::class)->unlink($row);
    }
}
