<?php

use App\Enums\CoOwnerRequestStatus;
use App\Http\Resources\ThreadMilestonesData;
use App\Jobs\ProcessCIResultJob;
use App\Models\Artifact;
use App\Models\CoOwnerRequest;
use App\Models\TaskLog;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\ThreadTurnMessage;
use App\Models\YakTask;
use Illuminate\Support\Facades\DB;

/**
 * @param  array<string, mixed>  $attributes
 */
function threadRuntimeMilestoneTurn(Thread $thread, YakTask $task, int $startSequence, array $attributes = []): TaskRun
{
    $run = TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $task->id, 'commits' => 0, ...$attributes]);
    ThreadEvent::factory()->create(['thread_id' => $thread->id, 'sequence' => $startSequence, 'type' => 'turn', 'payload' => ['turnId' => $run->id, 'state' => 'running']]);

    return $run;
}

function threadRuntimeEventsAt(Thread $thread, int ...$sequences): void
{
    foreach ($sequences as $sequence) {
        ThreadEvent::factory()->create(['thread_id' => $thread->id, 'sequence' => $sequence]);
    }
}

it('lists a push, a failed CI run and a held pull request on the run that did them', function (): void {
    expect(ThreadMilestonesData::for(Thread::factory()->create()))->toBe([]);

    $thread = Thread::factory()->create();
    $task = YakTask::factory()->running()->create(['thread_id' => $thread->id, 'branch_name' => 'yak/fix-it']);
    TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $task->id, 'commits' => 3]);
    expect(ThreadMilestonesData::for($thread->fresh()))->toBe([], 'a run without events has no place for a milestone');
    TaskRun::query()->delete();

    $first = threadRuntimeMilestoneTurn($thread, $task, 1, ['commits' => 2, 'started_at' => now()->subHour()]);
    threadRuntimeEventsAt($thread, 2);
    $second = threadRuntimeMilestoneTurn($thread, $task, 3, ['started_at' => now()->subMinutes(30)]);
    threadRuntimeEventsAt($thread, 4);
    TaskLog::create(['yak_task_id' => $task->id, 'level' => 'info', 'message' => ProcessCIResultJob::RESULT_LOG_MESSAGE, 'metadata' => ['passed' => false], 'created_at' => now()->subMinutes(50)]);
    CoOwnerRequest::factory()->create(['task_id' => $task->id, 'root_task_id' => $task->id, 'status' => CoOwnerRequestStatus::Pending]);

    $milestones = collect(ThreadMilestonesData::for($thread->fresh()));
    $ofFirst = $milestones->where('runId', (string) $first->id);

    expect($ofFirst->pluck('key')->all())->toBe(['pushed', 'ci_failed'])
        ->and($ofFirst->pluck('afterSequence')->all())->toBe([2, 2])
        ->and($milestones->firstWhere('key', 'pushed')['label'])->toBe('Pushed yak/fix-it')
        ->and($milestones->firstWhere('key', 'ci_failed')['tone'])->toBe('bad')
        ->and($milestones->where('runId', (string) $second->id)->pluck('key')->all())->toBe(['pull_request_held'])
        ->and($milestones->firstWhere('key', 'pull_request_held')['afterSequence'])->toBe(4);
});

it('lists an opened pull request, a walkthrough and a research report on the run that made them', function (): void {
    $thread = Thread::factory()->create();
    $task = YakTask::factory()->success()->create(['thread_id' => $thread->id, 'mode' => 'research', 'pr_url' => 'https://github.com/acme/widgets/pull/7', 'pr_number' => 7, 'pr_opened_at' => now()->subMinutes(45)]);
    $writer = threadRuntimeMilestoneTurn($thread, $task, 1, ['started_at' => now()->subHour()]);
    threadRuntimeEventsAt($thread, 2);
    Artifact::factory()->create(['yak_task_id' => $task->id, 'role' => 'cut', 'type' => 'video', 'created_at' => now()->subMinutes(50)]);
    Artifact::factory()->create(['yak_task_id' => $task->id, 'type' => 'research', 'filename' => 'report.md', 'created_at' => now()->subMinutes(50)]);
    threadRuntimeMilestoneTurn($thread, $task, 3, ['started_at' => now()->subMinutes(10)]);
    threadRuntimeEventsAt($thread, 4);

    $byKey = collect(ThreadMilestonesData::for($thread))->keyBy('key');

    expect($byKey->keys()->all())->toBe(['pull_request_opened', 'walkthrough_ready', 'research_report'])
        ->and($byKey['pull_request_opened']['label'])->toBe('Pull request #7')
        ->and($byKey['pull_request_opened']['url'])->toBe('https://github.com/acme/widgets/pull/7')
        ->and($byKey['walkthrough_ready']['tone'])->toBe('neutral')
        ->and($byKey['walkthrough_ready']['runId'])->toBe((string) $writer->id)
        ->and($byKey['research_report']['url'])->toContain('/viewer/report.md')
        ->and($byKey['research_report']['runId'])->toBe((string) $writer->id)
        ->and($byKey['research_report']['afterSequence'])->toBe(2);
});

it('hangs the milestones of a legacy thread on its tasks', function (): void {
    $task = YakTask::factory()->success()->create(['branch_name' => 'yak/old', 'pr_url' => 'https://github.com/acme/widgets/pull/2', 'pr_number' => 2, 'pr_opened_at' => now()]);
    $thread = Thread::factory()->create(['is_legacy' => true, 'legacy_root_task_id' => $task->id]);

    $milestones = collect(ThreadMilestonesData::for($thread));

    expect($milestones->pluck('key')->all())->toBe(['pushed', 'pull_request_opened'])
        ->and($milestones->pluck('runId')->unique()->all())->toBe([$task->public_id])
        ->and($milestones[0]['afterSequence'])->toBe(0);
});

it('ends a run before the message or turn that starts the next one, and the last run at the newest event', function (): void {
    $thread = Thread::factory()->create();
    $task = YakTask::factory()->running()->create(['thread_id' => $thread->id]);
    $first = threadRuntimeMilestoneTurn($thread, $task, 1, ['commits' => 1, 'started_at' => now()->subHours(3)]);
    threadRuntimeEventsAt($thread, 2);
    $second = TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $task->id, 'commits' => 1, 'started_at' => now()->subHours(2)]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $second->id, 'uuid' => '00000000-0000-4000-8000-000000000005']);
    ThreadEvent::factory()->create(['thread_id' => $thread->id, 'sequence' => 3, 'type' => 'message.state', 'payload' => ['uuid' => '00000000-0000-4000-8000-000000000005', 'state' => 'started']]);
    ThreadEvent::factory()->create(['thread_id' => $thread->id, 'sequence' => 4, 'type' => 'turn', 'payload' => ['turnId' => $second->id, 'state' => 'running']]);
    threadRuntimeEventsAt($thread, 5);
    $third = threadRuntimeMilestoneTurn($thread, $task, 8, ['commits' => 1, 'started_at' => now()->subHour(), 'finished_at' => null]);
    threadRuntimeEventsAt($thread, 9, 10);

    $afterSequences = collect(ThreadMilestonesData::for($thread))->pluck('afterSequence', 'runId')->all();

    expect($afterSequences)->toBe([(string) $first->id => 2, (string) $second->id => 7, (string) $third->id => 10]);
});

it('loads milestones in a number of queries that does not grow with the tasks', function (): void {
    $countQueries = function (int $taskCount): int {
        $thread = Thread::factory()->create();
        $sequence = 0;

        foreach (range(1, $taskCount) as $number) {
            $task = YakTask::factory()->success()->create(['thread_id' => $thread->id, 'branch_name' => "yak/b{$number}", 'pr_url' => "https://github.com/acme/widgets/pull/{$number}", 'pr_number' => $number, 'pr_opened_at' => now()]);
            threadRuntimeMilestoneTurn($thread, $task, ++$sequence, ['commits' => 1, 'started_at' => now()->subHours(10 - $number)]);
            threadRuntimeEventsAt($thread, ++$sequence);
            TaskLog::create(['yak_task_id' => $task->id, 'level' => 'info', 'message' => ProcessCIResultJob::RESULT_LOG_MESSAGE, 'metadata' => ['passed' => true], 'created_at' => now()]);
            Artifact::factory()->create(['yak_task_id' => $task->id, 'role' => 'cut', 'type' => 'video']);
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        $milestones = ThreadMilestonesData::for($thread);
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        expect($milestones)->not->toBeEmpty();

        return $count;
    };

    expect($countQueries(4))->toBe($countQueries(2));
});
