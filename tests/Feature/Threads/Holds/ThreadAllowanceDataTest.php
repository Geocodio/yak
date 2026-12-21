<?php

use App\Models\Repository;
use App\Models\StepHold;
use App\Models\Thread;
use App\Models\ThreadAllowance;
use App\Models\User;
use App\Services\CoOwner\GitHubWriteAccess;
use App\Services\Remote\RemoteRead;
use Illuminate\Support\Facades\Http;

/**
 * Dana's thread with one held step and three allowances: one active, one removed and one a new session ended.
 *
 * @return array{Thread, User, array{active: ThreadAllowance, removed: ThreadAllowance, ended: ThreadAllowance}}
 */
function allowanceWorld(?string $access): array
{
    Http::preventStrayRequests();
    $repository = Repository::factory()->create();
    $dana = User::factory()->create(['github_id' => 601, 'name' => 'Dana Park']);
    $thread = Thread::factory()->create(['repo' => $repository->slug, 'owner_user_id' => $dana->id, 'created_by_user_id' => $dana->id]);

    if ($access !== null) {
        RemoteRead::put(GitHubWriteAccess::readKey($repository, $dana), $access);
    }

    StepHold::factory()->create(['thread_id' => $thread->id]);

    return [$thread, $dana, [
        'active' => ThreadAllowance::factory()->create(['thread_id' => $thread->id, 'scope' => 'push to yak/fix-ci', 'user_id' => $dana->id]),
        'removed' => ThreadAllowance::factory()->create(['thread_id' => $thread->id, 'scope' => 'comment on pull requests', 'user_id' => $dana->id, 'removed_at' => now(), 'removed_by_user_id' => $dana->id]),
        'ended' => ThreadAllowance::factory()->create(['thread_id' => $thread->id, 'scope' => 'call 203.0.113.7', 'user_id' => $dana->id, 'ended_at' => now()]),
    ]];
}

it('lists only the active allowances, and the ended ones apart for the new session row', function () {
    [$thread, $dana, $allowances] = allowanceWorld('write');

    $this->actingAs($dana)->get(route('threads.show', $thread))->assertInertia(fn ($page) => $page
        ->has('allowances', 1)
        ->where('allowances.0.id', $allowances['active']->public_id)
        ->where('allowances.0.scope', 'push to yak/fix-ci')
        ->where('allowances.0.by.firstName', 'Dana')
        ->has('endedAllowances', 1)
        ->where('endedAllowances.0.id', $allowances['ended']->public_id)
        ->where('endedAllowances.0.scope', 'call 203.0.113.7'));
});

it('lets only a viewer with cached write access remove an allowance', function (?string $access, bool $canRemove) {
    [$thread, $dana] = allowanceWorld($access);

    $this->actingAs($dana)->get(route('threads.show', $thread))->assertInertia(fn ($page) => $page->where('allowances.0.canRemove', $canRemove));
})->with([
    'write access' => ['write', true],
    'read access' => ['read', false],
    'a cold cache' => [null, false],
]);

it('sends no allowances for a thread that never held a step', function () {
    [$thread, $dana] = allowanceWorld('write');
    StepHold::query()->where('thread_id', $thread->id)->delete();

    $this->actingAs($dana)->get(route('threads.show', $thread))->assertInertia(fn ($page) => $page->where('allowances', [])->where('endedAllowances', []));
});
