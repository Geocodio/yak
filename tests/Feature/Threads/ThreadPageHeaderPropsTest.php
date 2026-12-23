<?php

use App\Enums\TurnState;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadDiff;
use App\Models\ThreadDiffRepository;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\ThreadPublishGuard;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(fn () => $this->withoutVite());

it('gives the header its diff totals and pull request', function () {
    $thread = Thread::factory()->create();
    ThreadDiff::factory()->create(['thread_id' => $thread->id, 'files_count' => 2, 'additions' => 30, 'deletions' => 5]);
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'pull_request_url' => 'https://github.com/acme/app/pull/12', 'pull_request_number' => 12]);

    $this->actingAs(User::factory()->create())->get("/threads/{$thread->public_id}")->assertInertia(fn (Assert $page) => $page
        ->where('diffTotals', ['additions' => 30, 'deletions' => 5, 'filesCount' => 2])
        ->where('pullRequest', ['number' => 12, 'url' => 'https://github.com/acme/app/pull/12', 'state' => 'open'])
        ->where('brief', null));
});

it('counts the PR-bound repositories in the header totals', function () {
    $thread = Thread::factory()->create();
    $diff = ThreadDiff::factory()->create(['thread_id' => $thread->id, 'files_count' => 2, 'additions' => 30, 'deletions' => 5]);
    ThreadDiffRepository::factory()->create(['thread_diff_id' => $diff->id, 'files_count' => 1, 'additions' => 4, 'deletions' => 2]);
    ThreadDiffRepository::factory()->create(['thread_diff_id' => $diff->id, 'repo' => 'acme/scratch', 'is_throwaway' => true, 'files_count' => 3, 'additions' => 50, 'deletions' => 50]);

    $this->actingAs(User::factory()->create())->get("/threads/{$thread->public_id}")->assertInertia(fn (Assert $page) => $page
        ->where('diffTotals', ['additions' => 34, 'deletions' => 7, 'filesCount' => 6]));
});

it('gives a thread without a diff or pull request null header props', function () {
    $thread = Thread::factory()->create();

    $this->actingAs(User::factory()->create())->get("/threads/{$thread->public_id}")->assertInertia(fn (Assert $page) => $page
        ->where('diffTotals', null)
        ->where('pullRequest', null));
});

it('says when a pull request would be empty', function (?int $files, bool $hasThrowaway, bool $isEmpty) {
    $thread = Thread::factory()->create();
    $diff = $files === null ? null : ThreadDiff::factory()->create(['thread_id' => $thread->id, 'files_count' => $files, 'additions' => 0, 'deletions' => 0]);

    if ($hasThrowaway) {
        ThreadDiffRepository::factory()->create(['thread_diff_id' => $diff->id, 'is_throwaway' => true, 'files_count' => 3]);
    }

    $this->actingAs(User::factory()->create())->get("/threads/{$thread->public_id}")->assertInertia(fn (Assert $page) => $isEmpty
        ? $page->where('thread.hasNothingToPublish', true)
        : $page->missing('thread.hasNothingToPublish'));
})->with([
    'no diff yet' => [null, false, false],
    'an empty diff' => [0, false, true],
    'only throwaway files' => [0, true, true],
    'a change without lines, such as an image' => [1, false, false],
]);

it('does not call a pull request empty by a diff from before the last turn', function (TurnState $state, int $capturedAfterSeconds, bool $isEmpty) {
    $this->freezeSecond();
    $thread = Thread::factory()->create();
    $turn = ['yak_task_id' => YakTask::factory()->create(['thread_id' => $thread->id])->id, 'thread_id' => $thread->id];
    TaskRun::factory()->create([...$turn, 'turn_state' => TurnState::Completed, 'finished_at' => now()->subHour()]);
    TaskRun::factory()->create([...$turn, 'turn_state' => $state, 'finished_at' => $state === TurnState::Running ? null : now()->subMinute()]);
    ThreadDiff::factory()->create(['thread_id' => $thread->id, 'files_count' => 0, 'captured_at' => now()->subMinute()->addSeconds($capturedAfterSeconds)]);

    $this->actingAs(User::factory()->create())->get("/threads/{$thread->public_id}")->assertInertia(fn (Assert $page) => $isEmpty
        ? $page->where('thread.hasNothingToPublish', true)
        : $page->missing('thread.hasNothingToPublish'));
})->with([
    'the last turn is not stored yet' => [TurnState::Completed, -30, false],
    'the last turn failed and was not stored' => [TurnState::Failed, -30, false],
    'stored in the second the turn ended' => [TurnState::Completed, 0, true],
    'stored after the last turn' => [TurnState::Completed, 5, true],
    'a new turn still runs' => [TurnState::Running, -30, true],
]);

it('keeps the button of a private main thread whose sub-thread has commits that wait for the owner', function () {
    $owner = User::factory()->create();
    $thread = Thread::factory()->private($owner)->create();
    Thread::factory()->child($thread)->create(['unpushed_commits_error' => ThreadPublishGuard::HELD_MESSAGE]);
    ThreadDiff::factory()->create(['thread_id' => $thread->id, 'files_count' => 0, 'additions' => 0, 'deletions' => 0]);

    $this->actingAs($owner)->get("/threads/{$thread->public_id}")->assertInertia(fn (Assert $page) => $page->missing('thread.hasNothingToPublish'));
});

it('gives a sub-thread its brief', function () {
    $parent = Thread::factory()->create();
    $child = Thread::factory()->child($parent)->create(['brief' => 'Build the client.', 'model' => 'sonnet', 'branch' => 'yak/p/child']);

    $this->actingAs(User::factory()->create())->get("/threads/{$child->public_id}")->assertInertia(fn (Assert $page) => $page
        ->where('brief.text', 'Build the client.')
        ->where('brief.kind', $child->kind->value)
        ->where('brief.model', 'sonnet')
        ->where('brief.branch', 'yak/p/child')
        ->has('brief.startedAt'));
});

it('gives the page catalog labels for model ids and aliases', function () {
    $thread = Thread::factory()->create();

    $this->actingAs(User::factory()->create())->get("/threads/{$thread->public_id}")->assertInertia(fn (Assert $page) => $page
        ->where('modelLabels.claude-sonnet-5-6', 'Sonnet 5.6')
        ->where('modelLabels.sonnet', 'Sonnet 5.6'));
});

it('gives the pull request its state', function (?string $stored, string $expected) {
    $thread = Thread::factory()->create();
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'pull_request_url' => 'https://github.com/acme/app/pull/12', 'pull_request_number' => 12, 'pull_request_state' => $stored]);

    $this->actingAs(User::factory()->create())->get("/threads/{$thread->public_id}")->assertInertia(fn (Assert $page) => $page
        ->where('pullRequest.state', $expected));
})->with([[null, 'open'], ['open', 'open'], ['merged', 'merged'], ['closed', 'closed']]);
