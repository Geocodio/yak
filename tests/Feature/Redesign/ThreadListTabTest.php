<?php

use App\Http\Resources\Redesign\ThreadListTab;
use App\Models\Thread;
use App\Models\User;

it('the open thread decides the tab', function () {
    $viewer = User::factory()->create();
    $mine = Thread::factory()->create(['created_by_user_id' => $viewer->id]);
    $theirs = Thread::factory()->create(['created_by_user_id' => User::factory()->create()->id]);
    $closed = Thread::factory()->create(['created_by_user_id' => $viewer->id, 'status' => 'closed']);

    expect(ThreadListTab::for($mine, $viewer))->toBe('mine')
        ->and(ThreadListTab::for($theirs, $viewer))->toBe('everyone')
        ->and(ThreadListTab::for($closed, $viewer))->toBe('closed');
});

it('a sub-thread is found under the tab of its main thread', function () {
    $viewer = User::factory()->create();
    $root = Thread::factory()->create(['created_by_user_id' => $viewer->id]);
    $child = Thread::factory()->child($root)->create(['created_by_user_id' => null]);
    $strangersRoot = Thread::factory()->create(['created_by_user_id' => User::factory()->create()->id]);
    $strangersChild = Thread::factory()->child($strangersRoot)->create(['created_by_user_id' => $viewer->id]);

    expect(ThreadListTab::for($child, $viewer))->toBe('mine')
        ->and(ThreadListTab::for($strangersChild, $viewer))->toBe('everyone');
});
