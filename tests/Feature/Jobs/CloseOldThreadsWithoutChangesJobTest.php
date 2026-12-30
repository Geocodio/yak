<?php

use App\Enums\TaskStatus;
use App\Enums\ThreadSource;
use App\Enums\ThreadStatus;
use App\Enums\TurnState;
use App\Jobs\Threads\CloseOldThreadsWithoutChangesJob;
use App\Models\FlakyTestClaim;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadDiff;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\ThreadList;
use App\Services\Threads\ThreadReopener;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../Support/FinishTurnHelpers.php';

beforeEach(function () {
    $this->travelTo('2026-12-27 18:00');
    Queue::fake();
    $this->sandbox = fakeAfterTurnCollaborators()['sandbox'];
});

/**
 * A job that Yak started and finished before Yak asked every such job for a verdict.
 *
 * @param  array<string, mixed>  $thread
 * @param  array<string, mixed>  $task
 */
function infraOldThread(string $source = 'flaky-test', array $thread = [], array $task = [], int $filesCount = 0, string $reply = 'The tests pass on main.'): Thread
{
    $created = Thread::factory()->create(['owner_user_id' => null, 'created_by_user_id' => null, 'last_activity_at' => '2026-12-22 10:00', 'source' => $source === 'sentry' ? ThreadSource::Sentry : ThreadSource::Dashboard, ...$thread]);
    $request = YakTask::factory()->create(['thread_id' => $created->id, 'source' => $source, 'started_by_user_id' => null, 'status' => TaskStatus::Success, ...$task]);
    $run = TaskRun::factory()->create(['yak_task_id' => $request->id, 'thread_id' => $created->id, 'turn_state' => TurnState::Completed, 'last_result_event' => resultEvent($reply)]);
    ThreadDiff::factory()->create(['thread_id' => $created->id, 'task_run_id' => $run->id, 'files_count' => $filesCount]);

    return $created;
}

function infraCloseOldThreads(): void
{
    app()->call([new CloseOldThreadsWithoutChangesJob, 'handle']);
}

it('closes an old thread that finished without changes', function (string $source, string $reply) {
    $thread = infraOldThread($source, reply: $reply);
    $viewer = User::factory()->create();
    expect(ThreadList::for($viewer, withSidebarExtras: true)['quietErrorCount'])->toBe(1);

    infraCloseOldThreads();

    expect($thread->refresh())->status->toBe(ThreadStatus::Closed)->close_reason->toBe('nothing_to_do')
        ->and(ThreadList::for($viewer, withSidebarExtras: true))->not->toHaveKey('quietErrorCount');
})->with([
    'flaky test' => ['flaky-test', 'The tests pass on main.'],
    'Sentry issue' => ['sentry', 'The error is gone.'],
    'CI failure, already fixed' => ['ci-failure', "Main is green.\n\nCI-FAILURE-OUTCOME: already_fixed"],
]);

it('does not settle the tests of a closed thread, as nobody said that they are fine', function () {
    $thread = infraOldThread();
    $claim = FlakyTestClaim::factory()->create(['yak_task_id' => $thread->tasks()->sole()->id]);

    infraCloseOldThreads();

    expect($thread->refresh()->status)->toBe(ThreadStatus::Closed)
        ->and($claim->refresh()->settled_at)->toBeNull();
});

it('leaves a thread open that is newer, unfinished, of a person or has work in it', function (Closure $make) {
    $thread = $make();

    infraCloseOldThreads();

    expect($thread->refresh()->status)->toBe(ThreadStatus::Open);
})->with([
    'active from the moment Yak gave verdicts' => [fn () => infraOldThread(thread: ['last_activity_at' => '2026-12-23 12:00:00'])],
    'a CI failure that Yak cannot fix' => [fn () => infraOldThread('ci-failure', reply: "A secret is missing.\n\nCI-FAILURE-OUTCOME: cannot_fix")],
    'a CI failure without an outcome' => [fn () => infraOldThread('ci-failure')],
    'changed files' => [fn () => infraOldThread(filesCount: 1)],
    'failed' => [fn () => infraOldThread(task: ['status' => TaskStatus::Failed])],
    'claimed' => [fn () => infraOldThread(thread: ['owner_user_id' => User::factory()->create()->id])],
    'a request of a person' => [fn () => infraOldThread('slack')],
    'an open question' => [fn () => infraOldThread(thread: ['open_questions' => [['id' => 'a', 'questions' => []]]])],
    'an open pull request' => [function () {
        $thread = infraOldThread();
        ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => $thread->repo, 'pull_request_url' => 'https://github.com/acme/widgets/pull/7', 'pull_request_state' => 'open']);

        return $thread;
    }],
]);

it('leaves a thread open that a person opened again', function () {
    $thread = infraOldThread();
    infraCloseOldThreads();
    app(ThreadReopener::class)->reopen($thread->refresh());

    infraCloseOldThreads();

    expect($thread->refresh()->status)->toBe(ThreadStatus::Open);
});

it('closes the other threads when one cannot be closed', function () {
    $broken = infraOldThread();
    $other = infraOldThread();
    $this->sandbox->shouldReceive('destroy')->twice()->andReturnUsing(fn (Thread $thread) => $thread->is($broken) ? throw new RuntimeException('No sandbox server') : null);

    infraCloseOldThreads();

    expect($broken->refresh()->status)->toBe(ThreadStatus::Open)
        ->and($other->refresh()->status)->toBe(ThreadStatus::Closed);
});
