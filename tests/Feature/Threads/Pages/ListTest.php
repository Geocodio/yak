<?php

use App\Enums\RepositoryPermission;
use App\Enums\TaskStatus;
use App\Enums\ThreadListFilter;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\ThreadStar;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\ThreadList;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

it('keeps a star personal, pinned above every group, until it is toggled off', function () {
    $this->withoutVite();
    [$ana, $ben] = User::factory()->count(2)->create();
    $old = Thread::factory()->create(['created_by_user_id' => $ana->id, 'last_activity_at' => now()->subDays(20)]);
    $new = Thread::factory()->create(['created_by_user_id' => $ana->id, 'last_activity_at' => now()]);

    $this->actingAs($ana)->post(route('threads.star', $old))->assertRedirect();

    $list = ThreadList::for($ana);
    expect(array_column($list['starred'], 'id'))->toBe([$old->public_id])
        ->and($list['starred'][0]['isStarred'])->toBeTrue()
        ->and(array_column($list['threads'], 'id'))->toBe([$new->public_id])
        ->and(ThreadList::for($ben, ThreadListFilter::Everyone)['starred'])->toBe([]);

    $this->get(route('threads.show', $old))->assertInertia(fn (Assert $page) => $page->where('thread.isStarred', true));
    $this->actingAs($ben)->get(route('threads.show', $old))->assertInertia(fn (Assert $page) => $page->where('thread.isStarred', false));
    $this->actingAs($ana)->post(route('threads.star', $old))->assertRedirect();

    expect(ThreadStar::query()->count())->toBe(0);

    $private = Thread::factory()->private($ana)->create();
    $this->actingAs($ben)->post(route('threads.star', $private))->assertNotFound();

    expect(ThreadStar::query()->count())->toBe(0);
});

it('moves closed threads to the Closed filter, which stays reachable', function () {
    $user = User::factory()->create();
    $closed = Thread::factory()->closed()->create(['created_by_user_id' => $user->id]);

    expect(ThreadList::for($user))->toMatchArray(['threads' => [], 'hasAnyThreads' => true]);

    $open = Thread::factory()->create();
    $filtered = ThreadList::for($user, ThreadListFilter::Closed);

    expect(array_column(ThreadList::for($user, ThreadListFilter::Everyone)['threads'], 'id'))->toBe([$open->public_id])
        ->and(array_column($filtered['threads'], 'id'))->toBe([$closed->public_id])
        ->and($filtered['threads'][0]['status'])->toBe('closed')
        ->and($filtered['needsYou'])->toBe([]);
});

it('lists no private thread of others and no thread in a repository the viewer cannot open', function () {
    askGitHubWhoOpensRepositories();
    [$owner, $viewer] = User::factory()->count(2)->create();
    $open = Repository::factory()->create(['slug' => 'acme/open']);
    $closed = Repository::factory()->create(['slug' => 'acme/closed']);
    letOpen($open, RepositoryPermission::Write, $owner, $viewer);
    letOpen($closed, RepositoryPermission::Write, $owner);
    $team = Thread::factory()->create(['repo' => 'acme/open']);
    Thread::factory()->private($owner)->create(['repo' => 'acme/open']);
    $shared = Thread::factory()->private($owner)->create(['repo' => 'acme/open']);
    $shared->shares()->create(['user_id' => $viewer->id]);
    Thread::factory()->create(['repo' => 'acme/closed']);

    $ids = array_column(ThreadList::for($viewer, ThreadListFilter::Everyone)['threads'], 'id');

    expect($ids)->toEqualCanonicalizing([$team->public_id, $shared->public_id]);
});

it('sends the viewer\'s grouping and collapsed groups with the list', function () {
    $owner = User::factory()->create(['thread_list_grouping' => 'date', 'thread_list_collapsed' => ['state:merged']]);

    expect(ThreadList::for($owner))->toMatchArray(['grouping' => 'date', 'collapsedGroups' => ['state:merged']]);
});

/** A thread with a starter, repository, pull request, task and sub-thread of its own. */
function listedThread(int $number): Thread
{
    $thread = Thread::factory()->create(['repo' => "acme/row-{$number}", 'created_by_user_id' => User::factory()->create()->id]);
    ThreadRepository::factory()->for($thread)->withPullRequest($number)->create(['repo' => $thread->repo]);
    YakTask::factory()->create(['thread_id' => $thread->id, 'status' => TaskStatus::Success]);
    Thread::factory()->child($thread)->create(['created_by_user_id' => User::factory()->create()->id]);

    return $thread;
}

it('builds the list with the same queries for one row as for four', function () {
    $viewer = User::factory()->create();
    $count = function () use ($viewer): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        ThreadList::for($viewer, ThreadListFilter::Everyone);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    listedThread(1);
    $one = $count();

    array_map(listedThread(...), [2, 3, 4]);

    expect($count())->toBe($one)
        ->and(ThreadList::for($viewer, ThreadListFilter::Everyone)['threads'])->toHaveCount(4);
});
