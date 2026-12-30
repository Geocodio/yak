<?php

use App\Events\ThreadEventBroadcast;
use App\Jobs\Threads\CheckArmedMergeJob;
use App\Models\ArmedMerge;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Remote\RemoteRead;
use App\Services\Threads\PullRequests\ArmedMerges;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../../Support/MergeRuleHelpers.php';

beforeEach(function () {
    freezeTestClock();
    Event::fake([ThreadEventBroadcast::class]);
    Queue::fake();
    $this->notice = mergeRuleNotice();
    RemoteRead::put('merge-settings:acme/api', ['squash' => true, 'merge' => true, 'rebase' => true, 'deletesBranchOnMerge' => false]);
});

/** Another merge of the same pull request as the one of the world. */
function mergeRuleOther(array $world, array $attributes = []): ArmedMerge
{
    return ArmedMerge::factory()->create([...$world['armed']->only(['thread_id', 'thread_repository_id', 'repo', 'pull_request_number', 'user_id']), ...$attributes]);
}

function mergeRuleArm(array $world, array $arguments = []): ArmedMerge
{
    return app(ArmedMerges::class)->arm(...[...['thread' => $world['thread'], 'row' => $world['row'], 'user' => $world['user'], 'headSha' => 'abc123', 'method' => null, 'source' => 'menu'], ...$arguments]);
}

it('arms a merge, announces it, and queues its first check', function () {
    $world = mergeRuleWorld(['state' => 'merged'], ['merge_keeps_open' => true]);
    $world['row']->update(['merged_by_user_id' => $world['user']->id]);
    $world['user']->forceFill(['last_merge_method' => 'rebase'])->save();

    $armed = mergeRuleArm($world, ['source' => 'thread', 'tellsOnly' => true]);

    expect($armed->fresh())->state->toBe('armed')->source->toBe('thread')->tells_only->toBeTrue()->method->toBe('rebase')->head_sha->toBe('abc123')
        ->waits_for_push_from->toBeNull()->waits_for_review->toBeFalse()->keeps_open->toBeNull()
        ->and($armed->armed_at->equalTo(now()))->toBeTrue()
        ->and($world['row']->fresh())->merge_keeps_open->toBeNull()->merged_by_user_id->toBeNull()
        ->and($world['armed']->fresh()->state)->toBe('merged')
        ->and(ThreadEvent::query()->where('type', 'armed_merge')->count())->toBe(1);
    Queue::assertPushed(CheckArmedMergeJob::class, fn (CheckArmedMergeJob $job): bool => $job->armedMergeId === $armed->id);
});

it('waits for the push after the head the row knows, and takes over the wait for the review only then', function (?string $headSha, ?string $waitsFor, bool $waitsForReview) {
    $world = mergeRuleWorld(['waits_for_review' => true]);

    expect(mergeRuleArm($world, ['headSha' => $headSha, 'method' => 'merge']))->waits_for_push_from->toBe($waitsFor)->waits_for_review->toBe($waitsForReview)->method->toBe('merge');
})->with([
    'the next push' => [null, 'abc123', true],
    'a seen head' => ['abc123', null, false],
]);

it('keeps the choice for the thread of the merge it replaces unless the person chose again', function (?bool $before, ?bool $now, ?bool $expected) {
    $world = mergeRuleWorld(['keeps_open' => $before]);

    expect(mergeRuleArm($world, ['keepsOpen' => $now])->keeps_open)->toBe($expected);
})->with([
    'kept open' => [true, null, true],
    'closes' => [false, null, false],
    'chosen again' => [true, false, false],
]);

it('replaces the own merges and the ones asked for in the thread of the pull request', function () {
    $world = mergeRuleWorld(['state' => 'held']);
    $colleague = User::factory()->create()->id;
    $elsewhere = Thread::factory()->create()->id;
    $mine = mergeRuleOther($world, ['thread_id' => $elsewhere, 'state' => 'paused']);
    $here = mergeRuleOther($world, ['user_id' => $colleague]);
    $theirs = mergeRuleOther($world, ['thread_id' => $elsewhere, 'user_id' => $colleague]);
    $otherNumber = mergeRuleOther($world, ['thread_repository_id' => null, 'pull_request_number' => 8]);

    mergeRuleArm($world);

    foreach ([$world['armed'], $mine, $here] as $replaced) {
        expect($replaced->fresh())->state->toBe('cancelled')->reason->toBe('replaced')->resolved_by_user_id->toBe($world['user']->id);
    }
    expect($theirs->fresh()->state)->toBe('armed')->and($otherNumber->fresh()->state)->toBe('armed');
    $this->notice->shouldNotHaveReceived('send');
});

it('leaves other people and the row alone when the pull request is not one of the thread', function () {
    $world = mergeRuleWorld(row: ['merge_keeps_open' => true]);
    $colleague = mergeRuleOther($world, ['user_id' => User::factory()->create()->id]);

    mergeRuleArm($world, ['thread' => Thread::factory()->create()]);

    expect($colleague->fresh()->state)->toBe('armed')->and($world['row']->fresh()->merge_keeps_open)->toBeTrue();
});

it('counts the pull request of a sub-thread in another repository as one of the main thread', function () {
    $world = mergeRuleWorld(row: ['merge_keeps_open' => true]);
    $root = Thread::factory()->create(['repo' => 'acme/web']);
    $world['thread']->update(['parent_thread_id' => $root->id, 'root_thread_id' => $root->id]);
    $colleague = mergeRuleOther($world, ['user_id' => User::factory()->create()->id]);

    $armed = mergeRuleArm($world, ['thread' => $root]);

    expect($colleague->fresh()->state)->toBe('cancelled')
        ->and($world['row']->fresh()->merge_keeps_open)->toBeNull()
        ->and($armed->fresh()->isOutside())->toBeFalse();
});

it('arms a merge of a pull request that no thread holds without saving its row', function () {
    $world = mergeRuleWorld();
    $rows = ThreadRepository::query()->count();

    $armed = mergeRuleArm($world, ['row' => ArmedMerge::rowWithoutThread('acme/api', 9), 'headSha' => null]);

    expect($armed)->thread_repository_id->toBeNull()->pull_request_number->toBe(9)->and(ThreadRepository::query()->count())->toBe($rows);
});

it('cancels for the person who asks, only while the merge is still open', function (string $state, string $expected) {
    $world = mergeRuleWorld(['state' => $state]);

    app(ArmedMerges::class)->cancel($world['armed'], $world['user']);

    expect($world['armed']->fresh())->state->toBe($expected)
        ->resolved_by_user_id->toBe($expected === $state ? null : $world['user']->id)
        ->reason->toBe($expected === $state ? null : 'by_person')
        ->and(ThreadEvent::query()->where('type', 'armed_merge')->count())->toBe($expected === $state ? 0 : 1);
    $this->notice->shouldNotHaveReceived('send');
})->with([
    ['armed', 'cancelled'], ['paused', 'cancelled'], ['held', 'cancelled'], ['merged', 'merged'], ['failed', 'failed'],
]);

it('finds the open merges that a thread or a person asked for', function () {
    $world = mergeRuleWorld();
    $stranger = User::factory()->create()->id;
    $elsewhere = Thread::factory()->create()->id;
    $sameThread = mergeRuleOther($world, ['user_id' => $stranger, 'thread_repository_id' => null]);
    $samePerson = mergeRuleOther($world, ['thread_id' => $elsewhere, 'repo' => null, 'pull_request_number' => null, 'state' => 'held']);
    mergeRuleOther($world, ['thread_id' => $elsewhere, 'user_id' => $stranger]);
    mergeRuleOther($world, ['state' => 'merged']);

    $found = app(ArmedMerges::class)->askedBy($world['row'], $world['thread'], $world['user']);

    expect($found->pluck('id')->sort()->values()->all())->toBe([$world['armed']->id, $sameThread->id, $samePerson->id]);
});

it('matches a pull request that no thread holds by its repository and number alone', function () {
    $world = mergeRuleWorld(['thread_repository_id' => null]);
    mergeRuleOther($world, ['pull_request_number' => 8]);

    $found = app(ArmedMerges::class)->askedBy(ArmedMerge::rowWithoutThread('acme/api', 7), $world['thread'], $world['user']);

    expect($found->pluck('id')->all())->toBe([$world['armed']->id]);
});

it('cancels every merge of a pull request and names the person only on the ones of this row', function () {
    $world = mergeRuleWorld();
    $unlinked = mergeRuleOther($world, ['thread_repository_id' => null]);

    expect(app(ArmedMerges::class)->cancelAll($world['row'], $world['user']))->toBe(2)
        ->and($world['armed']->fresh())->state->toBe('cancelled')->resolved_by_user_id->toBe($world['user']->id)
        ->and($unlinked->fresh())->state->toBe('cancelled')->resolved_by_user_id->toBeNull();
    $this->notice->shouldNotHaveReceived('send');
});

it('ends the stopped merges of an ended pull request and checks the waiting one', function (bool $isMerged, string $reason) {
    $world = mergeRuleWorld();
    $paused = mergeRuleOther($world, ['state' => 'paused']);
    $held = mergeRuleOther($world, ['state' => 'held']);
    $failed = mergeRuleOther($world, ['state' => 'failed']);
    $elsewhere = mergeRuleOther($world, ['thread_repository_id' => null, 'state' => 'held']);

    app(ArmedMerges::class)->pullRequestEnded($world['row'], $isMerged);

    expect($paused->fresh())->state->toBe('cancelled')->reason->toBe($reason)
        ->and($held->fresh())->state->toBe('cancelled')->reason->toBe($reason)
        ->and($world['armed']->fresh()->state)->toBe('armed')
        ->and($failed->fresh()->state)->toBe('failed')
        ->and($elsewhere->fresh()->state)->toBe('held');
    Queue::assertPushed(CheckArmedMergeJob::class, 1);
    Queue::assertPushed(CheckArmedMergeJob::class, fn (CheckArmedMergeJob $job): bool => $job->armedMergeId === $world['armed']->id);
    $this->notice->shouldNotHaveReceived('send');
})->with([[true, 'merged_elsewhere'], [false, 'closed']]);

it('ends the stopped merges of an ended pull request that no thread holds, under its GitHub name', function (string $slug) {
    if ($slug !== 'acme/api') {
        Repository::factory()->create(['slug' => $slug, 'github_full_name' => 'acme/api']);
    }
    $world = mergeRuleWorld(['thread_repository_id' => null, 'state' => 'paused', 'repo' => $slug]);
    $linked = mergeRuleOther($world, ['thread_repository_id' => $world['row']->id]);
    $linked->update(['state' => 'held']);
    $otherNumber = mergeRuleOther($world, ['pull_request_number' => 8, 'state' => 'paused']);

    app(ArmedMerges::class)->pullRequestWithoutThreadEnded('acme/api', 7, false);

    expect($world['armed']->fresh())->state->toBe('cancelled')->reason->toBe('closed')
        ->and($linked->fresh()->state)->toBe('held')
        ->and($otherNumber->fresh()->state)->toBe('paused');
})->with(['known by a slug' => ['acme-api'], 'unknown to Yak' => ['acme/api']]);

it('tells the person about every stop that they did not make themselves', function (string $state, ?string $reason, bool $isTold, bool $notify) {
    ['armed' => $armed, 'user' => $user] = mergeRuleWorld();

    app(ArmedMerges::class)->move($armed, $state, $reason, ['a' => 'b'], $user, $notify);

    expect($armed->fresh())->state->toBe($state)->reason->toBe($reason)->detail->toBe(['a' => 'b'])->resolved_by_user_id->toBe($user->id)
        ->and($armed->resolved_at === null)->toBe($state === 'armed');
    $isTold ? $this->notice->shouldHaveReceived('send')->once() : $this->notice->shouldNotHaveReceived('send');
})->with([
    ['paused', 'comment', true, true],
    ['held', 'draft', true, true],
    ['merged', 'merged', true, true],
    ['failed', 'refused', true, true],
    ['cancelled', 'expired', true, true],
    ['cancelled', 'ready', true, true],
    ['cancelled', 'closed', false, true],
    ['armed', null, false, true],
    ['held', 'draft', false, false],
]);

it('pins to a head, counting comments from now only for a pull request that a thread holds', function (bool $isHeld) {
    ['armed' => $armed] = mergeRuleWorld(['head_sha' => null, 'waits_for_push_from' => 'old', 'armed_at' => now()->subHour(), ...($isHeld ? [] : ['thread_repository_id' => null])]);

    app(ArmedMerges::class)->pin($armed, 'fff999');

    expect($armed->fresh())->head_sha->toBe('fff999')->waits_for_push_from->toBeNull()
        ->and($armed->armed_at->equalTo($isHeld ? now() : now()->subHour()))->toBeTrue()
        ->and(ThreadEvent::query()->where('type', 'armed_merge')->count())->toBe(1);
})->with([true, false]);

it('queues a check of the waiting merges of the named rows only', function () {
    $world = mergeRuleWorld();
    mergeRuleOther($world, ['state' => 'paused']);
    mergeRuleOther($world, ['thread_repository_id' => null]);

    app(ArmedMerges::class)->nudge([]);
    Queue::assertNothingPushed();

    app(ArmedMerges::class)->nudge([$world['row']]);
    Queue::assertPushed(CheckArmedMergeJob::class, 1);
    Queue::assertPushed(CheckArmedMergeJob::class, fn (CheckArmedMergeJob $job): bool => $job->armedMergeId === $world['armed']->id);
});

it('shows on a row the newest open merge of its thread, else the newest from another', function () {
    $world = mergeRuleWorld();
    $elsewhere = Thread::factory()->create()->id;
    $own = mergeRuleOther($world, ['state' => 'held']);
    mergeRuleOther($world, ['thread_id' => $elsewhere]);
    mergeRuleOther($world, ['state' => 'merged']);
    $second = ThreadRepository::factory()->for($world['thread'])->withPullRequest(8)->create(['repo' => 'acme/web']);
    mergeRuleOther($world, ['thread_id' => $elsewhere, 'thread_repository_id' => $second->id]);
    $newestOutside = mergeRuleOther($world, ['thread_id' => $elsewhere, 'thread_repository_id' => $second->id]);

    $shown = app(ArmedMerges::class)->openFor([$world['row']->id, $second->id]);

    expect($shown[$world['row']->id]->id)->toBe($own->id)->and($shown[$second->id]->id)->toBe($newestOutside->id)->and($shown)->toHaveCount(2);
    expect(app(ArmedMerges::class)->openFor([$second->id])->keys()->all())->toBe([$second->id]);
});

it('publishes to the asking thread and refreshes the page of the thread that holds the pull request', function () {
    $world = mergeRuleWorld();
    $asking = Thread::factory()->create();
    $world['armed']->update(['thread_id' => $asking->id]);
    $revisions = fn (): array => [$asking->fresh()->page_revision, $world['thread']->fresh()->page_revision];
    $before = $revisions();

    app(ArmedMerges::class)->publish($world['armed']->fresh());

    expect(ThreadEvent::query()->where('type', 'armed_merge')->pluck('thread_id')->all())->toBe([$asking->id])
        ->and($revisions()[0])->toBeGreaterThan($before[0])
        ->and($revisions()[1])->toBeGreaterThan($before[1]);

    // The thread that holds the pull request and asked for the merge hears of it once, as the asking thread above.
    $perPublish = $revisions()[0] - $before[0];
    $world['armed']->update(['thread_id' => $world['thread']->id]);
    $held = $revisions()[1];

    app(ArmedMerges::class)->publish($world['armed']->fresh());

    expect($revisions()[1] - $held)->toBe($perPublish);
});
