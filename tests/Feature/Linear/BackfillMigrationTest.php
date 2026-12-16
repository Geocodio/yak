<?php

use App\Models\Thread;
use App\Models\ThreadLinearIssue;
use App\Models\YakTask;
use Illuminate\Support\Facades\Artisan;

it('links the ticket of an open Linear thread once, whether the migration or the command runs', function (): void {
    $thread = Thread::factory()->create();
    YakTask::factory()->create(['thread_id' => $thread->id, 'source' => 'linear', 'linear_agent_session_id' => 'session-a', 'context' => json_encode(['linear_issue_id' => 'issue-a', 'linear_issue_identifier' => 'ENG-1', 'title' => 'A', 'linear_issue_url' => 'https://linear.app/t/issue/ENG-1'])]);

    (require database_path('migrations/2026_12_15_000002_backfill_thread_linear_issues.php'))->up();
    Artisan::call('yak:backfill-thread-linear-issues');
    (require database_path('migrations/2026_12_15_000002_backfill_thread_linear_issues.php'))->up();

    expect(ThreadLinearIssue::query()->where('thread_id', $thread->id)->count())->toBe(1)
        ->and(ThreadLinearIssue::query()->first()->agent_session_id)->toBe('session-a');
});
