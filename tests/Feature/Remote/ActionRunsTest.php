<?php

use App\Http\Resources\ActionRunData;
use App\Models\ActionRun;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Services\Remote\ActionRuns;

it('returns the pending run instead of starting a second one', function (): void {
    $thread = Thread::factory()->create();
    $user = User::factory()->create();

    $first = ActionRuns::start($thread, 'close', $user);
    $second = ActionRuns::start($thread, 'close', $user);

    expect($second->id)->toBe($first->id)->and(ActionRun::count())->toBe(1);
    expect(ActionRuns::start($thread, 'open-pull-request', $user)->id)->not->toBe($first->id);
});

it('moves a run through done and failed and bumps the thread revision', function (): void {
    $thread = Thread::factory()->create();
    $before = (int) $thread->fresh()->page_revision;

    $run = ActionRuns::start($thread, 'close');
    $run->succeed(['url' => 'https://example.test/1']);

    expect(ActionRunData::for($run->fresh()))->toMatchArray(['status' => 'done', 'result' => ['url' => 'https://example.test/1']])
        ->and($thread->fresh()->page_revision)->toBeGreaterThan($before);

    $next = ActionRuns::start($thread, 'close');
    expect($next->id)->not->toBe($run->id);
    $next->fail('GitHub said no.');

    expect(ActionRunData::for($next->fresh()))->toMatchArray(['status' => 'failed', 'message' => 'GitHub said no.'])
        ->and(ActionRuns::latest($thread, 'close')->id)->toBe($next->id);
});

it('reports a pending run silent for two minutes as failed, and starts a fresh one', function (): void {
    $repository = Repository::factory()->create();
    $run = ActionRuns::start($repository, 'migrate');

    $this->travel(119)->seconds();
    expect(ActionRunData::for($run->fresh())['status'])->toBe('pending');

    $run->heartbeat('Still going');
    $this->travel(121)->seconds();
    $data = ActionRunData::for($run->fresh());
    expect($data['status'])->toBe('failed')->and($data['message'])->toBe('Yak stopped hearing from this job. Try again.');

    expect(ActionRuns::start($repository, 'migrate')->id)->not->toBe($run->id);
});

it('returns the latest run of each kind, matching a prefix with a star', function (): void {
    $repository = Repository::factory()->create();
    ActionRuns::start($repository, 'migrate-config')->succeed();
    $first = ActionRuns::start($repository, 'review-pr:7');
    $first->fail('x');
    $second = ActionRuns::start($repository, 'review-pr:7');
    ActionRuns::start($repository, 'review-pr:8');

    $runs = ActionRunData::forKinds($repository, ['migrate-config', 'review-pr:*']);

    expect(array_keys($runs))->toBe(['migrate-config', 'review-pr:7', 'review-pr:8'])
        ->and($runs['review-pr:7']['id'])->toBe($second->id);
});
