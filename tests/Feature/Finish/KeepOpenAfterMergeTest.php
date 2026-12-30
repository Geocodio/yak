<?php

use App\Actions\RecordPullRequestOutcome;
use App\DataTransferObjects\YakToolCall;
use App\DataTransferObjects\YakToolResult;
use App\Enums\RepositoryRole;
use App\Enums\TaskStatus;
use App\Enums\ThreadStatus;
use App\Enums\TurnState;
use App\Jobs\Threads\RefreshSiblingBlocksJob;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use App\Services\Threads\PullRequests\ThreadPullRequestsPanel;
use App\Services\Threads\ThreadFamilyWork;
use App\Services\Threads\ThreadReopener;
use App\Services\Threads\YakToolRouter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    // The text about related pull requests goes to GitHub, and has its own tests.
    Queue::fake([RefreshSiblingBlocksJob::class]);
});

/** @param array<string, mixed> $attributes */
function mergingPullRequest(Thread $thread, int $number, array $attributes = []): ThreadRepository
{
    return ThreadRepository::factory()->withPullRequest($number)->create(['thread_id' => $thread->id, 'repo' => "acme/repo-{$number}", 'role' => RepositoryRole::Primary, ...$attributes]);
}

function callSetRemainingWork(Thread $thread, mixed $text): YakToolResult
{
    return app(YakToolRouter::class)->handle($thread, new YakToolCall('c1', 'set_remaining_work', ['text' => $text]));
}

it('decides after the last merge whether the family closes', function (?string $remainingWork, ?bool $choice, ThreadStatus $expected) {
    $root = Thread::factory()->create(['remaining_work' => $remainingWork]);
    $child = Thread::factory()->child($root)->create();
    $row = mergingPullRequest($child, 7, ['merge_keeps_open' => $choice]);

    app(RecordPullRequestOutcome::class)->record($row->pull_request_url, merged: true);

    expect($root->refresh()->status)->toBe($expected)->and($child->refresh()->status)->toBe($expected);
})->with([
    'nothing left, merged on GitHub' => [null, null, ThreadStatus::Closed],
    'more to do, merged on GitHub' => ['the docs', null, ThreadStatus::Open],
    'more to do, but the person closes it' => ['the docs', false, ThreadStatus::Closed],
    'nothing left, but the person keeps it' => [null, true, ThreadStatus::Open],
]);

it('follows the choice of the last merge, not of an earlier one', function () {
    $thread = Thread::factory()->create();
    $last = mergingPullRequest($thread, 7);
    // The later row merged first, so the order of the rows does not give the answer.
    mergingPullRequest($thread, 8, ['merge_keeps_open' => true, 'pull_request_state' => 'merged', 'pull_request_closed_at' => now()->subHour()]);

    app(RecordPullRequestOutcome::class)->record($last->pull_request_url, merged: true);

    expect($thread->refresh()->status)->toBe(ThreadStatus::Closed);
});

it('records what is still to do, and clears it', function () {
    $thread = Thread::factory()->create();

    expect(callSetRemainingWork($thread, "  the settings page\n and the docs ")->isError)->toBeFalse()
        ->and($thread->refresh()->remaining_work)->toBe('the settings page and the docs')
        ->and(callSetRemainingWork($thread, ' ')->isError)->toBeFalse()
        ->and($thread->refresh()->remaining_work)->toBeNull();
});

it('refuses the record without a text, and from a sub-thread', function () {
    $root = Thread::factory()->create(['remaining_work' => 'the docs']);
    $child = Thread::factory()->child($root)->create();

    expect(callSetRemainingWork($root, null)->isError)->toBeTrue()
        ->and(callSetRemainingWork($child, 'more')->isError)->toBeTrue()
        ->and($root->refresh()->remaining_work)->toBe('the docs')
        ->and($child->refresh()->remaining_work)->toBeNull();
});

it('tells the menu what is left, and what holds the thread open besides its own pull requests', function () {
    $root = Thread::factory()->create(['remaining_work' => 'the docs']);
    $row = mergingPullRequest($root, 7);
    // Its task still waits for CI: a merge ends that wait, so it does not hold the thread.
    YakTask::factory()->create(['thread_id' => $root->id, 'status' => TaskStatus::AwaitingCi, 'pr_url' => $row->pull_request_url, 'pr_number' => 7]);
    $panel = fn (Thread $thread): array => app(ThreadPullRequestsPanel::class)->build($thread->refresh(), null)['afterMerge'];

    expect($panel($root))->toBe(['remainingWork' => 'the docs', 'staysOpenBecause' => null, 'otherOpenPullRequests' => 0]);

    // The menu of the main thread lists the pull request of a sub-thread in its own repository; the menu of that sub-thread lists only its own.
    $child = Thread::factory()->child($root)->create(['repo' => $root->repo]);
    mergingPullRequest($child, 8);

    expect($panel($root))->toMatchArray(['staysOpenBecause' => null, 'otherOpenPullRequests' => 0])
        ->and($panel($child))->toMatchArray(['staysOpenBecause' => 'A pull request is still open.', 'otherOpenPullRequests' => 1]);
});

it('does not count the review fix turn that the merge stops as work that holds the thread open', function () {
    $thread = Thread::factory()->create();
    $row = mergingPullRequest($thread, 7);
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'status' => TaskStatus::Running, 'pr_url' => $row->pull_request_url, 'pr_number' => 7]);
    $fixTurn = TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $task->id, 'turn_state' => TurnState::Running]);
    $reason = fn (): ?string => app(ThreadPullRequestsPanel::class)->build($thread->refresh(), null)['afterMerge']['staysOpenBecause'];

    expect($reason())->toBe('A turn is running or waits for its start.');

    $row->forceFill(['review_fix_run_id' => $fixTurn->id])->save();

    expect($reason())->toBeNull();
});

it('keeps a reopened thread open for work named after the person closed it, and closes it again without such work', function (?string $named, ThreadStatus $expected) {
    $thread = Thread::factory()->create(['remaining_work' => 'the docs']);
    $row = mergingPullRequest($thread, 7, ['merge_keeps_open' => false]);
    app(RecordPullRequestOutcome::class)->record($row->pull_request_url, merged: true);
    expect($thread->refresh()->status)->toBe(ThreadStatus::Closed);

    app(ThreadReopener::class)->reopen($thread, isByReply: true);

    if ($named !== null) {
        callSetRemainingWork($thread, $named);
    }

    $thread->forceFill(['last_activity_at' => now()->subHours(25)])->save();
    $this->artisan('threads:close-quiet-replies')->assertSuccessful();

    expect($thread->refresh()->status)->toBe($expected);
})->with([
    'new work' => ['the settings page', ThreadStatus::Open],
    'nothing new' => [null, ThreadStatus::Closed],
]);

it('keeps the choice to close of a merge that is under way when the agent names work', function () {
    $thread = Thread::factory()->create();
    $row = mergingPullRequest($thread, 7, ['merge_keeps_open' => false]);

    callSetRemainingWork($thread, 'the docs');

    expect($row->refresh()->merge_keeps_open)->toBeFalse();
});

it('asks the database no more often for a thread with more sub-threads', function () {
    $root = Thread::factory()->create();
    YakTask::factory()->create(['thread_id' => $root->id, 'status' => TaskStatus::Success]);
    $addSubThreads = fn (int $count) => Thread::factory()->child($root)->count($count)->create()->each(fn (Thread $child) => YakTask::factory()->create(['thread_id' => $child->id, 'status' => TaskStatus::Success]));
    $queries = function () use ($root): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        expect(app(ThreadFamilyWork::class)->reasonToStayOpen($root->fresh()))->toBeNull();

        return count(DB::getQueryLog());
    };

    $addSubThreads(1);
    $withOne = $queries();
    $addSubThreads(4);

    expect($queries())->toBe($withOne);
});
