<?php

use App\Enums\ThreadListFilter;
use App\Models\Thread;
use App\Models\ThreadStar;
use App\Models\User;
use App\Services\Threads\ThreadList;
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

it('sends the viewer\'s grouping and collapsed groups with the list', function () {
    $owner = User::factory()->create(['thread_list_grouping' => 'date', 'thread_list_collapsed' => ['state:merged']]);

    expect(ThreadList::for($owner))->toMatchArray(['grouping' => 'date', 'collapsedGroups' => ['state:merged']]);
});
