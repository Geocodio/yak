<?php

use App\Enums\TurnState;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\RepositoryConfigParser;
use App\Services\Threads\ThreadTurns;
use App\YakPromptBuilder;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
});

it('sends the full preview schema to Claude and the short message to the timeline', function (string $intent, string $needle) {
    $thread = Thread::factory()->create();
    YakTask::factory()->create(['thread_id' => $thread->id]);
    $sent = null;
    $this->mock(ThreadTurns::class)->shouldReceive('start')->once()->andReturnUsing(function (...$arguments) use (&$sent) {
        $sent = $arguments;

        return new TaskRun;
    });

    $this->actingAs(User::factory()->create())
        ->post(route('threads.messages.store', $thread), ['message' => 'Please set up the preview', 'intent' => $intent])
        ->assertSessionHas('success');

    expect($sent[1])->toContain('`health_probe_path`', '`cold_start_timeout_seconds`', 'REQUIRED', 'Definition of done', $needle)
        ->and($sent)->toContain('Please set up the preview');
})->with([
    'add' => ['add_preview_manifest', 'has no `.yak/preview.yml`'],
    'fix' => ['fix_preview', 'did not start'],
]);

it('refuses a preview request while a turn runs', function () {
    $thread = Thread::factory()->create();
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => TurnState::Running]);
    $turns = $this->mock(ThreadTurns::class);
    $turns->shouldNotReceive('start');
    $turns->shouldNotReceive('steer');

    $this->actingAs(User::factory()->create())
        ->post(route('threads.messages.store', $thread), ['message' => 'x', 'intent' => 'add_preview_manifest'])
        ->assertSessionHas('error', 'Yak is already working on this thread.');
});

it('lists every key the preview.yml parser knows in the setup prompt, and names the file in the system prompt', function () {
    $prompt = YakPromptBuilder::previewSetupPrompt('missing');

    foreach (RepositoryConfigParser::keyTree('preview.yml') as $key => $children) {
        expect($prompt)->toContain("`{$key}`");
    }

    expect(YakPromptBuilder::systemPrompt(YakTask::factory()->create(), thread: new Thread))->toContain('.yak/preview.yml')->toContain('health_probe_path');
});
