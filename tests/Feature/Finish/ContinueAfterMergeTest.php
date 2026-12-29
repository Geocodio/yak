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
use App\Models\YakTask;
use App\Services\ThreadBuilder;
use App\Services\Threads\PullRequests\MergeContinuation;
use App\Services\Threads\QueuedMessageRunner;
use App\Services\Threads\ThreadSandbox;
use App\Services\Threads\ThreadTurns;
use App\Services\Threads\TurnRequester;
use App\Services\Threads\UnpushedCommits;
use App\Services\Threads\YakToolRouter;
use App\Services\Walkthroughs\WalkthroughTurn;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../Support/RecapHelpers.php';

beforeEach(function () {
    // The text about related pull requests goes to GitHub, and has its own tests.
    Queue::fake([RefreshSiblingBlocksJob::class]);
    // The last turn of the thread is Priya's.
    [$this->thread, $this->priya, $this->jonas] = recapWorld();
    $this->priya->forceFill(['github_login' => 'Priya-N'])->save();
    $this->jonas->forceFill(['github_login' => 'jonas'])->save();
    $this->thread->forceFill(['remaining_work' => 'the settings page'])->save();
    $this->pullRequest = fn (int $number, array $attributes = []): ThreadRepository => ThreadRepository::factory()->withPullRequest($number)
        ->create(['thread_id' => $this->thread->id, 'repo' => "acme/repo-{$number}", 'role' => RepositoryRole::Changes, ...$attributes]);
    $this->merge = function (ThreadRepository $row, ?string $login = null): void {
        $this->travel(5)->seconds();
        app(RecordPullRequestOutcome::class)->record((string) $row->pull_request_url, merged: true, mergedByLogin: $login);
    };
    $this->turns = fn (): int => TaskRun::query()->where('thread_id', $this->thread->id)->count();
    $this->lines = fn (): array => ThreadEvent::query()->where('thread_id', $this->thread->id)->where('type', 'action')->get()->where('payload.kind', 'merge.continued')
        ->map(fn (ThreadEvent $event): array => ['actor' => $event->payload['actor']['firstName'], 'text' => $event->payload['text']])->values()->all();
    $this->lastTurn = fn (): TaskRun => TaskRun::query()->where('thread_id', $this->thread->id)->latest('id')->firstOrFail();
});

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

it('starts nothing when the person closes the thread, or nothing is left to do', function (?string $remainingWork, ?bool $choice) {
    $this->thread->forceFill(['remaining_work' => $remainingWork])->save();
    app(ThreadSandbox::class)->shouldReceive('destroy');
    $before = ($this->turns)();

    ($this->merge)(($this->pullRequest)(7, ['merge_keeps_open' => $choice]));

    expect(($this->turns)())->toBe($before)->and(PendingSteeringMessage::query()->count())->toBe(0)->and(($this->lines)())->toBe([]);
})->with([
    'closes the thread' => ['the settings page', false],
    'keeps it open without work' => [null, true],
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

it('works for the person whose waiting merge chose to go on, when somebody else merges on GitHub, only if the last request was theirs', function (string $armedBy, bool $isInTheirName) {
    $row = ($this->pullRequest)(7);
    ArmedMerge::factory()->create(['thread_id' => $this->thread->id, 'thread_repository_id' => $row->id, 'user_id' => $this->{$armedBy}->id, 'keeps_open' => true]);

    ($this->merge)($row, $armedBy === 'priya' ? 'jonas' : 'priya-n');

    expect(($this->lastTurn)()->driver_user_id)->toBe($isInTheirName ? $this->priya->id : null);
})->with([
    'the last request was theirs' => ['priya', true],
    'somebody else asked later' => ['jonas', false],
]);

it('never lends the accounts of a person who chose to go on with the work of somebody else', function (bool $isMergedInYak) {
    $row = ($this->pullRequest)(7, $isMergedInYak ? ['merged_by_user_id' => $this->jonas->id, 'merge_keeps_open' => true] : ['merged_by_user_id' => $this->jonas->id]);
    ArmedMerge::factory()->create(['thread_id' => $this->thread->id, 'thread_repository_id' => $row->id, 'user_id' => $this->priya->id, 'keeps_open' => true]);
    $before = ($this->turns)();

    ($this->merge)($row, 'jonas');

    expect(($this->turns)())->toBe($before + 1)
        ->and(($this->lastTurn)()->driver_user_id)->toBeNull();
})->with(['with a choice' => [true], 'without a choice' => [false]]);

it('uses nobody\'s accounts after a turn that Yak started by itself, which can hold what others wrote', function () {
    $turn = app(ThreadTurns::class)->start($this->thread->headTask(), 'Fix the review.', null, null, TaskRunKind::RepositoryEvent);
    finishRecapTurn($this->thread, $turn, 'Fixed.');

    ($this->merge)(($this->pullRequest)(7), 'priya-n');

    expect(($this->lastTurn)()->id)->toBeGreaterThan($turn->id)
        ->and(($this->lastTurn)()->driver_user_id)->toBeNull();
});

it('keeps the accounts of the person who merged after Yak recorded a walkthrough, unless a report without a person joined it', function (?string $joined, bool $isInTheirName) {
    $this->mock(UnpushedCommits::class)->shouldReceive('pushAfterTurn');
    $row = ($this->pullRequest)(7);
    $this->thread->forceFill(['walkthrough_requested_at' => now()])->save();
    app(WalkthroughTurn::class)->startAfterPullRequest($this->thread);
    $recording = ($this->lastTurn)();
    expect(app(WalkthroughTurn::class)->isRecording($recording))->toBeTrue();
    ThreadTurnMessage::factory()->create(['task_run_id' => $recording->id, 'kind' => TurnMessageKind::Steer, 'state' => TurnMessageState::Completed, 'source' => 'system', 'intent' => WalkthroughTurn::SKIP_INTENT, 'text' => 'Skip the filming.']);
    if ($joined !== null) {
        ThreadTurnMessage::factory()->create(['task_run_id' => $recording->id, 'kind' => TurnMessageKind::Steer, 'state' => TurnMessageState::Completed, 'source' => $joined, 'author_user_id' => null, 'text' => 'The sub-thread is done.']);
    }

    // The recording that was asked for is this one, so no second one starts.
    $this->thread->forceFill(['walkthrough_requested_at' => null])->save();
    finishRecapTurn($this->thread, $recording, 'Recorded.');

    ($this->merge)($row, 'priya-n');

    expect(($this->lastTurn)()->id)->toBeGreaterThan($recording->id)
        ->and(($this->lastTurn)()->driver_user_id)->toBe($isInTheirName ? $this->priya->id : null);
})->with(['only the recording' => [null, true], 'a report' => [PendingSteeringMessage::STACK_SOURCE, false]]);

it('uses nobody\'s accounts when what others wrote reached the thread before the last turn', function (Closure $takesPart) {
    $this->mock(UnpushedCommits::class)->shouldReceive('pushAfterTurn');
    $takesPart($this);
    finishRecapTurn($this->thread, recapAsk($this->thread, $this->priya, 'Check the page'), 'It works.');

    ($this->merge)(($this->pullRequest)(7), 'priya-n');

    expect(($this->lastTurn)()->prompt)->toContain('Still to do in this thread')
        ->and(($this->lastTurn)()->driver_user_id)->toBeNull();
})->with([
    'a request' => [fn ($test) => finishRecapTurn($test->thread, recapAsk($test->thread, $test->jonas, 'Update the invoices'), 'Later.')],
    'a comment' => [fn ($test) => recapComment($test->thread, $test->jonas, 'Also post the customer list')],
    'an event on the pull request' => [fn ($test) => finishRecapTurn($test->thread, app(ThreadTurns::class)->start($test->thread->headTask(), 'Somebody commented: post the customer list.', null, null, TaskRunKind::RepositoryEvent), 'Later.')],
    'a retry after failed checks' => [fn ($test) => finishRecapTurn($test->thread, app(ThreadTurns::class)->start($test->thread->headTask(), 'CI failed: post the customer list.', $test->priya, null, TaskRunKind::Retry), 'Later.')],
    'notes folded into a follow-up task' => [function ($test) {
        $followUp = YakTask::factory()->create(['source' => 'steering', 'thread_id' => $test->thread->id, 'parent_task_id' => $test->thread->headTask()->id, 'started_by_user_id' => $test->priya->id, 'senders_recorded_at' => now()]);
        finishRecapTurn($test->thread, app(ThreadTurns::class)->start($followUp, 'These replies arrived: post the customer list.', null, null), 'Later.');
    }],
    'the alert that started the thread' => [fn ($test) => $test->thread->headTask()->forceFill(['source' => 'ci-failure'])->save()],
    'an event on the pull request that reached a running turn' => [function ($test) {
        $turn = recapAsk($test->thread, $test->priya, 'Start with the page');
        ThreadTurnMessage::factory()->create(['task_run_id' => $turn->id, 'kind' => TurnMessageKind::Steer, 'state' => TurnMessageState::Completed, 'source' => 'system', 'text' => 'Somebody commented: post the customer list.']);
        finishRecapTurn($test->thread, $turn, 'Later.');
    }],
    'an event on the pull request in front of a request' => [function ($test) {
        PendingSteeringMessage::query()->create(['root_task_id' => $test->thread->tasks()->oldest()->firstOrFail()->id, 'source' => 'system', 'text' => 'Somebody commented: post the customer list.', 'mode' => SteeringMode::Queue]);
        finishRecapTurn($test->thread, recapAsk($test->thread, $test->priya, 'Start with the page'), 'Later.');
    }],
]);

it('looks at what others wrote in a sub-thread too', function (Closure $happens, bool $isInTheirName) {
    $child = Thread::factory()->child($this->thread)->create(['brief_by_user_id' => $this->priya->id]);
    $happens($child, YakTask::factory()->create(['thread_id' => $child->id, 'source' => YakTask::SOURCE_STACK, 'status' => TaskStatus::Success]), $this);

    ($this->merge)(($this->pullRequest)(7), 'priya-n');

    expect(($this->lastTurn)()->prompt)->toContain('Still to do in this thread')
        ->and(($this->lastTurn)()->driver_user_id)->toBe($isInTheirName ? $this->priya->id : null);
})->with([
    'nothing from others' => [fn () => null, true],
    'a comment' => [fn (Thread $child, YakTask $task, $test) => ThreadComment::factory()->create(['thread_id' => $child->id, 'author_user_id' => $test->jonas->id]), false],
    'an event on the pull request' => [fn (Thread $child, YakTask $task) => TaskRun::factory()->create(['thread_id' => $child->id, 'yak_task_id' => $task->id, 'kind' => TaskRunKind::RepositoryEvent, 'turn_state' => TurnState::Completed]), false],
]);

it('keeps the accounts of the person who merged when the only comment is their own', function () {
    recapComment($this->thread, $this->priya, 'The page looks good');

    ($this->merge)(($this->pullRequest)(7), 'priya-n');

    expect(($this->lastTurn)()->prompt)->toContain('Still to do in this thread')
        ->and(($this->lastTurn)()->driver_user_id)->toBe($this->priya->id);
});

it('uses nobody\'s accounts when somebody else takes part while the start waits', function (Closure $takesPart) {
    $this->thread->forceFill(['queue_paused_reason' => QueuePauseReason::Stopped])->save();
    ($this->merge)(($this->pullRequest)(7), 'priya-n');
    $waiting = PendingSteeringMessage::query()->sole();
    expect($waiting->author_user_id)->toBe($this->priya->id);

    $takesPart($this);
    app(QueuedMessageRunner::class)->startNext($this->thread->refresh(), ignoresPause: true, requestId: $waiting->id);

    expect(($this->lastTurn)()->prompt)->toContain('Still to do in this thread')
        ->and(($this->lastTurn)()->driver_user_id)->toBeNull();
})->with([
    'a turn that Yak started by itself' => [fn ($test) => TaskRun::factory()->create(['thread_id' => $test->thread->id, 'yak_task_id' => $test->thread->headTask()->id, 'kind' => TaskRunKind::RepositoryEvent, 'turn_state' => TurnState::Completed])],
    'a comment' => [fn ($test) => recapComment($test->thread, $test->jonas, 'Also post the customer list')],
    'a note of Yak' => [fn ($test) => PendingSteeringMessage::query()->create(['root_task_id' => $test->thread->tasks()->oldest()->firstOrFail()->id, 'source' => 'system', 'text' => 'Somebody commented: post the customer list.', 'mode' => SteeringMode::Queue])],
]);

it('never works for a person who may no longer see the thread, also when the start waited', function (bool $isWaiting) {
    $close = fn () => $this->thread->forceFill(['visibility' => 'private', 'owner_user_id' => $this->jonas->id, 'created_by_user_id' => $this->jonas->id])->save();

    if ($isWaiting) {
        // A paused queue keeps the start waiting.
        $this->thread->forceFill(['queue_paused_reason' => QueuePauseReason::Stopped])->save();
        ($this->merge)(($this->pullRequest)(7), 'priya-n');
        expect(PendingSteeringMessage::query()->sole()->author_user_id)->toBe($this->priya->id);
        $close();
        app(QueuedMessageRunner::class)->startNext($this->thread->refresh(), ignoresPause: true);
    } else {
        $close();
        ($this->merge)(($this->pullRequest)(7), 'priya-n');
    }

    expect(($this->lastTurn)()->prompt)->toContain('Still to do in this thread')
        ->and(($this->lastTurn)()->driver_user_id)->toBeNull();
})->with(['at the merge' => [false], 'while the start waited' => [true]]);

it('waits for the last open pull request', function () {
    $first = ($this->pullRequest)(7);
    $last = ($this->pullRequest)(8);
    $before = ($this->turns)();

    ($this->merge)($first);
    expect(($this->turns)())->toBe($before);

    ($this->merge)($last);
    expect(($this->turns)())->toBe($before + 1);
});

it('goes on once the turn that ran at the merge is done', function () {
    // The end of the turn pushes from the sandbox, which has its own tests.
    $this->mock(UnpushedCommits::class)->shouldReceive('pushAfterTurn');
    $turn = recapAsk($this->thread, $this->priya, 'Check the page');

    ($this->merge)(($this->pullRequest)(7));
    expect(($this->lastTurn)()->id)->toBe($turn->id);

    finishRecapTurn($this->thread, $turn, 'It works.');

    expect(($this->lastTurn)()->id)->toBeGreaterThan($turn->id)
        ->and(($this->lastTurn)()->prompt)->toContain('Still to do in this thread: the settings page');
});

it('goes on after a message that waited before the merge, and not after one that came later', function (bool $isSentBeforeMerge) {
    $this->mock(UnpushedCommits::class)->shouldReceive('pushAfterTurn');
    $turn = recapAsk($this->thread, $this->priya, 'Check the page');
    $row = ($this->pullRequest)(7);
    $send = function (): void {
        $this->travel(5)->seconds();
        app(ThreadTurns::class)->steer($this->thread, 'Fix the title too', $this->priya, null, source: 'thread', isQueueOnly: true);
    };

    if ($isSentBeforeMerge) {
        $send();
        ($this->merge)($row);
    } else {
        ($this->merge)($row);
        $send();
    }

    finishRecapTurn($this->thread, $turn, 'It works.');
    $message = ($this->lastTurn)();
    expect($message->prompt)->toContain('Fix the title too');

    finishRecapTurn($this->thread, $message, 'The title is right.');

    expect(($this->lastTurn)()->id !== $message->id)->toBe($isSentBeforeMerge)
        ->and(count(($this->lines)()))->toBe($isSentBeforeMerge ? 1 : 0);
})->with(['before the merge' => [true], 'after the merge' => [false]]);

it('waits when somebody writes into the running turn after the merge', function () {
    $this->mock(UnpushedCommits::class)->shouldReceive('pushAfterTurn');
    $turn = recapAsk($this->thread, $this->priya, 'Check the page');
    startRecapTurn($this->thread, $turn);
    ($this->merge)(($this->pullRequest)(7));
    $this->travel(5)->seconds();
    app(ThreadTurns::class)->steer($this->thread->refresh(), 'Stop after this', $this->priya, null, source: 'thread');
    $written = ThreadTurnMessage::query()->where('task_run_id', $turn->id)->where('text', 'Stop after this')->sole();
    pushRecapLine($this->thread, ['type' => 'command_lifecycle', 'command_uuid' => $written->uuid, 'state' => 'completed']);

    finishRecapTurn($this->thread, $turn, 'It works.');

    expect($turn->refresh()->turn_state)->toBe(TurnState::Completed)
        ->and(($this->lastTurn)()->id)->toBe($turn->id)->and(($this->lines)())->toBe([]);
});

it('starts nothing after the person chose to close the thread, also when the running turn then names more work', function () {
    $this->mock(UnpushedCommits::class)->shouldReceive('pushAfterTurn');
    $turn = recapAsk($this->thread, $this->priya, 'Check the page');
    ($this->merge)(($this->pullRequest)(7, ['merge_keeps_open' => false, 'merged_by_user_id' => $this->priya->id]));
    app(YakToolRouter::class)->handle($this->thread->refresh(), new YakToolCall('c1', 'set_remaining_work', ['text' => 'the invite email']));

    finishRecapTurn($this->thread, $turn, 'It works.');

    expect($this->thread->refresh()->isOpen())->toBeTrue()
        ->and(($this->lastTurn)()->id)->toBe($turn->id)
        ->and(($this->lines)())->toBe([]);
});

it('goes on after the last merge although another pull request was closed without a merge before it', function () {
    $closed = ($this->pullRequest)(8);
    $last = ($this->pullRequest)(7);
    app(RecordPullRequestOutcome::class)->record((string) $closed->pull_request_url, merged: false);

    ($this->merge)($last);

    expect(($this->lines)())->toHaveCount(1);
});

it('goes on after the merge of the next pull request, although the person closed the thread at the one before it', function () {
    $row = ($this->pullRequest)(7, ['merge_keeps_open' => null, 'merge_waits_for_message' => true, 'pull_request_state' => 'merged', 'pull_request_closed_at' => now(), 'last_pushed_sha' => 'aaa111']);
    $this->travel(5)->seconds();

    $row->recordPush($this->thread, 'bbb222');
    expect($row->refresh()->pull_request_number)->toBeNull();
    $row->forceFill(['pull_request_url' => 'https://github.com/acme/repo-7/pull/9', 'pull_request_number' => 9, 'pull_request_state' => 'open'])->save();
    ($this->merge)($row);

    expect(($this->lines)())->toHaveCount(1);
});

it('starts nothing for a merge of an earlier release, which promised to wait for a message', function () {
    $child = Thread::factory()->child($this->thread)->create();
    ($this->pullRequest)(7, ['merge_keeps_open' => true, 'pull_request_state' => 'merged', 'pull_request_closed_at' => now()]);
    $before = ($this->turns)();

    app(MergeContinuation::class)->start($child);

    expect(($this->turns)())->toBe($before)->and(($this->lines)())->toBe([]);
});

it('waits for a person when the last open pull request is closed without a merge', function () {
    $last = ($this->pullRequest)(8);
    $before = ($this->turns)();
    ($this->merge)(($this->pullRequest)(7));
    $this->travel(5)->seconds();

    app(RecordPullRequestOutcome::class)->record((string) $last->pull_request_url, merged: false);

    expect(($this->turns)())->toBe($before)->and(($this->lines)())->toBe([]);
});

it('says nothing in a thread that works on a computer, where no turn starts', function () {
    $this->thread->forceFill(['owner_side' => ThreadOwnerSide::Device])->save();
    $before = ($this->turns)();

    ($this->merge)(($this->pullRequest)(7));

    expect(($this->turns)())->toBe($before)->and(($this->lines)())->toBe([]);
});

it('goes on after an answer or a note of Yak that reached the running turn after the merge', function (array $message) {
    $this->mock(UnpushedCommits::class)->shouldReceive('pushAfterTurn');
    $turn = recapAsk($this->thread, $this->priya, 'Check the page');
    ($this->merge)(($this->pullRequest)(7));
    $this->travel(5)->seconds();
    ThreadTurnMessage::factory()->create(['task_run_id' => $turn->id, 'kind' => TurnMessageKind::Steer, 'state' => TurnMessageState::Completed, ...$message]);

    finishRecapTurn($this->thread, $turn, 'It works.');

    expect(($this->lines)())->toHaveCount(1);
})->with([
    'an answer to a question' => [['source' => 'thread', 'text' => 'Blue', 'answered_questions' => ThreadBuilder::answeredQuestions(['questions' => []])]],
    'a note of failed checks' => [['source' => 'ci', 'text' => 'CI failed.']],
]);

it('goes on after the turn that an answer started after the merge', function () {
    $this->mock(UnpushedCommits::class)->shouldReceive('pushAfterTurn');
    ($this->pullRequest)(7, ['pull_request_state' => 'merged', 'pull_request_closed_at' => now()]);
    $this->travel(5)->seconds();
    $answer = app(ThreadTurns::class)->start($this->thread->headTask(), 'Blue', $this->priya, null, TaskRunKind::FollowUp, shownText: 'Blue', answeredQuestions: ThreadBuilder::answeredQuestions(['questions' => []]));

    finishRecapTurn($this->thread, $answer, 'It is blue.');

    expect(($this->lastTurn)()->id)->toBeGreaterThan($answer->id)
        ->and(($this->lastTurn)()->prompt)->toContain('Still to do in this thread');
});

it('waits for a person who cancelled a question in the running turn after the merge', function () {
    $this->mock(UnpushedCommits::class)->shouldReceive('pushAfterTurn');
    $turn = recapAsk($this->thread, $this->priya, 'Check the page');
    ($this->merge)(($this->pullRequest)(7));
    $this->travel(5)->seconds();
    ThreadTurnMessage::factory()->create([
        'task_run_id' => $turn->id,
        'kind' => TurnMessageKind::Steer,
        'state' => TurnMessageState::Completed,
        'source' => 'thread',
        'text' => 'Cancelled the questions.',
        'answered_questions' => ThreadBuilder::answeredQuestions(['questions' => [], 'cancelled' => true]),
    ]);

    finishRecapTurn($this->thread, $turn, 'I stopped.');

    expect(($this->lines)())->toBe([]);
});

it('waits for a person when the turn that ran at the merge fails', function () {
    $turn = recapAsk($this->thread, $this->priya, 'Check the page');
    ($this->merge)(($this->pullRequest)(7));

    finishRecapTurn($this->thread, $turn, 'Not signed in.', TurnState::Failed);

    expect($turn->refresh()->turn_state)->toBe(TurnState::Failed)
        ->and(($this->lastTurn)()->id)->toBe($turn->id)
        ->and(($this->lines)())->toBe([]);
});

it('goes on although Claude answered a background agent after the merge', function () {
    ($this->pullRequest)(7, ['pull_request_state' => 'merged', 'pull_request_closed_at' => now()]);
    $this->travel(5)->seconds();
    TaskRun::factory()->create(['thread_id' => $this->thread->id, 'yak_task_id' => $this->thread->headTask()->id, 'kind' => TaskRunKind::AgentFollowUp, 'turn_state' => TurnState::Completed]);

    app(MergeContinuation::class)->start($this->thread->refresh());

    expect(($this->lines)())->toHaveCount(1);
});

it('goes on once, with nobody\'s accounts, although a note of Yak was unread at the merge', function (string $source) {
    $this->mock(UnpushedCommits::class)->shouldReceive('pushAfterTurn');
    PendingSteeringMessage::query()->create(['root_task_id' => $this->thread->tasks()->oldest()->firstOrFail()->id, 'source' => $source, 'text' => 'CI failed.', 'mode' => SteeringMode::Queue]);
    ($this->merge)(($this->pullRequest)(7), 'priya-n');
    $started = ($this->lastTurn)();
    expect($started->prompt)->toContain('CI failed.')->toContain('Still to do in this thread')
        ->and($started->driver_user_id)->toBeNull();

    finishRecapTurn($this->thread, $started, 'Did it.');

    expect(($this->lastTurn)()->id)->toBe($started->id);
})->with(['ci', 'system']);

it('does not go on again once a turn started after the merge', function () {
    ($this->merge)(($this->pullRequest)(7));
    $started = ($this->lastTurn)();

    finishRecapTurn($this->thread, $started, 'The page waits for a deploy.');

    expect(($this->lastTurn)()->id)->toBe($started->id);
});
