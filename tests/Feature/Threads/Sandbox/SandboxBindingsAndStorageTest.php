<?php

use App\Enums\RestoreStepName;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRestoreStep;
use App\Providers\ThreadSandboxServiceProvider;
use App\Services\SessionStore\SessionSync;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Contracts\SessionFileSync;
use App\Services\Threads\IncusThreadSandboxManager;
use App\Services\Threads\SessionSyncAdapter;
use Illuminate\Container\Container;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

test('the provider binds the Incus manager and the session adapter, which forwards both directions', function () {
    $container = new Container;
    (new ThreadSandboxServiceProvider($container))->register();
    $thread = new Thread;
    $sync = $this->mock(SessionSync::class);
    $sync->shouldReceive('syncFromSandbox')->once()->with($thread);
    $sync->shouldReceive('restoreIntoSandbox')->once()->with($thread);

    (new SessionSyncAdapter)->syncFromSandbox($thread);
    (new SessionSyncAdapter)->restoreIntoSandbox($thread);

    expect($container->make(SandboxManager::class))->toBeInstanceOf(IncusThreadSandboxManager::class)
        ->and($container->make(SessionFileSync::class))->toBeInstanceOf(SessionSyncAdapter::class);
});

test('repository build credentials are encrypted at rest and hidden from arrays', function () {
    $repository = Repository::factory()->create(['build_credentials' => ['NPM_TOKEN' => 'secret-value']]);

    expect(DB::table('repositories')->where('id', $repository->id)->value('build_credentials'))->not->toContain('secret-value')
        ->and($repository->fresh()->build_credentials)->toBe(['NPM_TOKEN' => 'secret-value'])
        ->and($repository->fresh()->toArray())->not->toHaveKey('build_credentials');
});

test('a thread has one restore row for each step', function () {
    $thread = Thread::factory()->create();
    ThreadRestoreStep::factory()->for($thread)->create(['step' => RestoreStepName::CheckoutBranch, 'position' => 2]);

    expect(fn () => ThreadRestoreStep::factory()->for($thread)->failed()->create(['step' => RestoreStepName::CheckoutBranch, 'position' => 2]))
        ->toThrow(UniqueConstraintViolationException::class);
});
