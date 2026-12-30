<?php

use App\Enums\TemplateCopyStatus;
use App\Jobs\Sandboxes\CopyTemplateToServerJob;
use App\Jobs\Sandboxes\DeleteTemplateCopyJob;
use App\Models\ActionRun;
use App\Models\Repository;
use App\Models\SandboxTemplateCopy;
use App\Services\Remote\ActionRuns;
use App\Services\Sandboxes\SandboxServers;
use App\Services\Sandboxes\TemplateCopies;
use App\Services\Sandboxes\TemplateTransfer;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Process\Exception\ProcessTimedOutException as SymfonyProcessTimedOutException;
use Symfony\Component\Process\Process as SymfonyProcess;

beforeEach(function (): void {
    Process::preventStrayProcesses();
    $this->freezeSecond();
    transferServerAnswers(true);
});

function transferServerAnswers(bool $isReachable): void
{
    test()->partialMock(SandboxServers::class)->shouldReceive('isReachable')->andReturn($isReachable);
}

/**
 * Records each command and its time limit. `$answer` may return a result for a command.
 *
 * @param  ?Closure(string): mixed  $answer
 */
function fakeTransferIncus(?Closure $answer = null): ArrayObject
{
    $ran = new ArrayObject;

    Process::fake(function (PendingProcess $process) use ($ran, $answer) {
        $ran[] = [$process->command, $process->timeout];

        return $answer?->__invoke(implode(' ', $process->command)) ?? Process::result();
    });

    return $ran;
}

function pendingTransferCopy(array $attributes = []): SandboxTemplateCopy
{
    $repository = Repository::query()->where('slug', 'app')->first()
        ?? Repository::factory()->create(['slug' => 'app', 'sandbox_snapshot' => 'yak-tpl-app/ready-v2']);

    return SandboxTemplateCopy::factory()->create([
        'repository_id' => $repository->id,
        'source' => 'yak-tpl-app/ready-v2',
        'version' => '2',
        'container' => TemplateCopies::containerName('yak-tpl-app', '2', $repository->id),
        ...$attributes,
    ]);
}

function runTransferCopyJob(SandboxTemplateCopy $copy, ?ActionRun $run = null): void
{
    app()->call([new CopyTemplateToServerJob($copy->id, $run?->id), 'handle']);
}

/** @return array{array<int, string>, int} */
function transferDelete(SandboxTemplateCopy $copy, int $seconds = 60): array
{
    return [['incus', 'delete', "runner-1:{$copy->container}", '--force'], $seconds];
}

test('a copy removes what is there, copies and takes the snapshot', function (): void {
    $ran = fakeTransferIncus(fn (string $command) => str_contains($command, ' delete ') ? Process::result(errorOutput: 'Error: Instance not found', exitCode: 1) : null);
    $copy = pendingTransferCopy(['error' => 'old']);
    $run = ActionRuns::start($copy, 'template-copy');

    runTransferCopyJob($copy, $run);

    $target = "runner-1:{$copy->container}";

    expect($ran->getArrayCopy())->toBe([
        transferDelete($copy),
        [['incus', 'copy', 'yak-tpl-app/ready-v2', $target, '--mode=push'], 660],
        [['incus', 'snapshot', 'create', $target, 'ready'], 30],
    ])
        ->and($copy->refresh()->status)->toBe(TemplateCopyStatus::Ready)
        ->and($copy->ready_at)->not->toBeNull()
        ->and($copy->started_at)->not->toBeNull()
        ->and($copy->last_attempt_at)->not->toBeNull()
        ->and($copy->error)->toBeNull()
        ->and($copy->attempts)->toBe(0)
        ->and($run->refresh()->status)->toBe('done');
});

test('a failed copy removes the half container and says why in one sentence', function (string $step, string $stderr, string $sentence): void {
    $ran = fakeTransferIncus(fn (string $command) => str_starts_with($command, "incus {$step} ") ? Process::result(errorOutput: $stderr, exitCode: 1) : null);
    Log::shouldReceive('channel')->with('yak')->andReturnSelf();
    Log::shouldReceive('error')->once()->withArgs(fn (string $message, array $context): bool => str_contains($context['error'], $stderr));
    $copy = pendingTransferCopy(['attempts' => 2]);
    $run = ActionRuns::start($copy, 'template-copy');

    runTransferCopyJob($copy, $run);

    expect(collect($ran->getArrayCopy())->last())->toBe(transferDelete($copy))
        ->and($copy->refresh()->status)->toBe(TemplateCopyStatus::Failed)
        ->and($copy->attempts)->toBe(3)
        ->and($copy->error)->toBe($sentence)
        ->and($run->refresh()->status)->toBe('failed')
        ->and($run->message)->toBe($sentence);
})->with([
    'disk full' => ['copy', 'Error: write /pool: no space left on device', 'There is not enough disk space on runner-1.'],
    'connection lost' => ['copy', 'Error: websocket: close 1006 (abnormal closure): unexpected EOF', 'The connection to runner-1 stopped during the copy.'],
    'something else' => ['copy', 'Error: ' . str_repeat('x', 600) . ' secret detail', 'Incus could not copy the template. The Yak log has the details.'],
    'the snapshot fails' => ['snapshot', 'Error: broken pipe', 'The connection to runner-1 stopped during the copy.'],
]);

test('a copy that takes too long counts as a lost connection', function (): void {
    $ran = fakeTransferIncus(function (string $command): void {
        if (str_starts_with($command, 'incus copy ')) {
            $process = new SymfonyProcess(['incus']);
            $process->setTimeout(660);

            throw new ProcessTimedOutException(new SymfonyProcessTimedOutException($process, SymfonyProcessTimedOutException::TYPE_GENERAL), Process::result());
        }
    });
    $copy = pendingTransferCopy();

    runTransferCopyJob($copy);

    expect($copy->refresh()->error)->toBe('The connection to runner-1 stopped during the copy.')
        // The server is paused now, so nothing more runs on it.
        ->and(collect($ran->getArrayCopy())->last()[0][1])->toBe('copy');
});

test('a copy revoked while it runs is deleted and never ready', function (int $copyExit): void {
    $copy = pendingTransferCopy();
    $ran = fakeTransferIncus(function (string $command) use ($copy, $copyExit) {
        if (str_starts_with($command, 'incus copy ')) {
            SandboxTemplateCopy::query()->whereKey($copy->id)->update(['status' => TemplateCopyStatus::Deleting]);

            return Process::result(exitCode: $copyExit);
        }
    });
    $run = ActionRuns::start($copy, 'template-copy');

    runTransferCopyJob($copy, $run);

    expect(collect($ran->getArrayCopy())->last())->toBe(transferDelete($copy))
        ->and(SandboxTemplateCopy::query()->count())->toBe(0)
        ->and($run->refresh()->status)->toBe('failed');
})->with(['the copy ends well' => 0, 'the copy fails' => 1]);

test('a revoked copy keeps its row when the delete fails', function (): void {
    $copy = pendingTransferCopy();
    fakeTransferIncus(function (string $command) use ($copy) {
        if (str_starts_with($command, 'incus copy ')) {
            SandboxTemplateCopy::query()->whereKey($copy->id)->update(['status' => TemplateCopyStatus::Deleting]);
        } elseif (str_starts_with($command, 'incus delete ') && $copy->fresh()->status === TemplateCopyStatus::Deleting) {
            return Process::result(errorOutput: 'Error: busy', exitCode: 1);
        }
    });

    runTransferCopyJob($copy);

    expect($copy->refresh()->status)->toBe(TemplateCopyStatus::Deleting);
});

test('a template that changes during the copy ends deleted and never ready', function (): void {
    $copy = pendingTransferCopy();
    $ran = fakeTransferIncus(function (string $command): void {
        if (str_starts_with($command, 'incus snapshot ')) {
            Repository::query()->update(['sandbox_snapshot' => 'yak-tpl-app/ready-v3']);
        }
    });
    $run = ActionRuns::start($copy, 'template-copy');

    runTransferCopyJob($copy, $run);

    expect(collect($ran->getArrayCopy())->last())->toBe(transferDelete($copy))
        ->and($copy->fresh())->toBeNull()
        ->and($run->refresh()->status)->toBe('failed');
});

test('a copy that is not wanted before it starts is removed without a transfer', function (): void {
    $copy = pendingTransferCopy();
    Repository::query()->update(['is_active' => false]);
    $ran = fakeTransferIncus();

    runTransferCopyJob($copy);

    expect($ran->getArrayCopy())->toBe([transferDelete($copy)])
        ->and($copy->fresh())->toBeNull();
});

test('a row that another job copies now is left alone', function (): void {
    Process::fake();
    $copy = pendingTransferCopy(['status' => TemplateCopyStatus::Copying, 'started_at' => now()->subMinutes(5)]);

    runTransferCopyJob($copy);

    Process::assertNothingRan();
    expect($copy->refresh()->status)->toBe(TemplateCopyStatus::Copying);
});

test('a row offered twice queues one job, and a run of a person gets its own', function (): void {
    Queue::fake();
    $copy = pendingTransferCopy();

    CopyTemplateToServerJob::dispatch($copy->id);
    CopyTemplateToServerJob::dispatch($copy->id);
    CopyTemplateToServerJob::dispatch($copy->id, 7);

    Queue::assertPushed(CopyTemplateToServerJob::class, 2);
    expect((new CopyTemplateToServerJob($copy->id))->uniqueFor)->toBeGreaterThan(900);
});

test('a job without work runs no command', function (?TemplateCopyStatus $status, string $runStatus): void {
    Process::fake();
    $copy = pendingTransferCopy(['status' => $status ?? TemplateCopyStatus::Pending]);
    $run = ActionRuns::start($copy, 'template-copy');

    if ($status === null) {
        $copy->delete();
    }

    runTransferCopyJob($copy, $run);

    Process::assertNothingRan();
    expect($run->refresh()->status)->toBe($runStatus);
})->with([
    'row gone' => [null, 'failed'],
    'ready' => [TemplateCopyStatus::Ready, 'done'],
    'deleting' => [TemplateCopyStatus::Deleting, 'failed'],
]);

test('a server that gives no answer is not contacted and no attempt counts', function (): void {
    transferServerAnswers(false);
    Process::fake();
    $copy = pendingTransferCopy();
    $run = ActionRuns::start($copy, 'template-copy');

    runTransferCopyJob($copy, $run);
    app()->call([new DeleteTemplateCopyJob(pendingTransferCopy(['container' => 'other', 'status' => TemplateCopyStatus::Deleting])->id), 'handle']);

    Process::assertNothingRan();
    expect($copy->refresh()->status)->toBe(TemplateCopyStatus::Pending)
        ->and($copy->attempts)->toBe(0)
        ->and($copy->last_attempt_at)->toBeNull()
        ->and($run->refresh()->message)->toBe('runner-1 gives no answer.');
});

test('a second job waits for the first and a delete waits for a copy', function (string $job, string $queue): void {
    Process::fake();
    $copy = pendingTransferCopy(['status' => TemplateCopyStatus::Deleting]);
    $lock = CopyTemplateToServerJob::lock();
    Cache::lock($lock->getLockKey(new CopyTemplateToServerJob(999)), 960)->get();

    $second = (new $job($copy->id))->withFakeQueueInteractions();
    $handled = false;
    $second->middleware()[0]->handle($second, function () use (&$handled): void {
        $handled = true;
    });

    $second->assertReleased(30);
    expect($handled)->toBeFalse()
        ->and($second->retryUntil() > now()->addSeconds(960))->toBeTrue()
        ->and($second->queue)->toBe($queue)
        ->and($second->timeout)->toBe(900);
})->with([
    // Away from the queue where sandboxes and previews wake.
    'copy' => [CopyTemplateToServerJob::class, 'yak-render'],
    'delete' => [DeleteTemplateCopyJob::class, 'yak-deployments'],
]);

test('a job killed in the middle leaves the row copying and sync offers it again', function (): void {
    config()->set('yak.sandbox.base_version', 1);
    config()->set('yak.sandbox.base_extras_hash', '');
    $copies = app(TemplateCopies::class);
    [$copy] = $copies->sync('runner-1');
    $copy->updateIfStatus(TemplateCopyStatus::Pending, ['status' => TemplateCopyStatus::Copying, 'started_at' => now()]);
    $run = ActionRuns::start($copy, 'template-copy');

    (new CopyTemplateToServerJob($copy->id, $run->id))->failed(null);

    expect($copy->refresh()->status)->toBe(TemplateCopyStatus::Copying)
        ->and($run->refresh()->status)->toBe('failed')
        ->and($copies->sync('runner-1'))->toBe([]);

    $this->travel(21)->minutes();
    expect($copies->sync('runner-1'))->toHaveCount(1);

    $ran = fakeTransferIncus();
    runTransferCopyJob($copy);
    // The version check of the base image, the delete, the copy and the snapshot.
    expect($ran)->toHaveCount(4)
        ->and($copy->refresh()->status)->toBe(TemplateCopyStatus::Ready);
});

test('a copy run is not stale while its job can still work', function (): void {
    $run = ActionRuns::start(pendingTransferCopy(), 'template-copy');

    $this->travel(10)->minutes();

    expect($run->isStale())->toBeFalse();
});

test('a delete removes the container and then the row', function (string $stderr, int $exit): void {
    $ran = fakeTransferIncus(fn () => Process::result(errorOutput: $stderr, exitCode: $exit));
    $copy = pendingTransferCopy(['status' => TemplateCopyStatus::Deleting]);

    app()->call([new DeleteTemplateCopyJob($copy->id), 'handle']);

    expect($ran->getArrayCopy())->toBe([transferDelete($copy, 300)])
        ->and($copy->fresh())->toBeNull();
})->with(['deleted' => ['', 0], 'already gone' => ['Error: Instance not found', 1]]);

test('a failed delete keeps the row', function (): void {
    fakeTransferIncus(fn () => Process::result(errorOutput: 'Error: Storage pool not found', exitCode: 1));
    $copy = pendingTransferCopy(['status' => TemplateCopyStatus::Deleting]);

    expect(fn () => app(TemplateTransfer::class)->delete($copy))->toThrow(RuntimeException::class)
        ->and($copy->fresh())->not->toBeNull();
});

test('a delete job leaves a copy that is still wanted', function (): void {
    Process::fake();
    $copy = pendingTransferCopy(['status' => TemplateCopyStatus::Ready]);

    app()->call([new DeleteTemplateCopyJob($copy->id), 'handle']);

    Process::assertNothingRan();
    expect($copy->fresh())->not->toBeNull();
});

test('a waiting job does not copy again after another job failed', function (): void {
    Process::fake();
    $copy = pendingTransferCopy();
    $run = ActionRuns::start($copy, 'template-copy');
    $waiting = new CopyTemplateToServerJob($copy->id, $run->id);
    $copy->update(['status' => TemplateCopyStatus::Failed, 'attempts' => 1, 'error' => 'No space.', 'last_attempt_at' => now()]);

    app()->call([$waiting, 'handle']);

    Process::assertNothingRan();
    expect($run->refresh()->message)->toBe('No space.');
});

test('a job queued for a failed row copies it', function (): void {
    $ran = fakeTransferIncus();
    $copy = pendingTransferCopy(['status' => TemplateCopyStatus::Failed, 'attempts' => 1, 'last_attempt_at' => now()]);

    runTransferCopyJob($copy);

    expect($ran)->toHaveCount(3)
        ->and($copy->refresh()->status)->toBe(TemplateCopyStatus::Ready);
});

test('a server that stops answering during the copy is left alone and tried again', function (): void {
    $isReachable = true;
    $this->partialMock(SandboxServers::class)->shouldReceive('isReachable')->andReturnUsing(function () use (&$isReachable): bool {
        return $isReachable;
    });
    $copy = pendingTransferCopy();
    $ran = fakeTransferIncus(function (string $command) use (&$isReachable) {
        if (str_starts_with($command, 'incus copy ')) {
            $isReachable = false;

            return Process::result(errorOutput: 'Error: i/o timeout', exitCode: 1);
        }
    });

    runTransferCopyJob($copy);

    expect($ran)->toHaveCount(2)
        ->and($copy->refresh()->status)->toBe(TemplateCopyStatus::Failed)
        ->and($copy->attempts)->toBe(1);

    $this->travel(61)->minutes();
    expect(array_column(app(TemplateCopies::class)->sync('runner-1'), 'id'))->toContain($copy->id);
});

test('a delete offered twice queues one job', function (): void {
    Queue::fake();
    $copy = pendingTransferCopy(['status' => TemplateCopyStatus::Deleting]);

    DeleteTemplateCopyJob::dispatch($copy->id);
    DeleteTemplateCopyJob::dispatch($copy->id);

    Queue::assertPushed(DeleteTemplateCopyJob::class, 1);
});

test('a base image of another version than the settings name is not copied', function (int $exitCode, TemplateCopyStatus $status, ?string $error): void {
    config()->set(['yak.sandbox.base_version' => 16, 'yak.sandbox.base_extras_hash' => 'abc123def456']);
    $copy = SandboxTemplateCopy::factory()->create([
        'repository_id' => null,
        'source' => 'yak-base/ready',
        'version' => '16-abc123def456',
        'container' => TemplateCopies::containerName('yak-base', '16-abc123def456'),
    ]);
    $ran = fakeTransferIncus(fn (string $command) => str_starts_with($command, 'incus file pull ') ? Process::result(exitCode: $exitCode) : null);

    runTransferCopyJob($copy);

    $commands = collect($ran->getArrayCopy())->map(fn (array $entry): string => implode(' ', $entry[0]));

    // The playbook writes this file into the image: yak_sandbox_base_marker in ansible/group_vars/yak.yml.
    expect($commands->first())->toBe('incus file pull yak-base/etc/yak/base-version-16-abc123def456 -')
        ->and($commands->contains(fn (string $command): bool => str_starts_with($command, 'incus copy ')))->toBe($status === TemplateCopyStatus::Ready)
        ->and($copy->refresh()->status)->toBe($status)
        ->and($copy->error)->toBe($error);
})->with([
    'current' => [0, TemplateCopyStatus::Ready, null],
    'older' => [1, TemplateCopyStatus::Failed, 'The base image on the main server is not the version in the settings. Run the full playbook.'],
]);
