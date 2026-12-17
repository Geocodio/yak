<?php

use App\Jobs\Middleware\PausesDuringDrain;
use App\Models\Thread;
use App\Models\YakTask;
use Illuminate\Support\Facades\Cache;

function makePausesDuringDrainJobDouble(): object
{
    return new class
    {
        public int $releaseCalls = 0;

        public ?int $releaseDelay = null;

        public ?YakTask $task = null;

        public function release(int $delay = 0): void
        {
            $this->releaseCalls++;
            $this->releaseDelay = $delay;
        }
    };
}

test('passes through when drain flag is not set', function () {
    Cache::forget(PausesDuringDrain::CACHE_KEY);

    $called = false;
    $job = makePausesDuringDrainJobDouble();

    (new PausesDuringDrain)->handle($job, function () use (&$called) {
        $called = true;
    });

    expect($called)->toBeTrue()
        ->and($job->releaseCalls)->toBe(0);
});

test('releases job with delay when drain flag is set', function () {
    Cache::put(PausesDuringDrain::CACHE_KEY, true, now()->addMinutes(10));

    $called = false;
    $job = makePausesDuringDrainJobDouble();

    (new PausesDuringDrain)->handle($job, function () use (&$called) {
        $called = true;
    });

    expect($called)->toBeFalse()
        ->and($job->releaseCalls)->toBe(1)
        ->and($job->releaseDelay)->toBe(PausesDuringDrain::RELEASE_DELAY_SECONDS);
});

test('passes through when drain flag is set but job cannot be released', function () {
    Cache::put(PausesDuringDrain::CACHE_KEY, true, now()->addMinutes(10));

    $called = false;
    $jobWithoutRelease = new class
    {
        // intentionally has no release() method
    };

    (new PausesDuringDrain)->handle($jobWithoutRelease, function () use (&$called) {
        $called = true;
    });

    expect($called)->toBeTrue();
});

test('while one-shot tasks drain, a thread job runs and a one-shot job waits', function (bool $isThreadTask, bool $runs) {
    Cache::put(PausesDuringDrain::CACHE_KEY, PausesDuringDrain::ONE_SHOTS, now()->addMinutes(10));

    $job = makePausesDuringDrainJobDouble();
    $job->task = YakTask::factory()->create(['thread_id' => $isThreadTask ? Thread::factory()->create()->id : null]);
    $called = false;

    (new PausesDuringDrain)->handle($job, function () use (&$called) {
        $called = true;
    });

    expect($called)->toBe($runs)
        ->and($job->releaseCalls)->toBe($runs ? 0 : 1);
})->with([
    'thread task' => [true, true],
    'one-shot task' => [false, false],
]);

test('in the last step of a drain every job waits, a thread job too', function () {
    Cache::put(PausesDuringDrain::CACHE_KEY, PausesDuringDrain::ALL, now()->addMinutes(10));

    $job = makePausesDuringDrainJobDouble();
    $job->task = YakTask::factory()->create(['thread_id' => Thread::factory()->create()->id]);
    $called = false;

    (new PausesDuringDrain)->handle($job, function () use (&$called) {
        $called = true;
    });

    expect($called)->toBeFalse()
        ->and($job->releaseCalls)->toBe(1);
});

test('a flag set by an older drain holds a thread job too', function () {
    Cache::put(PausesDuringDrain::CACHE_KEY, true, now()->addMinutes(10));

    $job = makePausesDuringDrainJobDouble();
    $job->task = YakTask::factory()->create(['thread_id' => Thread::factory()->create()->id]);
    $called = false;

    (new PausesDuringDrain)->handle($job, function () use (&$called) {
        $called = true;
    });

    expect($called)->toBeFalse()
        ->and($job->releaseCalls)->toBe(1);
});
