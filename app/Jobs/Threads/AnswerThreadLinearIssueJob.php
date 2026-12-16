<?php

namespace App\Jobs\Threads;

use App\Models\ActionRun;
use App\Models\ThreadLinearIssue;
use App\Services\Linear\LinearIssueCheck;

/**
 * "Move or leave the Linear ticket": answers the check of a ticket Yak held, and brings the ticket current when it may move.
 */
class AnswerThreadLinearIssueJob extends ThreadActionJob
{
    public static function kindFor(int $rowId): string
    {
        return "linear-issue.answer:{$rowId}";
    }

    public function __construct(int $actionRunId, public readonly int $rowId, public readonly bool $moveIt)
    {
        parent::__construct($actionRunId);
    }

    protected function failureMessage(): string
    {
        return 'Yak could not update the Linear ticket. Try again in a moment.';
    }

    protected function perform(ActionRun $run): void
    {
        $row = ThreadLinearIssue::query()->find($this->rowId);

        if ($row !== null && $row->check_state === 'asking') {
            app(LinearIssueCheck::class)->answer($row, $this->moveIt);
        }
    }
}
