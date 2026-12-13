<?php

use App\Enums\ThreadSource;
use App\Enums\TurnMessageState;
use App\Models\TaskLog;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;

function channelThread(): Thread
{
    $thread = Thread::factory()->create([
        'title' => 'Remove the old importer',
        'source' => ThreadSource::Linear,
        'source_reference' => 'ENG-42',
        'starter_name' => 'Sam Lee',
        'source_url' => 'https://linear.example.test/acme/issue/ENG-42',
        'branch' => 'yak/LINEAR-ENG-42',
    ]);
    $task = YakTask::factory()->success()->create([
        'thread_id' => $thread->id,
        'repo' => $thread->repo,
        'source' => 'linear',
        'external_id' => 'LINEAR-ENG-42',
        'author_name' => 'Sam Lee',
        'description' => 'Delete the importer and the code only it used.',
        'branch_name' => 'yak/LINEAR-ENG-42',
        'pr_url' => 'https://github.com/acme/app/pull/3105',
        'pr_number' => 3105,
        'pr_opened_at' => now(),
    ]);
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => 'completed', 'commits' => 2, 'started_at' => now()->subHour()]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'state' => TurnMessageState::Completed, 'text' => $task->description]);
    TaskLog::create(['yak_task_id' => $task->id, 'level' => 'info', 'message' => 'CI result received', 'metadata' => ['passed' => true], 'created_at' => now()->subMinutes(30)]);

    ThreadEvent::factory()->create(['thread_id' => $thread->id, 'sequence' => 1, 'type' => 'turn', 'payload' => ['turnId' => $run->id, 'state' => 'running']]);
    ThreadEvent::factory()->create(['thread_id' => $thread->id, 'sequence' => 2, 'type' => 'entry', 'payload' => ['role' => 'assistant', 'blocks' => [['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'Bash', 'input' => ['command' => 'git rm app/Importer.php']]]]]);
    ThreadEvent::factory()->create(['thread_id' => $thread->id, 'sequence' => 3, 'type' => 'entry', 'payload' => ['role' => 'tool_result', 'toolUseId' => 'toolu_1', 'isError' => false, 'text' => 'rm app/Importer.php']]);
    ThreadEvent::factory()->create(['thread_id' => $thread->id, 'sequence' => 4, 'type' => 'entry', 'payload' => ['role' => 'assistant', 'blocks' => [['type' => 'text', 'text' => 'I removed the importer.', 'html' => '<p>I removed the importer.</p>']]]]);
    $thread->forceFill(['event_sequence' => 4])->save();

    return $thread;
}

it('shows where a channel thread came from, what its run reached and its full log', function () {
    $this->actingAs(User::factory()->create());
    $thread = channelThread();

    visit("/threads/{$thread->public_id}")
        ->assertSeeIn('[data-testid="thread-source-link"]', 'Linear ENG-42')
        ->assertSeeIn('[data-testid="thread-message-via"]', 'Linear ENG-42')
        ->assertSeeIn('[data-testid="milestone-row"]', 'Pushed yak/LINEAR-ENG-42')
        ->assertSeeIn('[data-testid="milestone-row"]', 'CI passed')
        ->assertSeeIn('[data-testid="milestone-row"]', 'Pull request #3105')
        ->assertSeeIn('[data-testid="thread-composer-hint"]', 'Replies here and in the Linear issue land in this thread.')
        ->click('[data-testid="overview-fold-summary"]')
        ->assertSeeIn('[data-testid="overview-run-details"]', '1 run')
        ->click('[data-testid="run-log-button"]')
        ->assertVisible('[data-testid="transcript-overlay"]')
        ->assertSee('git rm app/Importer.php')
        ->assertNoJavaScriptErrors();
});
