<?php

use App\Models\Thread;
use App\Models\ThreadLinearIssue;
use App\Models\YakTask;

function linearTaskOn(Thread $thread, string $issueId): void
{
    YakTask::factory()->create([
        'thread_id' => $thread->id,
        'source' => 'linear',
        'linear_agent_session_id' => "session-{$issueId}",
        'context' => json_encode([
            'title' => 'Fix auth',
            'linear_issue_id' => $issueId,
            'linear_issue_identifier' => 'ENG-1',
            'linear_issue_url' => 'https://linear.app/team/issue/ENG-1',
        ]),
    ]);
}

it('backfills open Linear threads and skips closed ones', function () {
    $open = Thread::factory()->create();
    $closed = Thread::factory()->closed()->create();
    linearTaskOn($open, 'issue-open');
    linearTaskOn($closed, 'issue-closed');

    $this->artisan('yak:backfill-thread-linear-issues')->assertSuccessful();
    $this->artisan('yak:backfill-thread-linear-issues')->assertSuccessful();

    $row = ThreadLinearIssue::query()->sole();

    expect($row->thread_id)->toBe($open->id)
        ->and($row->linear_issue_id)->toBe('issue-open')
        ->and($row->identifier)->toBe('ENG-1')
        ->and($row->title)->toBe('Fix auth')
        ->and($row->origin)->toBe('started_thread')
        ->and($row->agent_session_id)->toBe('session-issue-open');
});
