<?php

use App\Enums\ThreadListFilter;
use App\Http\Resources\AppThreadListData;
use App\Models\ActionRun;
use App\Models\Thread;
use App\Models\User;
use App\Services\Remote\ActionRuns;
use App\Services\Threads\ThreadList;

function closingListIds(User $user): array
{
    $list = ThreadList::for($user, withSidebarExtras: true);

    return array_merge(array_column($list['needsYou'], 'id'), array_column($list['threads'], 'id'));
}

test('a thread whose close is queued leaves the open list at once', function () {
    $owner = User::factory()->create();
    $closing = Thread::factory()->create(['created_by_user_id' => $owner->id, 'owner_user_id' => $owner->id]);
    $other = Thread::factory()->create(['created_by_user_id' => $owner->id, 'owner_user_id' => $owner->id]);

    ActionRuns::start($closing, 'thread.close', $owner);

    expect(closingListIds($owner))->toBe([$other->public_id]);
});

test('a thread comes back to the open list when its close fails or goes stale', function (Closure $end) {
    $owner = User::factory()->create();
    $thread = Thread::factory()->create(['created_by_user_id' => $owner->id, 'owner_user_id' => $owner->id]);
    $run = ActionRuns::start($thread, 'thread.close', $owner);

    $end($run);

    expect(closingListIds($owner))->toBe([$thread->public_id]);
})->with([
    'failed' => [fn (ActionRun $run) => $run->fail('Yak could not save the work.')],
    'stale' => [fn (ActionRun $run) => $run->forceFill(['heartbeat_at' => now()->subSeconds(ActionRun::staleAfterSeconds('thread.close') + 5)])->save()],
]);

test('the apps still list a closing thread, as closing', function () {
    $owner = User::factory()->create();
    $thread = Thread::factory()->create(['created_by_user_id' => $owner->id, 'owner_user_id' => $owner->id]);
    ActionRuns::start($thread, 'thread.close', $owner);

    $rows = [...AppThreadListData::for($owner, ThreadListFilter::Mine, null)['needsYou'], ...AppThreadListData::for($owner, ThreadListFilter::Mine, null)['threads']];
    $row = collect($rows)->firstWhere('id', $thread->public_id);

    expect($row)->not->toBeNull()->and($row['status'])->toBe('closing');
});
