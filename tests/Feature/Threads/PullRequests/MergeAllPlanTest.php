<?php

use App\Enums\TaskStatus;
use App\Http\Resources\ThreadReviewsData;
use App\Jobs\Threads\MergeAllPullRequestsJob;
use App\Jobs\Threads\RetryRepositoryCiJob;
use App\Models\ArmedMerge;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadPlan;
use App\Models\ThreadPlanPart;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\PullRequests\MergeAllPlan;
use App\Services\Threads\PullRequests\MergeOrder;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/*
 * A main thread with sub-threads in its own repository: which of their pull requests "Merge all" takes, and that the main
 * thread can merge them.
 */
beforeEach(function () {
    Http::preventStrayRequests();
    Queue::fake();
    $this->person = User::factory()->withGitHub()->create(['github_access_token' => 'gho_person']);
    Repository::factory()->create(['slug' => 'acme/app', 'github_full_name' => 'acme/app', 'pr_review_enabled' => false]);
    $this->root = Thread::factory()->create(['repo' => 'acme/app', 'owner_user_id' => $this->person->id, 'created_by_user_id' => $this->person->id]);
    $this->plan = ThreadPlan::factory()->create(['thread_id' => $this->root->id]);
});

/**
 * A part of the plan with a sub-thread and, with a number, its open pull request.
 *
 * @param  list<string>  $mergeAfter
 * @param  array<string, mixed>  $pullRequest
 */
function mergePart(string $key, ?int $number, array $mergeAfter = [], array $pullRequest = []): ?ThreadRepository
{
    $position = ThreadPlanPart::query()->count() + 1;
    $child = Thread::factory()->create(['repo' => 'acme/app', 'parent_thread_id' => test()->root->id, 'root_thread_id' => test()->root->id, 'opens_pull_request' => true]);
    ThreadPlanPart::factory()->create(['thread_plan_id' => test()->plan->id, 'key' => $key, 'name' => ucfirst($key), 'position' => $position, 'merge_after' => $mergeAfter, 'child_thread_id' => $child->id]);

    return $number === null ? null : ThreadRepository::factory()->for($child)->withPullRequest($number)->create([
        'repo' => 'acme/app', 'pull_request_head_sha' => "abc123de{$number}", 'pull_request_mergeable_state' => 'clean', 'ci_status' => 'passing', 'merge_position' => $position, ...$pullRequest,
    ]);
}

/** @return array<int, string> "merges", "stays" or what it waits for, by pull request number */
function mergeAllWords(string $reviewKey = 'ready', ?Thread $thread = null): array
{
    $thread ??= test()->root;
    $rows = app(MergeOrder::class)->forMenu($thread);
    $plan = app(MergeAllPlan::class)->for($thread, $rows, $rows->mapWithKeys(fn (ThreadRepository $row): array => [$row->id => $reviewKey])->all());

    return $rows->filter(fn (ThreadRepository $row): bool => isset($plan[$row->id]))->mapWithKeys(fn (ThreadRepository $row): array => [$row->pull_request_number => $plan[$row->id]['isIncluded'] ? 'merges' : ($plan[$row->id]['waitsFor'] ?? 'stays')])->all();
}

it('holds back only what the plan merges after a pull request that is not ready', function () {
    mergePart('api', 1);
    mergePart('table', 2, [], ['ci_status' => 'failing']);
    mergePart('page', 3, ['table']);
    mergePart('docs', 4, ['page']);
    mergePart('menu', 5, ['api']);

    expect(mergeAllWords())->toBe([1 => 'merges', 2 => 'stays', 3 => '#2', 4 => '#3', 5 => 'merges']);
});

it('waits for a part without a pull request yet, and not for one that merged', function () {
    mergePart('api', 1, [], ['pull_request_state' => 'merged']);
    mergePart('table', null);
    mergePart('page', 3, ['table']);
    mergePart('docs', 4, ['api']);

    expect(mergeAllWords())->toBe([3 => 'Table', 4 => 'merges']);
});

it('knows on the page of a sub-thread whether the part before it merged', function () {
    $api = mergePart('api', 1);
    $page = mergePart('page', 2, ['api']);
    expect(mergeAllWords(thread: $page->thread))->toBe([2 => '#1']);

    $api->forceFill(['pull_request_state' => 'merged'])->save();
    expect(mergeAllWords(thread: $page->thread))->toBe([2 => 'merges']);
});

it('does not wait for a part that finished without a pull request', function () {
    mergePart('api', null);
    mergePart('page', 2, ['api']);
    $child = ThreadPlanPart::query()->where('key', 'api')->sole()->childThread;
    YakTask::factory()->create(['thread_id' => $child->id, 'repo' => 'acme/app', 'status' => TaskStatus::Running]);
    expect(mergeAllWords())->toBe([2 => 'Api']);

    $child->tasks()->update(['status' => TaskStatus::Success]);
    expect(mergeAllWords())->toBe([2 => 'merges']);
});

it('holds back one with a reason for its place in the order when no plan says what comes first', function () {
    mergePart('api', 1, [], ['ci_status' => 'failing']);
    mergePart('page', 2, [], ['merge_reason' => 'It calls the new endpoint.']);
    mergePart('docs', 3);
    $this->plan->parts()->delete();

    expect(mergeAllWords())->toBe([1 => 'stays', 2 => '#1', 3 => 'merges']);
});

it('says which open pull requests come before one, and none for one that merges by itself', function () {
    $rows = [mergePart('api', 1), mergePart('table', 2, ['api']), mergePart('page', 3, ['table']), mergePart('docs', 4)];
    $menu = $this->actingAs($this->person)->getJson(route('threads.pull-requests.show', $this->root))->json('pullRequests');

    expect(array_map(fn (array $row): array => $row['mergeAll']['mergesAfter'], $menu))->toBe([[], [$rows[0]->id], [$rows[1]->id, $rows[0]->id], []]);
});

it('takes only what passed Yak\'s review, where the repository wants one', function (string $reviewKey, string $word) {
    mergePart('api', 1);

    expect(mergeAllWords($reviewKey))->toBe([1 => $word]);
})->with([['ready', 'merges'], ['off', 'merges'], ['skipped', 'merges'], ['reviewed', 'stays'], ['not_reviewed', 'stays'], ['needs_you', 'stays'], ['reviewing', 'stays']]);

it('tells the page of a main thread how many merge together, and leaves it out below two', function () {
    mergePart('api', 1);
    mergePart('table', 2, [], ['pull_request_is_draft' => true]);
    expect(ThreadReviewsData::for($this->root, $this->person))->not->toHaveKey('mergeAll');

    $last = mergePart('docs', 4);
    expect(ThreadReviewsData::for($this->root, $this->person)['mergeAll'])->toBe(['numbers' => [1, 4], 'openCount' => 3])
        ->and(ThreadReviewsData::for($last->thread, $this->person))->not->toHaveKey('mergeAll');
});

it('keeps the parts that merge after a merged one in the bar', function () {
    mergePart('api', 1, [], ['pull_request_state' => 'merged']);
    mergePart('table', 2, ['api']);
    mergePart('docs', 3, ['api']);

    expect(ThreadReviewsData::for($this->root, $this->person)['mergeAll'])->toBe(['numbers' => [2, 3], 'openCount' => 2]);
});

it('merges, arms and lists the pull request of a sub-thread in the same repository from the main thread', function () {
    $first = mergePart('api', 1);
    $second = mergePart('docs', 2);
    $this->actingAs($this->person);

    $this->getJson(route('threads.pull-requests.show', $this->root))->assertOk()
        ->assertJsonPath('pullRequests.*.number', [1, 2])
        ->assertJsonPath('pullRequests.0.mergeAll', ['isIncluded' => true, 'waitsFor' => null, 'mergesAfter' => []])
        ->assertJsonPath('afterMerge.otherOpenPullRequests', 0);
    $this->postJson(route('threads.pull-requests.merge', ['thread' => $this->root, 'row' => $first->id]), ['head_sha' => $first->pull_request_head_sha])->assertStatus(202);
    $this->postJson(route('threads.pull-requests.merge-all', $this->root), ['heads' => [(string) $first->id => $first->pull_request_head_sha, (string) $second->id => $second->pull_request_head_sha]])->assertStatus(202);
    Queue::assertPushed(MergeAllPullRequestsJob::class);

    // The sub-thread works on it, so the merge waits there and Yak addresses there what stops it.
    $this->postJson(route('threads.pull-requests.armed-merge.store', ['thread' => $this->root, 'row' => $second->id]), ['head_sha' => $second->pull_request_head_sha])->assertCreated();
    expect(ArmedMerge::query()->sole()->thread_id)->toBe($second->thread_id);
});

it('fixes the checks of a sub-thread\'s pull request in that sub-thread', function () {
    $row = mergePart('api', 1, [], ['ci_status' => 'failing', 'ci_checks' => [['name' => 'tests', 'state' => 'failing']]]);

    $this->actingAs($this->person)->postJson(route('threads.pull-requests.fix', ['thread' => $this->root, 'repository' => $row->id]))->assertStatus(202);
    Queue::assertPushed(RetryRepositoryCiJob::class);
});
