<?php

use App\Actions\RecordPullRequestOutcome;
use App\DataTransferObjects\YakToolCall;
use App\Enums\QueuePauseReason;
use App\Enums\RepositoryRole;
use App\Enums\SteeringMode;
use App\Enums\TaskRunKind;
use App\Enums\TaskStatus;
use App\Enums\ThreadOwnerSide;
use App\Enums\TurnMessageKind;
use App\Enums\TurnMessageState;
use App\Enums\TurnState;
use App\Jobs\Threads\RefreshSiblingBlocksJob;
use App\Models\ArmedMerge;
use App\Models\PendingSteeringMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadComment;
use App\Models\ThreadEvent;
use App\Models\ThreadRepository;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Connections\ConnectionReadyTurn;
use App\Services\ThreadBuilder;
use App\Services\Threads\PullRequests\MergeContinuation;
use App\Services\Threads\QueuedMessageRunner;
use App\Services\Threads\ThreadTurns;
use App\Services\Threads\TurnRequester;
use App\Services\Threads\UnpushedCommits;
use App\Services\Threads\YakToolRouter;
use App\Services\Walkthroughs\WalkthroughTurn;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/../../../Support/RecapHelpers.php';

beforeEach(function () {
    // The text about related pull requests goes to GitHub, and has its own tests.
    Queue::fake([RefreshSiblingBlocksJob::class]);
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'turn', 'steer', 'interrupt')->byDefault();
    $fakes['concurrency']->shouldReceive('heldCount')->andReturn(0)->byDefault();
    [$this->thread] = threadWithTask();
    $this->priya = User::factory()->create(['name' => 'Priya Nair', 'github_login' => 'Priya-N']);
    $this->jonas = User::factory()->create(['name' => 'Jonas Lund', 'github_login' => 'jonas']);
    $this->thread->forceFill(['visibility' => 'team', 'owner_user_id' => $this->priya->id, 'remaining_work' => 'the settings page'])->save();
    // The last turn of the thread is Priya's.
    tasksG7Asked($this->thread, $this->priya);
    // Whatever merges from now on is newer than that request.
    $this->travel(5)->seconds();
    $this->pullRequest = fn (int $number, array $attributes = []): ThreadRepository => tasksG7PullRequest($this->thread, $number, ['role' => RepositoryRole::Changes, ...$attributes]);
    $this->merge = function (ThreadRepository $row, ?string $login = null): void {
        $this->travel(5)->seconds();
        app(RecordPullRequestOutcome::class)->record((string) $row->pull_request_url, merged: true, mergedByLogin: $login);
    };
    $this->turns = fn (): int => TaskRun::query()->where('thread_id', $this->thread->id)->count();
    $this->lines = fn (): array => ThreadEvent::query()->where('thread_id', $this->thread->id)->where('type', 'action')->get()->where('payload.kind', 'merge.continued')
        ->map(fn (ThreadEvent $event): array => ['actor' => $event->payload['actor']['firstName'], 'text' => $event->payload['text']])->values()->all();
    $this->lastTurn = fn (): TaskRun => TaskRun::query()->where('thread_id', $this->thread->id)->latest('id')->firstOrFail();
});

/**
 * A finished turn with its prompt, without running it through the driver.
 *
 * @param  array<string, mixed>  $run
 * @param  array<string, mixed>  $message
 */
function tasksG7Asked(Thread $thread, ?User $person, array $run = [], array $message = []): TaskRun
{
    $turn = TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $thread->tasks()->value('id'), 'kind' => TaskRunKind::FollowUp, 'turn_state' => TurnState::Completed, ...$run]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $turn->id, 'state' => TurnMessageState::Completed, 'source' => $person === null ? 'system' : 'thread', 'author_user_id' => $person?->id, 'text' => 'Check the page', ...$message]);

    return $turn;
}

it('starts one turn on the recorded work, in the name of the person who asked last and merged', function () {
    $row = ($this->pullRequest)(7, ['merge_keeps_open' => true, 'merged_by_user_id' => $this->priya->id]);
    $before = ($this->turns)();

    ($this->merge)($row);
    // GitHub's webhook tells about the same merge.
    app(RecordPullRequestOutcome::class)->record($row->pull_request_url, merged: true, mergedByLogin: 'jonas');

    $turn = ($this->lastTurn)();
    expect(($this->turns)())->toBe($before + 1)
        ->and($turn->driver_user_id)->toBe($this->priya->id)
        ->and($turn->prompt)->toContain('Still to do in this thread: the settings page')
        ->and(TurnRequester::stackLineOf(ThreadTurnMessage::query()->where('task_run_id', $turn->id)->orderBy('id')->get()))->toBe('Continues after the merge: the settings page')
        ->and(($this->lines)())->toBe([['actor' => 'Yak', 'text' => 'the settings page']]);
});

it('starts nothing when the person closes the thread, nothing is left, the thread is on a computer, or an earlier release promised to wait', function (array $thread, ?bool $choice) {
    $this->thread->forceFill($thread)->save();
    $before = ($this->turns)();
    $row = ($this->pullRequest)(7, ['merge_keeps_open' => $choice, 'pull_request_state' => 'merged', 'pull_request_closed_at' => now()]);

    app(MergeContinuation::class)->start($this->thread->refresh());

    expect(($this->turns)())->toBe($before)->and(PendingSteeringMessage::query()->count())->toBe(0)->and(($this->lines)())->toBe([]);
})->with([
    'closes the thread' => [[], false],
    'keeps it open without work' => [['remaining_work' => null], true],
    'works on a computer' => [['owner_side' => ThreadOwnerSide::Device], null],
    'chosen with no person recorded' => [[], true],
    'a closed thread' => [['status' => 'closed'], null],
]);

it('goes on after a merge on GitHub, with the accounts of the person who merged only when the last request was theirs', function (string $login, bool $isInTheirName) {
    $before = ($this->turns)();

    ($this->merge)(($this->pullRequest)(7), $login);

    expect(($this->turns)())->toBe($before + 1)
        ->and(($this->lastTurn)()->driver_user_id)->toBe($isInTheirName ? $this->priya->id : null);
})->with([
    'asked for the last turn' => ['priya-n', true],
    'a teammate' => ['jonas', false],
    'no Yak account' => ['stranger', false],
]);

it('works for the person whose waiting merge chose to go on, never for one who only merged or chose for the work of others', function (string $armedBy, ?string $mergedInYakBy, string $login, bool $isInTheirName, ?bool $choiceInYak = true) {
    $row = ($this->pullRequest)(7, $mergedInYakBy === null ? [] : ['merged_by_user_id' => $this->{$mergedInYakBy}->id, 'merge_keeps_open' => $choiceInYak]);
    ArmedMerge::factory()->create(['thread_id' => $this->thread->id, 'thread_repository_id' => $row->id, 'user_id' => $this->{$armedBy}->id, 'keeps_open' => true]);
    $before = ($this->turns)();

    ($this->merge)($row, $login);

    expect(($this->turns)())->toBe($before + 1)
        ->and(($this->lastTurn)()->driver_user_id)->toBe($isInTheirName ? $this->priya->id : null);
})->with([
    'the last request was theirs' => ['priya', null, 'jonas', true],
    'somebody else asked later' => ['jonas', null, 'priya-n', false],
    'chosen by one, merged in Yak by another' => ['priya', 'jonas', 'jonas', false],
    'chosen by one, merged in Yak by another without a choice' => ['priya', 'jonas', 'jonas', false, null],
]);

it('lends accounts only while nothing that others wrote reached the thread', function (Closure $happens, bool $mayContinue) {
    $happens($this);

    expect(app(ConnectionReadyTurn::class)->mayContinueAs($this->priya, $this->thread->refresh()))->toBe($mayContinue);
})->with([
    'nothing from others' => [fn () => null, true],
    'their own comment' => [fn ($test) => ThreadComment::factory()->create(['thread_id' => $test->thread->id, 'author_user_id' => $test->priya->id]), true],
    'a comment' => [fn ($test) => ThreadComment::factory()->create(['thread_id' => $test->thread->id, 'author_user_id' => $test->jonas->id]), false],
    'a request' => [function ($test): void {
        tasksG7Asked($test->thread, $test->jonas);
        tasksG7Asked($test->thread, $test->priya);
    }, false],
    'the last turn is somebody else\'s' => [fn ($test) => tasksG7Asked($test->thread, $test->jonas), false],
    'a turn that Yak started by itself' => [fn ($test) => tasksG7Asked($test->thread, $test->priya, ['kind' => TaskRunKind::RepositoryEvent]), false],
    'a retry after failed checks' => [fn ($test) => tasksG7Asked($test->thread, $test->priya, ['kind' => TaskRunKind::Retry]), false],
    'notes folded into a follow-up task' => [fn ($test) => tasksG7Asked($test->thread, $test->priya, ['source' => 'steering']), false],
    'the alert that started the thread' => [fn ($test) => $test->thread->headTask()->forceFill(['source' => 'ci-failure'])->save(), false],
    'a note of Yak that reached a turn' => [fn ($test) => ThreadTurnMessage::factory()->steer()->create(['task_run_id' => ($test->lastTurn)()->id, 'source' => 'system', 'text' => 'Somebody commented.']), false],
    'a note of Yak in front of a request' => [fn ($test) => tasksG7Asked($test->thread, $test->priya, ['yak_notes' => ['Somebody commented.']]), false],
    'a note of Yak that waits' => [fn ($test) => PendingSteeringMessage::query()->create(['root_task_id' => $test->thread->tasks()->value('id'), 'source' => 'system', 'text' => 'Somebody commented.', 'mode' => SteeringMode::Queue]), false],
    'a comment in a sub-thread' => [fn ($test) => ThreadComment::factory()->create(['thread_id' => Thread::factory()->child($test->thread)->create()->id, 'author_user_id' => $test->jonas->id]), false],
    'an event on the pull request of a sub-thread' => [function ($test): void {
        $child = Thread::factory()->child($test->thread)->create(['brief_by_user_id' => $test->priya->id]);
        $task = YakTask::factory()->create(['thread_id' => $child->id, 'source' => YakTask::SOURCE_STACK, 'status' => TaskStatus::Success]);
        TaskRun::factory()->create(['thread_id' => $child->id, 'yak_task_id' => $task->id, 'kind' => TaskRunKind::RepositoryEvent]);
    }, false],
    'the recording that Yak started, with a skipped filming' => [function ($test): void {
        $recording = tasksG7Asked($test->thread, null, message: ['intent' => WalkthroughTurn::INTENT]);
        ThreadTurnMessage::factory()->steer()->create(['task_run_id' => $recording->id, 'source' => 'system', 'intent' => WalkthroughTurn::SKIP_INTENT]);
    }, true],
    'a report that joined the recording' => [function ($test): void {
        $recording = tasksG7Asked($test->thread, null, message: ['intent' => WalkthroughTurn::INTENT]);
        ThreadTurnMessage::factory()->steer()->create(['task_run_id' => $recording->id, 'source' => PendingSteeringMessage::STACK_SOURCE]);
    }, false],
    'a person who may no longer see the thread' => [fn ($test) => $test->thread->forceFill(['visibility' => 'private', 'owner_user_id' => $test->jonas->id, 'created_by_user_id' => $test->jonas->id])->save(), false],
]);

it('checks again when a waiting start runs, and then uses nobody\'s accounts', function (Closure $happens) {
    // A paused queue keeps the start waiting.
    $this->thread->forceFill(['queue_paused_reason' => QueuePauseReason::Stopped])->save();
    ($this->merge)(($this->pullRequest)(7), 'priya-n');
    $waiting = PendingSteeringMessage::query()->sole();
    expect($waiting->author_user_id)->toBe($this->priya->id);

    $happens($this);
    app(QueuedMessageRunner::class)->startNext($this->thread->refresh(), ignoresPause: true, requestId: $waiting->id);

    expect(($this->lastTurn)()->prompt)->toContain('Still to do in this thread')
        ->and(($this->lastTurn)()->driver_user_id)->toBeNull();
})->with([
    'somebody else commented' => [fn ($test) => ThreadComment::factory()->create(['thread_id' => $test->thread->id, 'author_user_id' => $test->jonas->id])],
    'the thread was closed to them' => [fn ($test) => $test->thread->forceFill(['visibility' => 'private', 'owner_user_id' => $test->jonas->id, 'created_by_user_id' => $test->jonas->id])->save()],
]);

it('goes on after the merge unless a person wrote in the thread since, or Yak already went on', function (array $message, int $secondsAfterMerge, bool $goesOn) {
    $row = ($this->pullRequest)(7, ['pull_request_state' => 'merged', 'pull_request_closed_at' => now()]);
    $this->travel($secondsAfterMerge)->seconds();

    if ($message !== []) {
        ThreadTurnMessage::factory()->steer()->create(['task_run_id' => ($this->lastTurn)()->id, 'state' => TurnMessageState::Completed, 'source' => 'thread', 'text' => 'Fix the title', ...array_map(fn (mixed $value): mixed => $value === 'merge key' ? ConnectionReadyTurn::AFTER_MERGE_SEND_KEY . "{$row->id}-7" : $value, $message)]);
    }

    app(MergeContinuation::class)->start($this->thread->refresh());

    expect(($this->lines)())->toHaveCount($goesOn ? 1 : 0);
})->with([
    'nothing written' => [[], 5, true],
    'a message after the merge' => [['kind' => TurnMessageKind::Steer], 5, false],
    'a message before the merge' => [['kind' => TurnMessageKind::Steer], -5, true],
    'an empty prompt row of a waiting message' => [['text' => ''], 5, true],
    'an answer to a question' => [['answered_questions' => ThreadBuilder::answeredQuestions(['questions' => []])], 5, true],
    'a cancelled question' => [['answered_questions' => ThreadBuilder::answeredQuestions(['questions' => [], 'cancelled' => true])], 5, false],
    'a note of failed checks' => [['source' => 'ci'], 5, true],
    'the turn that already went on' => [['source' => 'ci', 'send_key' => 'merge key'], -5, false],
]);

it('goes on after a message that waited since before the merge', function () {
    // The end of the turn pushes from the sandbox, which has its own tests.
    $this->mock(UnpushedCommits::class)->shouldReceive('pushAfterTurn');
    $turn = recapAsk($this->thread, $this->priya, 'Check the page');
    $row = ($this->pullRequest)(7);
    $this->travel(5)->seconds();
    app(ThreadTurns::class)->steer($this->thread, 'Fix the title too', $this->priya, null, source: 'thread', isQueueOnly: true);
    ($this->merge)($row);

    finishRecapTurn($this->thread, $turn, 'It works.');
    $message = ($this->lastTurn)();
    expect($message->prompt)->toContain('Fix the title too');
    finishRecapTurn($this->thread, $message, 'The title is right.');

    expect(($this->lastTurn)()->id)->toBeGreaterThan($message->id)
        ->and(($this->lines)())->toHaveCount(1);
});

it('goes on although Claude answered a background agent after the merge', function () {
    ($this->pullRequest)(7, ['pull_request_state' => 'merged', 'pull_request_closed_at' => now()]);
    $this->travel(5)->seconds();
    TaskRun::factory()->create(['thread_id' => $this->thread->id, 'yak_task_id' => $this->thread->headTask()->id, 'kind' => TaskRunKind::AgentFollowUp, 'turn_state' => TurnState::Completed]);

    app(MergeContinuation::class)->start($this->thread->refresh());

    expect(($this->lines)())->toHaveCount(1);
});

it('goes on once, with nobody\'s accounts, when a note of Yak was unread at the merge', function (string $source) {
    PendingSteeringMessage::query()->create(['root_task_id' => $this->thread->tasks()->value('id'), 'source' => $source, 'text' => 'CI failed.', 'mode' => SteeringMode::Queue]);

    ($this->merge)(($this->pullRequest)(7), 'priya-n');
    $started = ($this->lastTurn)();
    app(MergeContinuation::class)->start($this->thread->refresh());

    expect($started->prompt)->toContain('CI failed.')->toContain('Still to do in this thread')
        ->and($started->driver_user_id)->toBeNull()
        ->and(($this->lastTurn)()->id)->toBe($started->id);
})->with(['ci', 'system']);

it('waits for the last open pull request, also after another was closed without a merge before', function () {
    $closed = ($this->pullRequest)(6);
    $first = ($this->pullRequest)(7);
    $last = ($this->pullRequest)(8);
    app(RecordPullRequestOutcome::class)->record((string) $closed->pull_request_url, merged: false);
    $before = ($this->turns)();

    ($this->merge)($first);
    expect(($this->turns)())->toBe($before);

    ($this->merge)($last);
    expect(($this->turns)())->toBe($before + 1);
});

it('waits for a person when the last open pull request is closed without a merge', function () {
    $last = ($this->pullRequest)(8);
    $before = ($this->turns)();
    ($this->merge)(($this->pullRequest)(7));
    $this->travel(5)->seconds();

    app(RecordPullRequestOutcome::class)->record((string) $last->pull_request_url, merged: false);

    expect(($this->turns)())->toBe($before)->and(($this->lines)())->toBe([]);
});

it('goes on after the merge of the next pull request, although the person closed the thread at the one before it', function () {
    $row = ($this->pullRequest)(7, ['merge_waits_for_message' => true, 'pull_request_state' => 'merged', 'pull_request_closed_at' => now(), 'last_pushed_sha' => 'aaa111']);
    $this->travel(5)->seconds();

    $row->recordPush($this->thread, 'bbb222');
    expect($row->refresh()->pull_request_number)->toBeNull();
    $row->forceFill(['pull_request_url' => 'https://github.com/acme/repo-7/pull/9', 'pull_request_number' => 9, 'pull_request_state' => 'open'])->save();
    ($this->merge)($row);

    expect(($this->lines)())->toHaveCount(1);
});

it('goes on at the end of the turn that ran at the merge', function (TurnState $end, ?bool $choice, bool $goesOn) {
    // The end of the turn pushes from the sandbox, which has its own tests.
    $this->mock(UnpushedCommits::class)->shouldReceive('pushAfterTurn');
    $turn = recapAsk($this->thread, $this->priya, 'Check the page');

    ($this->merge)(($this->pullRequest)(7, $choice === null ? [] : ['merge_keeps_open' => $choice, 'merged_by_user_id' => $this->priya->id]));
    expect(($this->lastTurn)()->id)->toBe($turn->id);
    // Work that is named after a choice to close does not undo it.
    app(YakToolRouter::class)->handle($this->thread->refresh(), new YakToolCall('c1', 'set_remaining_work', ['text' => 'the invite email']));

    finishRecapTurn($this->thread, $turn, $goesOn ? 'It works.' : 'Stopped.', $end);

    expect($turn->refresh()->turn_state)->toBe($end)
        ->and(($this->lastTurn)()->id > $turn->id)->toBe($goesOn)
        ->and($this->thread->refresh()->isOpen())->toBeTrue()
        ->and(($this->lines)())->toHaveCount($goesOn ? 1 : 0);
})->with([
    'completed' => [TurnState::Completed, null, true],
    'failed' => [TurnState::Failed, null, false],
    'the person chose to close' => [TurnState::Completed, false, false],
]);
