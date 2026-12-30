<?php

use App\Jobs\Threads\RefreshSiblingBlocksJob;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Services\Threads\PullRequests\MergeOrder;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

function threadToOrder(): array
{
    $thread = Thread::factory()->create();
    $first = ThreadRepository::factory()->for($thread)->withPullRequest(1)->create(['repo' => 'acme/a']);
    $second = ThreadRepository::factory()->for($thread)->changes()->withPullRequest(2)->create(['repo' => 'acme/b']);

    return [$thread, $first, $second];
}

it('orders by opening, without rows that have no pull request or are context', function () {
    [$thread, $first, $second] = threadToOrder();
    ThreadRepository::factory()->for($thread)->changes()->create(['repo' => 'acme/c']);
    ThreadRepository::factory()->for($thread)->context()->withPullRequest(3)->create(['repo' => 'acme/d']);

    app(MergeOrder::class)->assignDefault($thread);

    expect(app(MergeOrder::class)->forThread($thread)->pluck('id')->all())->toBe([$first->id, $second->id])
        ->and([$first->refresh()->merge_position, $second->refresh()->merge_position])->toBe([1, 2])
        ->and(ThreadRepository::query()->openPullRequests()->whereKey($first->id)->exists())->toBeTrue();

    $first->forceFill(['pull_request_state' => 'merged'])->save();

    expect(ThreadRepository::query()->openPullRequests()->whereKey($first->id)->exists())->toBeFalse();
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

it('rejects missing, repeated or foreign rows without writing', function () {
    Queue::fake();
    [$thread, $first] = threadToOrder();
    $foreign = ThreadRepository::factory()->withPullRequest(5)->create()->id;

    foreach ([[$first->id], [$first->id, $first->id], [$first->id, $foreign]] as $ids) {
        expect(fn () => app(MergeOrder::class)->set($thread, $ids))->toThrow(ValidationException::class);
    }

    expect($first->refresh()->merge_position)->toBeNull();
    Queue::assertNotPushed(RefreshSiblingBlocksJob::class);
});
