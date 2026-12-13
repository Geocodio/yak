<?php

use App\Enums\TaskStatus;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\User;
use App\Models\YakTask;

/**
 * A thread whose runs each have the given steps. A step is a Bash call with a result: [command, output, isError],
 * or [command, null] for a call that has no result yet. Step entries take the sequences after the run's turn event.
 *
 * @param  list<list<array{0: string, 1: ?string, 2?: bool}>>  $runs
 * @return array{0: Thread, 1: list<TaskRun>, 2: list<list<int>>}
 */
function fullLogThread(array $runs, string $status = 'success'): array
{
    $thread = Thread::factory()->create(['created_by_user_id' => auth()->id(), 'owner_user_id' => auth()->id()]);
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => $thread->repo, 'status' => TaskStatus::from($status), 'pr_url' => null, 'started_at' => now()]);
    $sequence = 1;
    $models = [];
    $ids = [];

    foreach ($runs as $runIndex => $steps) {
        $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => 'completed', 'started_at' => now()->subHours(3 - $runIndex), 'num_turns' => count($steps), 'total_ms' => 14 * 60_000]);
        ThreadEvent::factory()->create(['thread_id' => $thread->id, 'sequence' => $sequence++, 'type' => 'turn', 'payload' => ['turnId' => $run->id, 'state' => 'running']]);
        $models[] = $run;
        $ids[$runIndex] = [];

        foreach ($steps as $stepIndex => $step) {
            $callId = "toolu_{$runIndex}_{$stepIndex}";
            $ids[$runIndex][] = $sequence;
            ThreadEvent::factory()->create(['thread_id' => $thread->id, 'sequence' => $sequence++, 'type' => 'entry', 'payload' => ['role' => 'assistant', 'blocks' => [['type' => 'tool_use', 'id' => $callId, 'name' => 'Bash', 'input' => ['command' => $step[0]]]]]]);

            if ($step[1] !== null) {
                ThreadEvent::factory()->create(['thread_id' => $thread->id, 'sequence' => $sequence++, 'type' => 'entry', 'payload' => ['role' => 'tool_result', 'toolUseId' => $callId, 'isError' => $step[2] ?? false, 'text' => $step[1]]]);
            }
        }
    }

    $thread->forceFill(['event_sequence' => $sequence - 1])->save();

    return [$thread, $models, $ids];
}

const FULL_LOG = '[data-testid="transcript-overlay"]:visible';

beforeEach(function () {
    $this->actingAs(User::factory()->create());
});

it('searches a run, opens a step of the result, and opens the copied link of that step again', function () {
    $steps = array_map(fn (int $number): array => ["echo step-{$number}", (string) $number], range(1, 120));
    $steps[104] = ['echo late', 'needle in the late output'];
    [$thread, , $ids] = fullLogThread([$steps]);

    $page = visit(route('threads.show', $thread));
    $page->click('[data-testid="run-log-button"]')
        ->assertVisible(FULL_LOG)
        ->assertPresent('[data-testid="transcript-load-more"]')
        ->fill('[data-testid="transcript-search"]', 'needle')
        ->assertSeeIn('[data-testid="transcript-search-count"]', '1 step matches')
        ->assertMissing('[data-testid="transcript-load-more"]')
        ->assertSee('echo late')
        ->click('[data-testid="transcript-entry-' . $ids[0][104] . '"]')
        ->assertSeeIn('[data-testid="transcript-step"]', 'Step 105');
    $page->script('window.__copied = null; Object.defineProperty(navigator, "clipboard", { value: { writeText: (text) => { window.__copied = text; return Promise.resolve(); } }, configurable: true });');
    $page->click('[data-testid="copy-step-link"]')->assertSeeIn('[data-testid="copy-step-link"]', 'Link copied');

    $copied = $page->script('window.__copied');
    expect($copied)->toBe(route('threads.show', ['thread' => $thread, 'log' => $ids[0][104]]));

    visit($copied)->assertVisible(FULL_LOG)->assertSee('echo late')->assertSeeIn('[data-testid="transcript-step"]', 'Step 105')->assertNoJavaScriptErrors();
});
