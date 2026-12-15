<?php

use App\Jobs\Middleware\LimitsConcurrentSetups;
use App\Models\Repository;

function makeSetupJobDouble(string $repo): object
{
    return new class($repo)
    {
        public int $releaseCalls = 0;

        public ?int $releaseDelay = null;

        public object $task;

        public function __construct(string $repo)
        {
            $this->task = (object) ['repo' => $repo];
        }

        public function release(int $delay = 0): void
        {
            $this->releaseCalls++;
            $this->releaseDelay = $delay;
        }
    };
}

function runLimitedSetup(object $job): bool
{
    $ran = false;
    (new LimitsConcurrentSetups)->handle($job, function () use (&$ran): void {
        $ran = true;
    });

    return $ran;
}

test('a setup runs while fewer than two other repositories are being set up', function () {
    Repository::factory()->create(['slug' => 'acme/one', 'setup_status' => 'running']);
    Repository::factory()->create(['slug' => 'acme/waiting', 'setup_status' => 'pending']);
    $job = makeSetupJobDouble('acme/waiting');

    expect(runLimitedSetup($job))->toBeTrue()->and($job->releaseCalls)->toBe(0);
});

test('a setup is released with a delay while two other repositories are being set up', function () {
    Repository::factory()->create(['slug' => 'acme/one', 'setup_status' => 'running']);
    Repository::factory()->create(['slug' => 'acme/two', 'setup_status' => 'running']);
    Repository::factory()->create(['slug' => 'acme/waiting', 'setup_status' => 'pending']);
    $job = makeSetupJobDouble('acme/waiting');

    expect(runLimitedSetup($job))->toBeFalse()
        ->and($job->releaseCalls)->toBe(1)
        ->and($job->releaseDelay)->toBe(LimitsConcurrentSetups::RELEASE_DELAY_SECONDS);
});

test('the repository of the job itself does not count against the limit', function () {
    Repository::factory()->create(['slug' => 'acme/one', 'setup_status' => 'running']);
    Repository::factory()->create(['slug' => 'acme/self', 'setup_status' => 'running']);

    expect(runLimitedSetup(makeSetupJobDouble('acme/self')))->toBeTrue();
});
