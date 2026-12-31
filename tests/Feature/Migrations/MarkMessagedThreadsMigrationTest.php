<?php

use App\Models\PendingSteeringMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\YakTask;
use Illuminate\Support\Str;

it('marks the main threads that have a message of another thread, and no others', function (): void {
    $root = Thread::factory()->create();
    [$child, $waiting, $plain] = [Thread::factory()->child($root)->create(), Thread::factory()->create(), Thread::factory()->create()];

    foreach ([[$child, 'agent'], [$plain, 'thread']] as [$thread, $source]) {
        $run = TaskRun::factory()->create(['yak_task_id' => YakTask::factory()->create(['thread_id' => $thread->id])->id, 'thread_id' => $thread->id]);
        ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'source' => $source]);
    }

    PendingSteeringMessage::query()->create(['uuid' => (string) Str::uuid(), 'mode' => 'queue', 'root_task_id' => YakTask::factory()->create(['thread_id' => $waiting->id])->id, 'source' => 'agent', 'text' => 'Use the deploy job.']);

    $next = Thread::factory()->create(['continued_from_thread_id' => $child->id]);
    $last = Thread::factory()->create(['continued_from_thread_id' => $next->id]);
    $afterPlain = Thread::factory()->create(['continued_from_thread_id' => $plain->id]);

    (require database_path('migrations/2027_02_01_000003_mark_threads_that_got_a_message_of_another_thread.php'))->up();

    expect($root->fresh()->holds_text_of_another_thread)->toBeTrue()
        ->and($waiting->fresh()->holds_text_of_another_thread)->toBeTrue()
        ->and($next->fresh()->holds_text_of_another_thread)->toBeTrue()
        ->and($last->fresh()->holds_text_of_another_thread)->toBeTrue()
        ->and($afterPlain->fresh()->holds_text_of_another_thread)->toBeFalse()
        ->and($plain->fresh()->holds_text_of_another_thread)->toBeFalse();
});
