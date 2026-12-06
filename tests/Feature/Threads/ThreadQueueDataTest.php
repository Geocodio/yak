<?php

use App\Enums\QueuePauseReason;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadLockHolder;
use App\Enums\TurnMessageKind;
use App\Enums\TurnMessageState;
use App\Enums\TurnState;
use App\Http\Resources\ThreadMessagesData;
use App\Http\Resources\ThreadQueueData;
use App\Http\Resources\ThreadQueuedMessagesData;
use App\Models\PendingSteeringMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadAgent;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\QueuedMessageRunner;
use App\Services\Threads\ThreadParticipants;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Facades\DB;
use Mockery\MockInterface;

require_once __DIR__ . '/../../Support/ThreadTurnHelpers.php';
require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';

/**
 * A running turn that Jonas asked for, with a request from each given person queued behind it through the
 * composer's own queueing call. The thread has shared work once two people took part.
 *
 * @param  list<User>  $queuers  one request each, in order
 * @return array{0: Thread, 1: TaskRun, 2: User, 3: list<PendingSteeringMessage>, 4: array<string, MockInterface>}
 */
function threadWorkingForJonas(array $queuers = [], ?User $accountOwner = null): array
{
    $fakes = fakeTurnCollaborators();
    [$thread, $run] = runningTurnFor();
    $thread->forceFill(['runner_model' => 'sonnet', 'model' => 'sonnet'])->save();
    $thread->claudeAccount->forceFill(['owner_user_id' => $accountOwner?->id])->save();
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    $run->forceFill(['yak_task_id' => $task->id])->save();
    $jonas = User::factory()->create(['name' => 'Jonas Lund']);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'kind' => TurnMessageKind::Prompt, 'state' => TurnMessageState::Started, 'text' => 'Fix the footer', 'author_user_id' => $jonas->id, 'author_name' => 'Jonas Lund', 'source' => 'thread']);
    app(ThreadParticipants::class)->record($thread, $jonas);
    $requests = [];

    foreach ($queuers as $index => $user) {
        $requests[] = app(ThreadTurns::class)->steer($thread, "Request number {$index}", $user, null, null, 'thread', null, true);
    }

    return [$thread->refresh(), $run, $jonas, $requests, $fakes];
}

/**
 * @return array{0: int, 1: array<string, mixed>|null, 2: list<array<string, mixed>>}
 */
function buildQueue(Thread $thread, User $viewer): array
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $queued = ThreadQueuedMessagesData::for($thread, $viewer);
    $queue = ThreadQueueData::for($thread, $viewer, $queued);
    $count = count(DB::getQueryLog());
    DB::disableQueryLog();

    return [$count, $queue, $queued];
}

it('builds a null queue with no query when nothing waits', function () {
    [$thread, , $jonas] = threadWorkingForJonas();

    DB::flushQueryLog();
    DB::enableQueryLog();
    $queue = ThreadQueueData::for($thread, $jonas, []);
    $steerOnly = ThreadQueueData::for($thread, $jonas, [['mode' => 'steer']]);
    $count = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($queue)->toBeNull()->and($steerOnly)->toBeNull()->and($count)->toBe(0);
});

it('builds the queue in a fixed number of queries however many requests and people wait', function () {
    $count = function (int $requests, int $people): int {
        $queuers = [];

        foreach (range(1, $people) as $number) {
            $queuers[] = User::factory()->create(['name' => "Person {$number}"]);
        }

        $requesters = array_map(fn (int $index): User => $queuers[$index % $people], range(0, $requests - 1));
        [$thread, , $jonas] = threadWorkingForJonas($requesters);

        return buildQueue($thread, $jonas)[0];
    };

    expect($count(8, 4))->toBe($count(1, 1));
});

it('names who Claude works for and whether agents still run', function () {
    $priya = User::factory()->create(['name' => 'Priya Nair']);
    [$thread, , $jonas] = threadWorkingForJonas([$priya]);

    [, $queue, $queued] = buildQueue($thread, $priya);

    expect($queue['state'])->toBe('working')
        ->and($queue['workingFor']['person']['name'])->toBe('Jonas Lund')
        ->and($queue['workingFor']['text'])->toBe('Fix the footer')
        ->and($queue['hasAgentsRunning'])->toBeFalse()
        ->and($queue['pause'])->toBeNull()
        ->and($queued[0]['author']['name'])->toBe('Priya Nair')
        ->and($queued[0]['position'])->toBe(1);

    config(['yak.agents.enabled' => true]);
    ThreadAgent::factory()->create(['thread_id' => $thread->id, 'status' => 'running']);

    expect(buildQueue($thread, $priya)[1]['hasAgentsRunning'])->toBe(ThreadAgent::hasRunning($thread->id));
});

it('numbers the requests in queue order and puts steers first', function () {
    $priya = User::factory()->create(['name' => 'Priya Nair']);
    $sam = User::factory()->create(['name' => 'Sam Example']);
    [$thread, , , $requests] = threadWorkingForJonas([$priya, $sam]);
    $requests[1]->forceFill(['position' => 1])->saveQuietly();
    $requests[0]->forceFill(['position' => 2])->saveQuietly();

    $queued = ThreadQueuedMessagesData::for($thread, $priya);

    expect(array_column($queued, 'id'))->toBe([$requests[1]->id, $requests[0]->id])
        ->and(array_column($queued, 'position'))->toBe([1, 2]);
});

it('shows the account line once, until a teammate\'s request has run', function () {
    $owner = User::factory()->create(['name' => 'Elena Costa']);
    $priya = User::factory()->create(['name' => 'Priya Nair']);
    [$thread, $run] = threadWorkingForJonas([$priya], $owner);

    expect(buildQueue($thread, $priya)[1]['accountNote'])->toBe("Runs on Elena's Claude account. Requests from everyone use it.")
        ->and(buildQueue($thread, $owner)[1]['accountNote'])->toBe('Runs on your Claude account. Requests from everyone use it.');

    $run->forceFill(['driver_user_id' => $priya->id])->save();

    expect(buildQueue($thread, $priya)[1]['accountNote'])->toBeNull();
});

it('names a shared account when it has no owner', function () {
    $priya = User::factory()->create(['name' => 'Priya Nair']);
    [$thread] = threadWorkingForJonas([$priya]);

    expect(buildQueue($thread, $priya)[1]['accountNote'])->toBe('Runs on a shared Claude account.');
});

it('gives a person alone no names, no Working row and no account line', function () {
    fakeTurnCollaborators();
    [$thread, $run] = runningTurnFor();
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    $run->forceFill(['yak_task_id' => $task->id])->save();
    $jonas = User::factory()->create(['name' => 'Jonas Lund']);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'kind' => TurnMessageKind::Prompt, 'state' => TurnMessageState::Started, 'text' => 'Fix the footer', 'author_user_id' => $jonas->id, 'author_name' => 'Jonas Lund', 'source' => 'thread']);
    app(ThreadTurns::class)->steer($thread, 'After that, the header', $jonas, null, null, 'thread', null, true);

    [, $queue, $queued] = buildQueue($thread->refresh(), $jonas);

    expect($queue['state'])->toBe('working')
        ->and($queue['workingFor']['person'])->toBeNull()
        ->and($queue['accountNote'])->toBeNull()
        ->and($queued[0]['author'])->toBeNull();
});

it('labels each pause reason', function (Closure $pause, string $reason, string $label, bool $canResume, bool $hasPerson) {
    $priya = User::factory()->create(['name' => 'Priya Nair']);
    [$thread, $run] = threadWorkingForJonas([$priya]);
    $run->forceFill(['turn_state' => TurnState::Completed, 'finished_at' => now()])->save();
    $thread->forceFill(['lock_holder' => ThreadLockHolder::None, 'lock_turn_id' => null])->save();
    $pause($thread, $priya);

    $queue = buildQueue($thread->refresh(), $priya)[1];

    expect($queue['state'])->toBe('paused')
        ->and($queue['pause']['reason'])->toBe($reason)
        ->and($queue['pause']['label'])->toBe($label)
        ->and($queue['pause']['canResume'])->toBe($canResume)
        ->and($queue['pause']['by'] !== null)->toBe($hasPerson);
})->with([
    'stopped by a person' => [fn (Thread $thread, User $by) => $thread->forceFill(['queue_paused_reason' => QueuePauseReason::Stopped, 'queue_paused_by_user_id' => $by->id, 'queue_paused_at' => now()])->save(), 'stopped', 'Paused by Priya', true, true],
    'stopped without a person' => [fn (Thread $thread) => $thread->forceFill(['queue_paused_reason' => QueuePauseReason::Stopped, 'queue_paused_at' => now()])->save(), 'stopped', 'Paused', true, false],
    'failed' => [fn (Thread $thread) => $thread->forceFill(['queue_paused_reason' => QueuePauseReason::Failed, 'queue_paused_at' => now()])->save(), 'failed', 'Paused: the last turn failed', true, false],
    'usage limit' => [fn (Thread $thread) => $thread->forceFill(['blocked_reason' => ThreadBlockReason::UsageLimit, 'blocked_at' => now()])->save(), 'blocked', 'Paused: usage limit', false, false],
    'account invalid' => [fn (Thread $thread) => $thread->forceFill(['blocked_reason' => ThreadBlockReason::AccountInvalid, 'blocked_at' => now()])->save(), 'blocked', 'Paused: the Claude account needs attention', false, false],
    'waiting for a sandbox' => [fn (Thread $thread) => $thread->forceFill(['blocked_reason' => ThreadBlockReason::WaitingForSandbox, 'blocked_at' => now()])->save(), 'blocked', 'Paused: waiting for a sandbox', false, false],
    'waiting for an account slot' => [fn (Thread $thread) => $thread->forceFill(['blocked_reason' => ThreadBlockReason::WaitingForAccount, 'blocked_at' => now()])->save(), 'blocked', 'Paused: waiting for an account slot', false, false],
    'repository not ready' => [fn (Thread $thread) => $thread->forceFill(['blocked_reason' => ThreadBlockReason::WaitingForRepository, 'blocked_at' => now()])->save(), 'blocked', 'Paused: the repository is not ready', false, false],
    'credential exposure' => [fn (Thread $thread) => $thread->forceFill(['blocked_reason' => ThreadBlockReason::CredentialExposure, 'blocked_at' => now()])->save(), 'blocked', 'Paused: blocked', false, false],
]);

it('stores no pause for a stop in a thread with one person, offers Resume and Resume starts the request', function () {
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'turn', 'setModel', 'setEffort', 'interrupt');
    [$thread, $task] = threadWithTask();
    $jonas = User::factory()->create(['name' => 'Jonas Lund']);
    app(ThreadTurns::class)->start($task, 'Fix the footer', $jonas, null);
    app(ThreadTurns::class)->steer($thread, 'After that, the header', $jonas, null, null, 'thread', null, true);

    $this->actingAs($jonas)->post(route('threads.stop', $thread))->assertRedirect();
    $queue = buildQueue($thread->refresh(), $jonas)[1];

    expect($thread->queue_paused_reason)->toBeNull()
        ->and($thread->queue_paused_by_user_id)->toBeNull()
        ->and($queue['state'])->toBe('waiting')
        ->and($queue['pause'])->toBeNull()
        ->and($queue['canResume'])->toBeTrue();

    $this->actingAs($jonas)->post(route('threads.queue.resume', $thread))->assertRedirect();

    expect(PendingSteeringMessage::queuedRequestsFor($thread)->count())->toBe(0)
        ->and(ThreadTurns::activeTurn($thread->refresh()))->not->toBeNull();
});

it('shows a request that ran from the queue under its sender, not the starter', function () {
    $priya = User::factory()->create(['name' => 'Priya Nair']);
    [$thread, $run, $jonas, , $fakes] = threadWorkingForJonas([$priya]);
    $fakes['commands']->shouldReceive('startRunner', 'turn', 'setModel', 'setEffort');
    $run->forceFill(['turn_state' => TurnState::Completed, 'finished_at' => now()])->save();
    $thread->forceFill(['lock_holder' => ThreadLockHolder::None, 'lock_turn_id' => null])->save();

    $started = app(QueuedMessageRunner::class)->afterTurn($run);
    $messages = collect(ThreadMessagesData::for($thread->refresh(), $jonas));
    $request = $messages->firstWhere('text', 'Request number 0');

    expect($started)->not->toBeNull()
        ->and($request['authorName'])->toBe('Priya Nair')
        ->and($request['author']['name'])->toBe('Priya Nair')
        ->and($request['author']['id'])->toBe($priya->id)
        ->and($messages->where('text', 'Request number 0')->count())->toBe(1);
});

it('shows Yak\'s own folded notes under Yak', function () {
    [$thread, $run, $jonas, , $fakes] = threadWorkingForJonas();
    $fakes['commands']->shouldReceive('startRunner', 'turn', 'setModel', 'setEffort');
    $run->forceFill(['turn_state' => TurnState::Completed, 'finished_at' => now()])->save();
    $thread->forceFill(['lock_holder' => ThreadLockHolder::None, 'lock_turn_id' => null])->save();
    PendingSteeringMessage::queueFor($thread->headTask(), 'CI failed on the lint step', 'ci');
    app(ThreadTurns::class)->start($thread->headTask(), 'Go on', $jonas, null);

    $note = collect(ThreadMessagesData::for($thread->refresh(), $jonas))->first(fn (array $message): bool => str_contains($message['text'], 'CI failed on the lint step'));

    expect($note)->not->toBeNull()->and($note['authorName'])->toBe('Yak');
});

it('shows the request on the Working row, not Yak\'s CI note that went along with it', function () {
    $priya = User::factory()->create(['name' => 'Priya Nair']);
    $sam = User::factory()->create(['name' => 'Sam Example']);
    [$thread, $run, , , $fakes] = threadWorkingForJonas([$priya, $sam]);
    $fakes['commands']->shouldReceive('startRunner', 'turn', 'setModel', 'setEffort');
    $run->forceFill(['turn_state' => TurnState::Completed, 'finished_at' => now()])->save();
    $thread->forceFill(['lock_holder' => ThreadLockHolder::None, 'lock_turn_id' => null])->save();
    PendingSteeringMessage::queueFor($thread->headTask(), 'CI failed on an earlier push: 3 tests are red.', 'ci');

    expect(app(QueuedMessageRunner::class)->afterTurn($run))->not->toBeNull();

    $queue = buildQueue($thread->refresh(), $sam)[1];

    expect($queue['workingFor']['person']['name'])->toBe('Priya Nair')
        ->and($queue['workingFor']['text'])->toBe('Request number 0');
});
