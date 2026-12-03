<?php

use App\Enums\TaskMode;
use App\Models\Artifact;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\User;
use App\Models\YakTask;
use Illuminate\Support\Facades\Storage;

it('shows the research report as a card and a sidebar row that scrolls to the card', function () {
    Storage::fake('artifacts');
    $user = User::factory()->create();
    $thread = Thread::factory()->create(['created_by_user_id' => $user->id]);
    $task = YakTask::factory()->success()->create(['thread_id' => $thread->id, 'mode' => TaskMode::Research]);
    $run = TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $task->id, 'commits' => 0]);
    $html = '<html><body><header><h1>Which HTTP client retries idempotent requests</h1><div class="byline"><span>2026-12-03</span><span>acme/app</span><span>6 min read</span></div></header><div class="bottom-line"><p>Three of the seven clients retry safe methods on their own.</p></div><dl class="figures"><div><dt>Clients</dt><dd>7<small>checked</small></dd></div></dl></body></html>';
    Storage::disk('artifacts')->put("{$task->id}/research.html", $html);
    Artifact::create(['yak_task_id' => $task->id, 'type' => 'research', 'role' => null, 'filename' => 'research.html', 'disk_path' => "{$task->id}/research.html", 'size_bytes' => strlen($html)]);

    ThreadEvent::factory()->create(['thread_id' => $thread->id, 'sequence' => 1, 'type' => 'turn', 'payload' => ['turnId' => $run->id, 'state' => 'running']]);

    foreach (range(2, 40) as $sequence) {
        ThreadEvent::factory()->create(['thread_id' => $thread->id, 'sequence' => $sequence, 'type' => 'entry', 'payload' => ['role' => 'assistant', 'messageId' => "m{$sequence}", 'blocks' => [['type' => 'text', 'text' => "Reply {$sequence}.", 'html' => "<p>Reply {$sequence}.</p>"]]]]);
    }

    $this->actingAs($user);

    $page = visit("/threads/{$thread->public_id}")
        ->assertSeeIn('[data-testid="thread-research-report"]', 'Which HTTP client retries idempotent requests')
        ->assertSeeIn('[data-testid="thread-research-report"]', '7 clients')
        ->assertSeeIn('[data-testid="thread-research-report"]', '6 min read')
        ->assertSeeIn('[data-testid="environment-research-report"]', 'Which HTTP client retries idempotent requests');

    $page->click('[data-testid="environment-research-report-show"]')
        ->assertScript("new Promise((resolve) => {
            const startedAt = Date.now();
            const check = () => {
                const rect = document.querySelector('[data-testid=\"thread-research-report\"]').getBoundingClientRect();

                if (rect.top >= 0 && rect.bottom <= window.innerHeight) {
                    resolve(true);
                } else if (Date.now() - startedAt > 5000) {
                    resolve(false);
                } else {
                    requestAnimationFrame(check);
                }
            };
            check();
        })", true)
        ->assertNoJavaScriptErrors();
});
