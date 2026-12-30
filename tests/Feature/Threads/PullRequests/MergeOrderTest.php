<?php

use App\Jobs\Threads\RefreshSiblingBlocksJob;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Threads\PullRequests\MergeOrder;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

function orderedThread(): array
{
    $thread = Thread::factory()->create();
    $a = ThreadRepository::factory()->for($thread)->withPullRequest(1)->create(['repo' => 'acme/a']);
    $b = ThreadRepository::factory()->for($thread)->changes()->withPullRequest(2)->create(['repo' => 'acme/b']);
    $c = ThreadRepository::factory()->for($thread)->changes()->create(['repo' => 'acme/c']);
    ThreadRepository::factory()->for($thread)->context()->create(['repo' => 'acme/d']);

    return [$thread, $a, $b, $c];
}

it('defaults to open order and skips rows without a pull request', function () {
    [$thread, $a, $b] = orderedThread();
    $order = app(MergeOrder::class);

    $order->assignDefault($thread);

    expect($order->forThread($thread)->pluck('id')->all())->toBe([$a->id, $b->id])
        ->and($a->refresh()->merge_position)->toBe(1)->and($b->refresh()->merge_position)->toBe(2);
});

it('leaves a sub-thread of the same repository out of the set, and gives it a set of its own', function (bool $hasOtherRepository) {
    $root = Thread::factory()->create(['repo' => 'acme/a']);
    $inRoot = ThreadRepository::factory()->for($root)->withPullRequest(1)->create(['repo' => 'acme/a']);
    $same = Thread::factory()->create(['repo' => 'acme/a', 'parent_thread_id' => $root->id, 'root_thread_id' => $root->id]);
    $inSame = ThreadRepository::factory()->for($same)->withPullRequest(2)->create(['repo' => 'acme/a']);
    $set = [$inRoot->id];

    if ($hasOtherRepository) {
        $other = Thread::factory()->create(['repo' => 'acme/b', 'parent_thread_id' => $root->id, 'root_thread_id' => $root->id]);
        $set[] = ThreadRepository::factory()->for($other)->withPullRequest(3)->create(['repo' => 'acme/b'])->id;
    }

    expect(app(MergeOrder::class)->forThread($root)->pluck('id')->all())->toBe($set)
        ->and(app(MergeOrder::class)->forThread($same)->pluck('id')->all())->toBe([$inSame->id])
        ->and(app(MergeOrder::class)->forMenu($root)->pluck('id')->all())->toEqualCanonicalizing([...$set, $inSame->id])
        ->and(app(MergeOrder::class)->forMenu($same)->pluck('id')->all())->toBe([$inSame->id]);
})->with(['alone' => false, 'beside another repository' => true]);

it('lists a pull request that a sub-thread shares with its main thread once, and saves an order of the whole menu', function () {
    Queue::fake();
    $root = Thread::factory()->create(['repo' => 'acme/a']);
    $own = ThreadRepository::factory()->for($root)->withPullRequest(1)->create(['repo' => 'acme/a']);
    $child = fn (): Thread => Thread::factory()->create(['repo' => 'acme/a', 'parent_thread_id' => $root->id, 'root_thread_id' => $root->id]);
    ThreadRepository::factory()->for($child())->withPullRequest(1)->create(['repo' => 'acme/a', 'pull_request_url' => $own->pull_request_url]);
    $other = ThreadRepository::factory()->for($child())->withPullRequest(2)->create(['repo' => 'acme/a']);

    app(MergeOrder::class)->set($root, [$other->id, $own->id]);

    expect(app(MergeOrder::class)->forMenu($root)->pluck('id')->all())->toBe([$other->id, $own->id]);
});

it('rejects missing, duplicate or foreign ids without writing', function (array $ids) {
    Queue::fake();
    [$thread, $a, $b] = orderedThread();
    $foreign = ThreadRepository::factory()->withPullRequest(5)->create()->id;
    $ids = array_map(fn ($id) => match ($id) {
        'a' => $a->id, 'b' => $b->id, default => $foreign
    }, $ids);

    expect(fn () => app(MergeOrder::class)->set($thread, $ids))->toThrow(ValidationException::class);
    expect($a->refresh()->merge_position)->toBeNull();
    Queue::assertNothingPushed();
})->with([[['a']], [['a', 'a']], [['a', 'x']]]);

it('rewrites positions and dispatches the refresh job', function () {
    Queue::fake();
    [$thread, $a, $b] = orderedThread();

    app(MergeOrder::class)->set($thread, [$b->id, $a->id]);

    expect($b->refresh()->merge_position)->toBe(1)->and($a->refresh()->merge_position)->toBe(2);
    Queue::assertPushed(RefreshSiblingBlocksJob::class, fn ($job) => $job->threadId === $thread->id);
});

it('refuses an order of more than 50 ids with a session error on order', function () {
    [$thread] = orderedThread();
    $owner = User::factory()->create();
    $thread->update(['owner_user_id' => $owner->id]);

    $this->actingAs($owner)->putJson("/threads/{$thread->public_id}/pull-requests/order", ['order' => range(1, 51)])
        ->assertStatus(422)->assertJsonValidationErrors('order');
});
