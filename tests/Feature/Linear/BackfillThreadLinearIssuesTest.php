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

it('backfills open and closed Linear threads, and counts only new rows', function () {
    $open = Thread::factory()->create();
    $closed = Thread::factory()->closed()->create();
    linearTaskOn($open, 'issue-open');
    linearTaskOn($closed, 'issue-closed');

    $this->artisan('yak:backfill-thread-linear-issues')->expectsOutputToContain('Linked 2 Linear tickets.')->assertSuccessful();
    $this->artisan('yak:backfill-thread-linear-issues')->expectsOutputToContain('Linked 0 Linear tickets.')->assertSuccessful();

    $row = ThreadLinearIssue::query()->where('thread_id', $open->id)->sole();

    expect(ThreadLinearIssue::query()->where('thread_id', $closed->id)->count())->toBe(1)
        ->and($row->linear_issue_id)->toBe('issue-open')
        ->and($row->identifier)->toBe('ENG-1')
        ->and($row->title)->toBe('Fix auth')
        ->and($row->origin)->toBe('started_thread')
        ->and($row->agent_session_id)->toBe('session-issue-open');
});
