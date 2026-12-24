<?php

use App\Http\Resources\ActionRunData;
use App\Jobs\Settings\RunSkillActionJob;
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

it('reports a pending run silent for two and a half minutes as failed, and starts a fresh one', function (): void {
    // The heartbeat is stored in whole seconds, so a second that passes during the test would use up the one-second margin.
    $this->freezeSecond();

    $repository = Repository::factory()->create();
    $run = ActionRuns::start($repository, 'migrate');

    $this->travel(149)->seconds();
    expect(ActionRunData::for($run->fresh())['status'])->toBe('pending');

    $run->heartbeat('Still going');
    $this->travel(151)->seconds();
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

it('leaves a run that already ended as it ended, however late its job reports', function (): void {
    $repository = Repository::factory()->create();
    $run = ActionRuns::start($repository, 'migrate');
    $run->fail('Yak stopped hearing from this job. Try again.');

    $late = ActionRun::query()->findOrFail($run->id);
    $late->heartbeat('Still going');
    $late->succeed(['url' => 'https://example.test/1']);

    expect($run->fresh())->status->toBe('failed')->message->toBe('Yak stopped hearing from this job. Try again.')->result->toBeNull();

    $done = ActionRuns::start($repository, 'migrate');
    $done->succeed(['n' => 1]);
    ActionRun::query()->findOrFail($done->id)->fail('late');

    expect($done->fresh())->status->toBe('done')->result->toBe(['n' => 1]);
});

it('waits for the timeout of a long job before it calls its run stale, so a retry joins the job', function (string $kind, int $silentSeconds, bool $isStale): void {
    $user = User::factory()->create();
    $run = ActionRuns::start($user, $kind, $user);

    $this->travel($silentSeconds)->seconds();

    expect($run->fresh()->isStale())->toBe($isStale)
        ->and(ActionRuns::start($user, $kind, $user)->id === $run->id)->toBe(! $isStale);
})->with([
    'close, inside its 10 minute timeout' => ['thread.close', 600, false],
    'close, past its timeout' => ['thread.close', 640, true],
    'open pull request' => ['pull-request.open', 600, false],
    'co-owner decision' => ['co-owner.approve:u1:t2', 600, false],
    'skill action' => ['skills.install:foo', 320, false],
    'skill action, past its timeout' => ['skills.install:foo', 340, true],
    'claude account check' => ['claude-account.validate:3', 170, false],
    'claude account removal' => ['claude-account.delete:3', 140, false],
    'a short job' => ['github.connect', 140, false],
    'a short job, long silent' => ['github.connect', 160, true],
]);

it('queues the job of startAndDispatch once, however many times the button is pressed', function (): void {
    $thread = Thread::factory()->create();
    $user = User::factory()->create();
    $dispatched = [];

    foreach ([1, 2, 3] as $press) {
        ActionRuns::startAndDispatch($thread, 'thread.close', $user, function (ActionRun $run) use (&$dispatched): void {
            $dispatched[] = $run->id;
        });
    }

    expect($dispatched)->toHaveCount(1)->and(ActionRun::count())->toBe(1);
});

it('stores the kind of an action on a long marketplace name', function (): void {
    $user = User::factory()->create();
    $kind = RunSkillActionJob::runKind('marketplace-remove', str_repeat('m', 300));
    $run = ActionRuns::start($user, $kind, $user);

    expect(strlen($kind))->toBeGreaterThan(64)->toBeLessThanOrEqual(191)
        ->and($run->fresh()->kind)->toBe($kind);
});

it('prunes runs older than thirty days', function (): void {
    $repository = Repository::factory()->create();
    $old = ActionRuns::start($repository, 'migrate');
    $old->forceFill(['created_at' => now()->subDays(31)])->save();
    $recent = ActionRuns::start($repository, 'other');

    $this->artisan('model:prune', ['--model' => [ActionRun::class]])->assertSuccessful();

    expect(ActionRun::pluck('id')->all())->toBe([$recent->id]);
});
