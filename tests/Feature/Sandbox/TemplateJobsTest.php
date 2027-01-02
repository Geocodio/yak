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
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Process\Exception\ProcessTimedOutException as SymfonyProcessTimedOutException;
use Symfony\Component\Process\Process as SymfonyProcess;

beforeEach(function (): void {
    Process::preventStrayProcesses();
    runnerAnswers(true);
});

function runnerAnswers(bool $isReachable): void
{
    test()->partialMock(SandboxServers::class)->shouldReceive('isReachable')->andReturn($isReachable);
}

/**
 * Records each command and its time limit. `$answer` may return a result for a command.
 *
 * @param  ?Closure(string): mixed  $answer
 */
function recordIncus(?Closure $answer = null): ArrayObject
{
    $ran = new ArrayObject;

    Process::fake(function (PendingProcess $process) use ($ran, $answer) {
        $ran[] = [$process->command, $process->timeout];

        return $answer?->__invoke(implode(' ', $process->command)) ?? Process::result();
    });

    return $ran;
}

function incusTakesTooLong(): never
{
    $process = new SymfonyProcess(['incus']);
    $process->setTimeout(60);

    throw new ProcessTimedOutException(new SymfonyProcessTimedOutException($process, SymfonyProcessTimedOutException::TYPE_GENERAL), Process::result());
}

function transferCopy(array $attributes = []): SandboxTemplateCopy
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

function runCopyJob(SandboxTemplateCopy $copy, ?ActionRun $run = null): void
{
    app()->call([new CopyTemplateToServerJob($copy->id, $run?->id), 'handle']);
}

function runDeleteJob(SandboxTemplateCopy $copy): void
{
    app()->call([new DeleteTemplateCopyJob($copy->id), 'handle']);
}

/** @return array{list<string>, int} */
function deleteCommand(SandboxTemplateCopy $copy, int $seconds = 60): array
{
    return [['incus', 'delete', "runner-1:{$copy->container}", '--force'], $seconds];
}

test('a copy removes what is there, copies, takes the snapshot and is ready', function (): void {
    $ran = recordIncus(fn (string $command) => str_contains($command, ' delete ') ? Process::result(errorOutput: 'Error: Instance not found', exitCode: 1) : null);
    $copy = transferCopy(['error' => 'old']);
    $run = ActionRuns::start($copy, 'template-copy');

    runCopyJob($copy, $run);

    $target = "runner-1:{$copy->container}";

    expect($ran->getArrayCopy())->toBe([
        deleteCommand($copy),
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
    $ran = recordIncus(fn (string $command) => str_starts_with($command, "incus {$step} ") ? Process::result(errorOutput: $stderr, exitCode: 1) : null);
    Log::shouldReceive('channel')->with('yak')->andReturnSelf();
    Log::shouldReceive('error')->once()->withArgs(fn (string $message, array $context): bool => str_contains($context['error'], $stderr));
    $copy = transferCopy(['attempts' => 2]);
    $run = ActionRuns::start($copy, 'template-copy');

    runCopyJob($copy, $run);

    expect(collect($ran->getArrayCopy())->last())->toBe(deleteCommand($copy))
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

test('a transfer that reaches its time limit pauses the server and runs nothing more on it', function (TemplateCopyStatus $status, string $job): void {
    $ran = recordIncus(fn () => incusTakesTooLong());
    $copy = transferCopy(['status' => $status]);

    rescue(fn () => app()->call([new $job($copy->id), 'handle']), report: false);

    expect(app(SandboxServers::class)->isPaused('runner-1'))->toBeTrue()
        ->and($ran)->toHaveCount(1)
        ->and($copy->refresh()->error)->toBe($status === TemplateCopyStatus::Pending ? 'The connection to runner-1 stopped during the copy.' : null);
})->with([
    'copy' => [TemplateCopyStatus::Pending, CopyTemplateToServerJob::class],
    'delete' => [TemplateCopyStatus::Deleting, DeleteTemplateCopyJob::class],
]);

test('a copy revoked while it runs is deleted and never ready', function (int $copyExit): void {
    $copy = transferCopy();
    $ran = recordIncus(function (string $command) use ($copy, $copyExit) {
        if (str_starts_with($command, 'incus copy ')) {
            SandboxTemplateCopy::query()->whereKey($copy->id)->update(['status' => TemplateCopyStatus::Deleting]);

            return Process::result(exitCode: $copyExit);
        }
    });
    $run = ActionRuns::start($copy, 'template-copy');

    runCopyJob($copy, $run);

    expect(collect($ran->getArrayCopy())->last())->toBe(deleteCommand($copy))
        ->and(SandboxTemplateCopy::query()->count())->toBe(0)
        ->and($run->refresh()->status)->toBe('failed');
})->with(['the copy ends well' => 0, 'the copy fails' => 1]);

test('a revoked copy keeps its row when the delete fails, and its delete waits', function (): void {
    $copy = transferCopy();
    recordIncus(function (string $command) use ($copy) {
        if (str_starts_with($command, 'incus copy ')) {
            SandboxTemplateCopy::query()->whereKey($copy->id)->update(['status' => TemplateCopyStatus::Deleting]);
        } elseif (str_starts_with($command, 'incus delete ') && $copy->fresh()->status === TemplateCopyStatus::Deleting) {
            return Process::result(errorOutput: 'Error: busy', exitCode: 1);
        }
    });

    runCopyJob($copy);

    expect($copy->refresh()->status)->toBe(TemplateCopyStatus::Deleting)
        ->and(Cache::has(DeleteTemplateCopyJob::pauseKey($copy->id)))->toBeTrue();
});

test('a template that changes during the copy ends deleted and never ready', function (): void {
    $copy = transferCopy();
    $ran = recordIncus(function (string $command): void {
        if (str_starts_with($command, 'incus snapshot ')) {
            Repository::query()->update(['sandbox_snapshot' => 'yak-tpl-app/ready-v3']);
        }
    });
    $run = ActionRuns::start($copy, 'template-copy');

    runCopyJob($copy, $run);

    expect(collect($ran->getArrayCopy())->last())->toBe(deleteCommand($copy))
        ->and($copy->fresh())->toBeNull()
        ->and($run->refresh()->status)->toBe('failed');
});

test('a copy that is not wanted before it starts is removed without a transfer', function (): void {
    $copy = transferCopy();
    Repository::query()->update(['is_active' => false]);
    $ran = recordIncus();

    runCopyJob($copy);

    expect($ran->getArrayCopy())->toBe([deleteCommand($copy)])
        ->and($copy->fresh())->toBeNull();
});

test('a job without work runs no command and ends its run', function (Closure $arrange, ?TemplateCopyStatus $left, string $runStatus, ?string $message): void {
    Process::fake();
    $copy = transferCopy();
    $run = ActionRuns::start($copy, 'template-copy');
    // Made before the row changes, as a job that waits in the queue is.
    $job = new CopyTemplateToServerJob($copy->id, $run->id);
    // The sync queues jobs without a run.
    $unwatched = new CopyTemplateToServerJob($copy->id);
    $arrange($copy);

    app()->call([$job, 'handle']);
    app()->call([$unwatched, 'handle']);

    Process::assertNothingRan();
    expect($copy->fresh()?->status)->toBe($left)
        ->and($run->refresh()->status)->toBe($runStatus)
        ->and($run->message)->toBe($message);
})->with([
    'row gone' => [fn (SandboxTemplateCopy $copy) => $copy->delete(), null, 'failed', 'This copy is not needed any more.'],
    'ready' => [fn (SandboxTemplateCopy $copy) => $copy->update(['status' => TemplateCopyStatus::Ready]), TemplateCopyStatus::Ready, 'done', null],
    'deleting' => [fn (SandboxTemplateCopy $copy) => $copy->update(['status' => TemplateCopyStatus::Deleting]), TemplateCopyStatus::Deleting, 'failed', 'This copy is not needed any more.'],
    'another job copies it' => [fn (SandboxTemplateCopy $copy) => $copy->update(['status' => TemplateCopyStatus::Copying, 'started_at' => now()->subMinutes(5)]), TemplateCopyStatus::Copying, 'failed', 'This copy is already running.'],
    'another job failed while this one waited' => [fn (SandboxTemplateCopy $copy) => $copy->update(['status' => TemplateCopyStatus::Failed, 'attempts' => 1, 'error' => 'No space.']), TemplateCopyStatus::Failed, 'failed', 'No space.'],
]);

test('a job queued for a failed row copies it', function (): void {
    $ran = recordIncus();
    $copy = transferCopy(['status' => TemplateCopyStatus::Failed, 'attempts' => 1]);

    runCopyJob($copy);

    expect($ran)->toHaveCount(3)
        ->and($copy->refresh()->status)->toBe(TemplateCopyStatus::Ready);
});

test('a server that gives no answer or is paused is not contacted and no attempt counts', function (Closure $silence): void {
    Process::fake();
    $silence();
    $copy = transferCopy();
    $run = ActionRuns::start($copy, 'template-copy');
    $doomed = transferCopy(['container' => 'other', 'status' => TemplateCopyStatus::Deleting]);

    runCopyJob($copy, $run);
    runDeleteJob($doomed);
    expect($copy->refresh()->status)->toBe(TemplateCopyStatus::Pending);

    Repository::query()->update(['is_active' => false]);
    runCopyJob($copy);

    Process::assertNothingRan();
    expect($copy->refresh()->status)->toBe(TemplateCopyStatus::Deleting)
        ->and($copy->attempts)->toBe(0)
        ->and($copy->last_attempt_at)->toBeNull()
        ->and($doomed->fresh())->not->toBeNull()
        ->and($run->refresh()->message)->toBe('runner-1 gives no answer.');
})->with([
    'no answer' => [fn () => runnerAnswers(false)],
    'paused' => [fn () => app(SandboxServers::class)->pause('runner-1')],
]);

test('a server that stops answering during the copy is left alone and tried again', function (): void {
    $isReachable = true;
    $this->partialMock(SandboxServers::class)->shouldReceive('isReachable')->andReturnUsing(function () use (&$isReachable): bool {
        return $isReachable;
    });
    $copy = transferCopy();
    $ran = recordIncus(function (string $command) use (&$isReachable) {
        if (str_starts_with($command, 'incus copy ')) {
            $isReachable = false;

            return Process::result(errorOutput: 'Error: i/o timeout', exitCode: 1);
        }
    });

    runCopyJob($copy);

    expect($ran)->toHaveCount(2)
        ->and($copy->refresh()->status)->toBe(TemplateCopyStatus::Failed)
        ->and($copy->attempts)->toBe(1);

    $this->travel(61)->minutes();
    expect(array_column(app(TemplateCopies::class)->sync('runner-1'), 'id'))->toContain($copy->id);
});

test('a job killed in the middle leaves the row copying, and the sync offers it again', function (): void {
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

    $ran = recordIncus();
    runCopyJob($copy);
    // The version check of the base image, the delete, the copy and the snapshot.
    expect($ran)->toHaveCount(4)
        ->and($copy->refresh()->status)->toBe(TemplateCopyStatus::Ready);
});

test('a base image of another version than the settings name is not copied', function (int $exitCode, TemplateCopyStatus $status, ?string $error): void {
    config()->set(['yak.sandbox.base_version' => 16, 'yak.sandbox.base_extras_hash' => 'abc123def456']);
    $copy = SandboxTemplateCopy::factory()->create([
        'source' => 'yak-base/ready',
        'version' => '16-abc123def456',
        'container' => TemplateCopies::containerName('yak-base', '16-abc123def456'),
    ]);
    $ran = recordIncus(fn (string $command) => str_starts_with($command, 'incus file pull ') ? Process::result(exitCode: $exitCode) : null);

    runCopyJob($copy);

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

test('a delete removes the container and then the row, also when the container is already gone', function (string $stderr, int $exitCode): void {
    $ran = recordIncus(fn () => Process::result(errorOutput: $stderr, exitCode: $exitCode));
    $copy = transferCopy(['status' => TemplateCopyStatus::Deleting]);

    runDeleteJob($copy);

    expect($ran->getArrayCopy())->toBe([deleteCommand($copy, 300)])
        ->and($copy->fresh())->toBeNull();
})->with(['deleted' => ['', 0], 'already gone' => ['Error: Instance not found', 1]]);

test('a failed delete keeps the row, and a delete job leaves a copy that is still wanted', function (): void {
    $ran = recordIncus(fn () => Process::result(errorOutput: 'Error: Storage pool not found', exitCode: 1));
    $copy = transferCopy(['status' => TemplateCopyStatus::Deleting]);

    expect(fn () => app(TemplateTransfer::class)->delete($copy))->toThrow(RuntimeException::class)
        ->and($copy->fresh())->not->toBeNull();

    $copy->update(['status' => TemplateCopyStatus::Ready]);
    runDeleteJob($copy);

    expect($ran)->toHaveCount(1)
        ->and($copy->fresh())->not->toBeNull();
});

test('transfers run one at a time on all servers, away from the queue where sandboxes wake', function (string $job, string $queue): void {
    $copy = transferCopy(['status' => TemplateCopyStatus::Deleting]);
    Cache::lock(CopyTemplateToServerJob::lock()->getLockKey(new CopyTemplateToServerJob(999)), 960)->get();

    $second = (new $job($copy->id))->withFakeQueueInteractions();
    $handled = false;
    $second->middleware()[0]->handle($second, function () use (&$handled): void {
        $handled = true;
    });

    $second->assertReleased(30);
    expect($handled)->toBeFalse()
        ->and($second->retryUntil() > now()->addSeconds(960))->toBeTrue()
        ->and($second->queue)->toBe($queue)
        ->and($second->timeout)->toBe(900)
        ->and($second->uniqueFor)->toBeGreaterThan(900);
})->with([
    'copy' => [CopyTemplateToServerJob::class, 'yak-render'],
    'delete' => [DeleteTemplateCopyJob::class, 'yak-deployments'],
]);

test('a row offered twice queues one job, and a run of a person gets its own', function (): void {
    Queue::fake();
    $copy = transferCopy();

    CopyTemplateToServerJob::dispatch($copy->id);
    CopyTemplateToServerJob::dispatch($copy->id);
    CopyTemplateToServerJob::dispatch($copy->id, 7);
    DeleteTemplateCopyJob::dispatch($copy->id);
    DeleteTemplateCopyJob::dispatch($copy->id);

    Queue::assertPushed(CopyTemplateToServerJob::class, 2);
    Queue::assertPushed(DeleteTemplateCopyJob::class, 1);
});

test('a copy run is not stale while its job can still work', function (): void {
    $run = ActionRuns::start(transferCopy(), 'template-copy');

    $this->travel(10)->minutes();

    expect($run->isStale())->toBeFalse();
});
