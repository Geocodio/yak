<?php

use App\Enums\QueuePauseReason;
use App\Enums\SteeringMode;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadVisibility;
use App\Enums\TurnMessageKind;
use App\Enums\TurnMessageState;
use App\Enums\TurnState;
use App\Http\Resources\ThreadMessagesData;
use App\Http\Resources\ThreadQueueData;
use App\Http\Resources\ThreadQueuedMessagesData;
use App\Models\PendingSteeringMessage;
use App\Models\Thread;
use App\Models\ThreadAgent;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Services\Threads\QueuedMessageRunner;
use App\Services\Threads\ThreadShowChanged;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__ . '/QueueRewriteHelpers.php';

/**
 * A turn that runs for Jonas.
 */
function queueRewriteWorkingForJonas(bool $shared = true): array
{
    $fakes = queueRewriteFakes();
    [$thread, $run, $task] = queueRewriteThread(shared: $shared);
    $jonas = queueRewritePerson('Jonas Lund');
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'kind' => TurnMessageKind::Prompt, 'state' => TurnMessageState::Started, 'text' => "Fix the footer\nand the header", 'author_user_id' => $jonas->id, 'author_name' => 'Jonas Lund', 'source' => 'thread']);

    return compact('thread', 'run', 'task', 'jonas', 'fakes');
}

/**
 * @return array{0: array<string, mixed>|null, 1: list<array<string, mixed>>}
 */
function queueRewriteBuild(Thread $thread, User $viewer): array
{
    $thread = Thread::query()->findOrFail($thread->id);
    $queued = ThreadQueuedMessagesData::for($thread, $viewer);

    return [ThreadQueueData::for($thread, $viewer, $queued), $queued];
}

function queueRewriteQueries(Closure $work): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $work();
    $count = count(DB::getQueryLog());
    DB::disableQueryLog();

    return $count;
}

it('has no queue and asks the database nothing while no request waits', function () {
    ['thread' => $thread, 'jonas' => $jonas] = queueRewriteWorkingForJonas();

    $count = queueRewriteQueries(function () use ($thread, $jonas): void {
        expect(ThreadQueueData::for($thread, $jonas, []))->toBeNull()
            ->and(ThreadQueueData::for($thread, $jonas, [['mode' => 'steer', 'source' => 'thread']]))->toBeNull()
            ->and(ThreadQueueData::for($thread, $jonas, [['mode' => 'queue', 'source' => 'ci']]))->toBeNull();
    });

    expect($count)->toBe(0);
});

it('builds the queue in as many queries for four requests as for one', function () {
    ['thread' => $thread, 'task' => $task, 'jonas' => $jonas] = queueRewriteWorkingForJonas();
    $priya = queueRewritePerson('Priya Nair');
    queueRewriteMessage($task, 'one', $priya);
    queueRewriteBuild($thread, $jonas);
    $one = queueRewriteQueries(fn () => queueRewriteBuild($thread, $jonas));

    queueRewriteMessage($task, 'two', $jonas);
    queueRewriteMessage($task, 'three', $priya);
    queueRewriteMessage($task, 'four', queueRewritePerson('Sam Example'));

    expect(queueRewriteQueries(fn () => queueRewriteBuild($thread, $jonas)))->toBe($one);
});

it('names who Claude works for, numbers the requests in queue order and puts steers first', function () {
    ['thread' => $thread, 'task' => $task, 'jonas' => $jonas] = queueRewriteWorkingForJonas();
    $priya = queueRewritePerson('Priya Nair');
    $first = queueRewriteMessage($task, 'one', $priya);
    $second = queueRewriteMessage($task, 'two', $jonas);
    $steer = queueRewriteMessage($task, 'a steer', $priya, mode: SteeringMode::Steer);
    $second->forceFill(['position' => 1])->save();
    $first->forceFill(['position' => 2])->save();

    [$queue, $queued] = queueRewriteBuild($thread, $priya);

    expect($queue['state'])->toBe('working')
        ->and($queue['workingFor']['person']['name'])->toBe('Jonas Lund')
        ->and($queue['workingFor']['text'])->toBe('Fix the footer')
        ->and($queue['hasAgentsRunning'])->toBeFalse()
        ->and($queue['pause'])->toBeNull()
        ->and($queue['canResume'])->toBeFalse()
        ->and(array_column($queued, 'id'))->toBe([$steer->id, $second->id, $first->id])
        ->and(array_column($queued, 'position'))->toBe([null, 1, 2])
        ->and($queued[1]['author']['name'])->toBe('Jonas Lund');

    config(['yak.agents.enabled' => true]);
    ThreadAgent::factory()->create(['thread_id' => $thread->id, 'status' => 'running']);

    expect(queueRewriteBuild($thread, $priya)[0]['hasAgentsRunning'])->toBeTrue();
});

it('offers a person who cannot drive no action on the queue', function () {
    ['thread' => $thread, 'run' => $run, 'task' => $task] = queueRewriteWorkingForJonas();
    queueRewriteMessage($task, 'one', queueRewritePerson('Priya Nair'));
    queueRewriteEnd($run);
    $thread->forceFill(['visibility' => ThreadVisibility::Private])->save();

    [$queue, $queued] = queueRewriteBuild($thread, User::factory()->create());

    expect($queue['state'])->toBe('waiting')
        ->and($queue['canResume'])->toBeFalse()
        ->and($queued[0]['canSwitch'])->toBeFalse()
        ->and($queued[0]['canRemove'])->toBeFalse()
        ->and($queued[0]['canEditText'])->toBeFalse()
        ->and($queued[0]['canRaise'])->toBeFalse();
});

it('gives a driver every action on a channel message except changing its text', function () {
    ['thread' => $thread, 'task' => $task, 'jonas' => $jonas] = queueRewriteWorkingForJonas();
    queueRewriteMessage($task, 'also bump the changelog', $jonas, 'slack');

    $row = queueRewriteBuild($thread, $jonas)[1][0];

    expect($row['source'])->toBe('slack')
        ->and($row['sourceLabel'])->toBe('Slack')
        ->and($row['authorName'])->toBe('Jonas Lund')
        ->and($row['canSteer'])->toBeTrue()
        ->and($row['canSwitch'])->toBeTrue()
        ->and($row['canRemove'])->toBeTrue()
        ->and($row['canEditText'])->toBeFalse()
        // It is in the queue only, not yet part of the conversation.
        ->and(array_column(ThreadMessagesData::for($thread), 'text'))->not->toContain('also bump the changelog');
});

it('says whose Claude account runs the requests of other people, until one of them has run', function () {
    ['thread' => $thread, 'run' => $run, 'task' => $task] = queueRewriteWorkingForJonas();
    $owner = queueRewritePerson('Elena Costa');
    $priya = queueRewritePerson('Priya Nair');
    queueRewriteMessage($task, 'one', $priya);
    $thread->claudeAccount->forceFill(['owner_user_id' => null])->save();

    expect(queueRewriteBuild($thread, $priya)[0]['accountNote'])->toBe('Runs on a shared Claude account.');

    $thread->claudeAccount->forceFill(['owner_user_id' => $owner->id])->save();

    expect(queueRewriteBuild($thread, $priya)[0]['accountNote'])->toBe("Runs on Elena's Claude account. Requests from everyone use it.")
        ->and(queueRewriteBuild($thread, $owner)[0]['accountNote'])->toBe('Runs on your Claude account. Requests from everyone use it.');

    $run->forceFill(['driver_user_id' => $priya->id])->save();

    expect(queueRewriteBuild($thread, $priya)[0]['accountNote'])->toBeNull();
});

it('gives a person alone no names, no Working person and no account line', function () {
    ['thread' => $thread, 'task' => $task, 'jonas' => $jonas] = queueRewriteWorkingForJonas(shared: false);
    queueRewriteMessage($task, 'After that, the header', $jonas);

    [$queue, $queued] = queueRewriteBuild($thread, $jonas);

    expect($queue['state'])->toBe('working')
        ->and($queue['workingFor']['person'])->toBeNull()
        ->and($queue['accountNote'])->toBeNull()
        ->and($queued[0]['author'])->toBeNull();
});

it('labels why the queue waits and says whether Resume can lift it', function (array $state, bool $isPausedByPriya, string $reason, string $label, bool $canResume, ?string $by) {
    ['thread' => $thread, 'run' => $run, 'task' => $task] = queueRewriteWorkingForJonas();
    $priya = queueRewritePerson('Priya Nair');
    queueRewriteMessage($task, 'one', $priya);
    queueRewriteEnd($run);
    $thread->forceFill(['queue_paused_reason' => null, 'queue_paused_by_user_id' => $isPausedByPriya ? $priya->id : null, 'blocked_reason' => null, ...$state])->save();

    $queue = queueRewriteBuild($thread, $priya)[0];

    expect([$queue['state'], $queue['pause']['reason'], $queue['pause']['label'], $queue['pause']['canResume'], $queue['pause']['by']['name'] ?? null])
        ->toBe(['paused', $reason, $label, $canResume, $by]);
})->with([
    'stopped by a person' => [['queue_paused_reason' => QueuePauseReason::Stopped], true, 'stopped', 'Paused by Priya', true, 'Priya Nair'],
    'stopped' => [['queue_paused_reason' => QueuePauseReason::Stopped], false, 'stopped', 'Paused', true, null],
    'failed turn' => [['queue_paused_reason' => QueuePauseReason::Failed], false, 'failed', 'Paused: the last turn failed', true, null],
    'decision' => [['queue_paused_reason' => QueuePauseReason::Decision], false, 'decision', 'Paused: waiting for a decision', false, null],
    'usage limit' => [['blocked_reason' => ThreadBlockReason::UsageLimit], false, 'blocked', 'Paused: usage limit', false, null],
    'account problem' => [['blocked_reason' => ThreadBlockReason::AccountInvalid], false, 'blocked', 'Paused: the Claude account needs attention', false, null],
    'no sandbox' => [['blocked_reason' => ThreadBlockReason::WaitingForSandbox], false, 'blocked', 'Paused: waiting for a sandbox', false, null],
    'no account slot' => [['blocked_reason' => ThreadBlockReason::WaitingForAccount], false, 'blocked', 'Paused: waiting for an account slot', false, null],
    'repository not ready' => [['blocked_reason' => ThreadBlockReason::WaitingForRepository], false, 'blocked', 'Paused: the repository is not ready', false, null],
    'any other block' => [['blocked_reason' => ThreadBlockReason::CredentialExposure], false, 'blocked', 'Paused: blocked', false, null],
]);

it('offers Resume for a request that waits with no pause on an idle thread', function () {
    ['thread' => $thread, 'run' => $run, 'task' => $task, 'jonas' => $jonas] = queueRewriteWorkingForJonas(shared: false);
    queueRewriteMessage($task, 'After that, the header', $jonas);
    queueRewriteEnd($run, TurnState::Interrupted);

    $queue = queueRewriteBuild($thread, $jonas)[0];

    expect($queue['state'])->toBe('waiting')
        ->and($queue['workingFor'])->toBeNull()
        ->and($queue['pause'])->toBeNull()
        ->and($queue['canResume'])->toBeTrue();
});

it('shows a request that ran from the queue under its sender, on its message and on the Working row', function () {
    ['thread' => $thread, 'run' => $run, 'task' => $task, 'jonas' => $jonas] = queueRewriteWorkingForJonas();
    [$priya, $sam] = [queueRewritePerson('Priya Nair'), queueRewritePerson('Sam Example')];
    queueRewriteMessage($task, 'Request number 1', $priya);
    queueRewriteMessage($task, 'Request number 2', $sam);
    queueRewriteMessage($task, 'CI failed on an earlier push', source: 'ci');

    app(QueuedMessageRunner::class)->afterTurn(queueRewriteEnd($run));

    $messages = collect(ThreadMessagesData::for($thread->refresh(), $jonas))->where('text', 'Request number 1')->values();
    $queue = queueRewriteBuild($thread, $sam)[0];

    expect($messages)->toHaveCount(1)
        ->and($messages[0]['authorName'])->toBe('Priya Nair')
        ->and($messages[0]['author']['id'])->toBe($priya->id)
        ->and($queue['workingFor']['person']['name'])->toBe('Priya Nair')
        ->and($queue['workingFor']['text'])->toBe('Request number 1');
});

it('shows Yak\'s own folded note under Yak', function () {
    ['thread' => $thread, 'run' => $run, 'task' => $task, 'jonas' => $jonas] = queueRewriteWorkingForJonas();
    queueRewriteEnd($run);
    queueRewriteMessage($task, 'CI failed on the lint step', source: 'ci');

    app(ThreadTurns::class)->start($task, 'Go on', $jonas, null);

    $note = collect(ThreadMessagesData::for($thread->refresh(), $jonas))->firstWhere('text', 'CI failed on the lint step');

    expect($note['authorName'])->toBe('Yak');
});

it('keeps the channel and sender of a reply that was steered into the turn, and drops it from the queue', function () {
    ['thread' => $thread, 'run' => $run, 'task' => $task, 'jonas' => $jonas] = queueRewriteWorkingForJonas();
    $reply = PendingSteeringMessage::queueFor($task, 'from slack', 'slack', authorName: 'Sam');
    ThreadTurnMessage::query()->create(['task_run_id' => $run->id, 'uuid' => (string) Str::uuid(), 'kind' => TurnMessageKind::Steer, 'state' => TurnMessageState::Sent, 'text' => 'from slack', 'source' => 'slack', 'author_name' => 'Sam', 'pending_steering_message_id' => $reply->id]);

    $message = collect(ThreadMessagesData::for($thread->refresh(), $jonas))->firstWhere('text', 'from slack');

    expect($message['via']['key'])->toBe('slack')
        ->and($message['via']['label'])->toBe('Slack')
        ->and($message['isReply'])->toBeTrue()
        ->and($message['authorName'])->toBe('Sam')
        ->and(queueRewriteBuild($thread, $jonas)[1])->toBe([]);
});

it('drops a message that a turn took, whether the turn names it by id or by uuid', function (bool $isById) {
    ['thread' => $thread, 'run' => $run, 'task' => $task, 'jonas' => $jonas] = queueRewriteWorkingForJonas();
    $emptyKey = ThreadShowChanged::key($thread->id);
    $message = PendingSteeringMessage::query()->create(['root_task_id' => $task->id, 'text' => 'Use blue', 'source' => 'thread', 'mode' => SteeringMode::Queue, 'uuid' => (string) Str::uuid(), 'author_user_id' => $jonas->id]);

    expect(queueRewriteBuild($thread, $jonas)[1])->toHaveCount(1)
        ->and(ThreadShowChanged::key($thread->id))->not->toBe($emptyKey);

    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'uuid' => $isById ? (string) Str::uuid() : $message->uuid, 'pending_steering_message_id' => $isById ? $message->id : null]);

    expect(queueRewriteBuild($thread, $jonas)[1])->toBe([])
        ->and(ThreadShowChanged::key($thread->id))->toBe($emptyKey);
})->with(['by id' => true, 'by uuid' => false]);
