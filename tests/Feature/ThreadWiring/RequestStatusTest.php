<?php

use App\Enums\CoOwnerRequestStatus;
use App\Enums\StopKind;
use App\Enums\ThreadSource;
use App\Enums\TurnMessageKind;
use App\Enums\TurnState;
use App\Http\Resources\ThreadRequestData;
use App\Models\CoOwnerRequest;
use App\Models\TaskLog;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\ThreadSession;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\ThreadList;
use App\Services\Threads\ThreadRequestStatus;
use App\Services\Threads\ThreadTasks;
use App\Services\Walkthroughs\WalkthroughTurn;
use Illuminate\Support\Facades\DB;

function wiringTaskOn(Thread $thread, string $state = 'pending', array $attributes = []): YakTask
{
    return YakTask::factory()->{$state}()->create(['thread_id' => $thread->id, 'repo' => $thread->repo, ...$attributes]);
}

/**
 * One thread for each situation, with the status it has.
 *
 * @return array<string, array{0: string, 1: Thread}>
 */
function wiringStatusThreads(): array
{
    $make = function (?string $state = null, array $taskAttributes = [], array $turns = [], array $attributes = []): Thread {
        $thread = Thread::factory()->create($attributes);

        if ($state !== null) {
            wiringTaskOn($thread, $state, $taskAttributes);
        }

        foreach ($turns as $turn) {
            TaskRun::factory()->create(['thread_id' => $thread->id, ...(is_array($turn) ? $turn : ['turn_state' => $turn])]);
        }

        return $thread;
    };

    $threads = [
        'working' => ['working', $make('running')],
        'asks a question' => ['needs_you', $make('awaitingClarification')],
        'failed task' => ['stopped', $make('failed')],
        'done' => ['done', $make('success')],
        'closed' => ['closed', tap(Thread::factory()->closed()->create(), fn (Thread $thread) => wiringTaskOn($thread, 'running'))],
        'no task' => ['done', $make()],
        'no task, turn runs' => ['working', $make(turns: [TurnState::Running])],
        'no repository' => ['needs_you', $make('running', attributes: ['repo' => Thread::UNKNOWN_REPOSITORY])],
        'stopped by a guard' => ['stopped', $make('success', turns: [TurnState::StoppedByGuard])],
        'turn waits on a done task' => ['working', $make('success', turns: [TurnState::WaitingForAccount])],
        'stopped with a kind' => ['stopped', $make('failed', ['stop_kind' => StopKind::YakStopped, 'stop_summary' => 'Yak stopped'])],
        'retrying with a kind' => ['working', $make('pending', ['stop_kind' => StopKind::YakRetrying, 'stop_summary' => 'Refreshing the workspace'])],
        'new turn after a guard' => ['working', $make('success', turns: [TurnState::StoppedByGuard, TurnState::Running])],
        'turn waits after a failure' => ['working', $make('failed', turns: [TurnState::WaitingForSandbox])],
        'later request failed' => ['stopped', $make('success', turns: [TurnState::Failed])],
        'later request ended in error' => ['stopped', $make('success', turns: [['turn_state' => TurnState::Completed, 'last_result_event' => ['is_error' => true]]])],
        'moved' => ['closed', Thread::factory()->closed()->create(['close_reason' => 'moved'])],
        'legacy' => ['closed', Thread::factory()->closed()->create(['is_legacy' => true, 'close_reason' => 'legacy'])],
    ];

    $coOwner = Thread::factory()->create();
    $task = wiringTaskOn($coOwner, 'awaitingCoOwner');
    CoOwnerRequest::factory()->create(['task_id' => $task->id, 'root_task_id' => $task->id, 'status' => CoOwnerRequestStatus::Pending]);
    $threads['waits for a co-owner'] = ['waiting_for_co_owner', $coOwner];

    // Checks that pass after a failure answer it for a sub-thread only.
    foreach (['sub-thread failed, then checks passed' => ['done', $threads['done'][1]->id], 'main thread failed, then checks passed' => ['stopped', null]] as $name => [$key, $parentId]) {
        $thread = $make('failed', ['completed_at' => now()->subHour()], attributes: ['parent_thread_id' => $parentId]);
        ThreadRepository::factory()->create(['thread_id' => $thread->id, 'ci_status' => 'passing', 'ci_finished_at' => now()]);
        $threads[$name] = [$key, $thread];
    }

    $recording = $make('success');
    $run = TaskRun::factory()->create(['thread_id' => $recording->id, 'turn_state' => TurnState::Failed]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'kind' => TurnMessageKind::Prompt, 'source' => WalkthroughTurn::SOURCE, 'intent' => WalkthroughTurn::INTENT]);
    $threads['recording failed'] = ['done', $recording];

    return $threads;
}

it('gives each situation one status, the same from the SQL scope, and marks the same threads failed in the list', function (): void {
    $cases = wiringStatusThreads();
    $viewer = User::factory()->create();
    $failed = [];

    foreach ($cases as $name => [$key, $thread]) {
        expect(ThreadRequestStatus::for($thread)['key'])->toBe($key, $name);

        if ($thread->isOpen()) {
            $hasFailed = ThreadRequestStatus::hasFailed($thread);
            expect(ThreadList::rowFor($viewer, $thread)['isFailed'])->toBe($hasFailed, $name);
            $failed = $hasFailed ? [...$failed, $name] : $failed;
        }
    }

    expect($failed)->toBe(['failed task', 'stopped with a kind', 'later request failed', 'later request ended in error', 'main thread failed, then checks passed'])
        ->and(ThreadRequestStatus::for($cases['working'][1]))->toBe(['key' => 'working', 'label' => 'Working', 'tone' => 'info']);

    $scoped = fn (array $keys): array => ThreadRequestStatus::scope(Thread::query()->withoutGlobalScopes(), $keys)->pluck('id')->sort()->values()->all();
    $expected = fn (array $keys): array => collect($cases)->filter(fn (array $case): bool => in_array($case[0], $keys, true))->map(fn (array $case): int => $case[1]->id)->sort()->values()->all();

    foreach (['working', 'needs_you', 'stopped', 'done', 'closed', 'waiting_for_co_owner'] as $key) {
        expect($scoped([$key]))->toBe($expected([$key]), $key);
    }

    expect($scoped(['working', 'done']))->toBe($expected(['working', 'done']))
        ->and($scoped([]))->toHaveCount(count($cases))
        ->and($scoped(['bogus']))->toHaveCount(count($cases));
});

it('names the source and people of a request and shows steps only for unfinished work', function (): void {
    $done = Thread::factory()->create(['source' => ThreadSource::Dashboard, 'starter_name' => 'Ada']);
    wiringTaskOn($done, 'success', ['responsible_name' => 'Grace']);
    $data = ThreadRequestData::for($done, User::factory()->create());

    expect($data['request']['source']['key'])->toBe('dashboard')
        ->and($data['request']['starter']['name'])->toBe('Ada')
        ->and($data['request']['responsibleName'])->toBe('Grace')
        ->and($data['request']['status']['key'])->toBe('done')
        ->and($data['progress'])->toBeNull();

    $stopped = Thread::factory()->create();
    wiringTaskOn($stopped, 'failed');
    $steps = ThreadRequestData::for($stopped, null)['progress']['steps'];

    expect($steps[0])->toMatchArray(['key' => 'received', 'label' => 'Received', 'state' => 'done'])
        ->and(array_column($steps, 'state'))->toContain('upcoming');

    $running = Thread::factory()->create();
    wiringTaskOn($running, 'running');

    expect(collect(ThreadRequestData::for($running, null)['progress']['steps'])->firstWhere('state', 'current')['key'])->toBe('working')
        ->and(ThreadRequestData::for(Thread::factory()->create(), null)['progress'])->toBeNull();

    $red = Thread::factory()->create();
    $task = wiringTaskOn($red, 'failed', ['branch_name' => 'yak/x']);
    TaskLog::create(['yak_task_id' => $task->id, 'level' => 'info', 'message' => 'CI result received', 'metadata' => ['passed' => false], 'created_at' => now()]);
    $steps = collect(ThreadRequestData::for($red, null)['progress']['steps'])->keyBy('label');

    expect($steps['CI failed']['state'])->toBe('failed')->and($steps['Pushed']['state'])->toBe('current');
});

it('sums the run details of a thread and cuts the error log of a failed latest run', function (): void {
    $thread = Thread::factory()->create();
    $task = wiringTaskOn($thread, 'failed', ['attempts' => 2, 'error_log' => str_repeat('x', 20_000)]);
    $run = ['yak_task_id' => $task->id, 'thread_id' => $thread->id];
    TaskRun::factory()->create([...$run, 'cost_usd' => 1.25, 'num_turns' => 10, 'total_ms' => 60_000, 'started_at' => '2026-01-01 10:00:00', 'finished_at' => '2026-01-01 10:01:00']);
    TaskRun::factory()->failed()->create([...$run, 'cost_usd' => 0.75, 'num_turns' => 5, 'total_ms' => 30_000, 'error_message' => 'boom', 'started_at' => '2026-01-01 11:00:00', 'finished_at' => '2026-01-01 11:00:30']);
    ThreadSession::factory()->create(['thread_id' => $thread->id, 'session_id' => 'sess-1']);

    $details = ThreadRequestData::for($thread, null)['runDetails'];

    expect($details)->toMatchArray([
        'runCount' => 2, 'stepCount' => 15, 'attempts' => '2 of 2', 'durationSeconds' => 90, 'costUsd' => 2.0,
        'apiSpendUsd' => 0.0, 'sessionId' => 'sess-1', 'errorLogTruncated' => true,
        'startedAt' => '2026-01-01T10:00:00+00:00', 'completedAt' => '2026-01-01T11:00:30+00:00',
    ])->and(strlen($details['errorLog']))->toBe(16384);

    TaskRun::factory()->create($run);
    $details = ThreadRequestData::for($thread, null)['runDetails'];

    expect($details['errorLog'])->toBeNull()->and($details['errorLogTruncated'])->toBeFalse();
});

it('answers for a moved thread without a task and for a legacy thread', function (): void {
    $moved = Thread::factory()->closed()->create(['close_reason' => 'moved', 'source' => ThreadSource::Slack]);
    TaskRun::factory()->create(['thread_id' => $moved->id, 'cost_usd' => 0.5]);
    $data = ThreadRequestData::for($moved, null);

    expect(ThreadTasks::head($moved))->toBeNull()
        ->and($data['request']['source']['key'])->toBe('slack')
        ->and($data['request']['status']['key'])->toBe('closed')
        ->and($data['progress'])->toBeNull()
        ->and($data['runDetails']['runCount'])->toBe(1);

    $root = YakTask::factory()->success()->create(['thread_id' => null, 'responsible_name' => 'Grace']);
    $legacy = Thread::factory()->closed()->create(['is_legacy' => true, 'close_reason' => 'legacy', 'legacy_root_task_id' => $root->id]);

    expect(ThreadTasks::request($legacy)?->id)->toBe($root->id)
        ->and(ThreadRequestData::for($legacy, null)['request']['responsibleName'])->toBe('Grace');
});

it('reads the request data with the same small number of queries however many runs there are', function (): void {
    $thread = Thread::factory()->create();
    $head = wiringTaskOn($thread, 'running', ['parent_task_id' => wiringTaskOn($thread, 'success')->id]);
    $count = function () use ($thread, $head): int {
        TaskRun::factory()->count(3)->create(['yak_task_id' => $head->id, 'thread_id' => $thread->id]);
        $fresh = $thread->fresh();
        DB::flushQueryLog();
        DB::enableQueryLog();
        ThreadRequestData::for($fresh, null);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    $few = $count();

    expect($count())->toBe($few)->and($few)->toBeLessThanOrEqual(14);
});
