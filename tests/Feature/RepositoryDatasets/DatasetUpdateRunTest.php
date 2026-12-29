<?php

use App\DataTransferObjects\DatasetUnitState;
use App\Enums\DatasetStatus;
use App\Enums\DatasetUpdateStatus;
use App\Enums\DatasetVersionStatus;
use App\Exceptions\DatasetCommandFailed;
use App\Models\Dataset;
use App\Models\DatasetClone;
use App\Models\DatasetUpdate;
use App\Models\DatasetVersion;
use App\Models\Repository;
use App\Models\User;
use App\Services\Datasets\DatasetNotifier;
use App\Services\Datasets\DatasetSandbox;
use App\Services\Datasets\DatasetUpdates;
use App\Services\Datasets\DatasetVolumes;
use App\Services\IncusSandboxManager;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Process;

require_once __DIR__ . '/DataUpdateWorld.php';

beforeEach(fn () => dataUpdateWorld());

afterEach(fn () => dataUpdateForgetLogins());

it('starts an update, returns while the command runs, and then only stores how far it is', function () {
    foreach (range(1, 5) as $number) {
        $old = DatasetVersion::factory()->create(['dataset_id' => $this->dataset->id, 'version' => "old-{$number}", 'status' => DatasetVersionStatus::Ready]);
        DatasetClone::factory()->create(['dataset_version_id' => $old->id]);
    }

    $dataset = dataUpdateAdvance();

    $update = $dataset->updates()->sole();
    expect($this->sandbox->calls)->toBe(['create', 'start'])
        ->and($update->status)->toBe(DatasetUpdateStatus::Running)
        ->and($update->commit_sha)->toBe(str_repeat('a', 40))
        ->and($update->sandbox_name)->toBe('yak-data-acme-app')
        ->and($update->wanted_versions)->toBe([])
        ->and($dataset->status)->toBe(DatasetStatus::Fetching)
        ->and($dataset->used_login_at?->toDateTimeString())->toBe(now()->toDateTimeString());

    $this->sandbox->tail = 'file 3 of 9 with store-pass-9';
    $this->sandbox->calls = [];
    dataUpdateAdvance();

    expect($this->sandbox->calls)->toBe(['state', 'outputTail'])
        ->and($update->fresh()->downloaded_bytes)->toBe(4096)
        ->and($update->fresh()->output_tail)->toBe('file 3 of 9 with [redacted]')
        ->and($update->fresh()->status)->toBe(DatasetUpdateStatus::Running);

    dataUpdateIncus('incus query');
    $this->sandbox->failures['outputTail'] = DatasetCommandFailed::for('read output', 1, 'busy');
    dataUpdateAdvance();

    expect($update->fresh()->downloaded_bytes)->toBe(4096)
        ->and($update->fresh()->output_tail)->toBe('file 3 of 9 with [redacted]');
});

it('publishes new data in order: fingerprint, stop, delete the sandbox, snapshot, rows', function () {
    $this->travelTo('2026-12-14 03:00:00');
    $old = dataUpdatePublished(fingerprint: null, name: 'v7', held: null);
    DatasetClone::factory()->create(['dataset_version_id' => $old->id]);
    $this->dataset->update(['source_prefix' => 'data/acme']);
    dataUpdateAdvance();
    $this->dataset->update(['failed_attempts' => 2, 'last_error' => 'old', 'pause_reason' => 'old pause', 'admins_notified_at' => now()]);
    $this->sandbox->unit = DatasetUnitState::Succeeded;
    $this->sandbox->tail = 'done with store-pass-9';
    $this->sandbox->calls = [];
    Process::fake(function (PendingProcess $process) {
        if (str_contains(implode(' ', (array) $process->command), 'snapshot create')) {
            $this->sandbox->calls[] = 'snapshot';
        }

        return Process::result();
    });

    $dataset = dataUpdateAdvance();

    $update = $dataset->updates()->sole();
    $version = $dataset->currentVersion;
    expect($this->sandbox->calls)->toBe(['state', 'outputTail', 'fingerprint', 'stop', 'remove', 'snapshot'])
        ->and(dataUpdateRan('incus storage volume snapshot create tank yak-data-acme-app 20261214-030000'))->toBe(1)
        ->and($version->version)->toBe('20261214-030000')
        ->and($version->fingerprint)->toBe('fingerprint-1')
        ->and($version->status)->toBe(DatasetVersionStatus::Ready)
        ->and($old->fresh()->status)->toBe(DatasetVersionStatus::Ready)
        ->and($update->status)->toBe(DatasetUpdateStatus::Changed)
        ->and($update->fingerprint)->toBe('fingerprint-1')
        ->and($update->output_tail)->toBe('done with [redacted]')
        ->and($update->sandbox_name)->toBeNull()
        ->and($update->snapshot_name)->toBeNull()
        ->and($update->finished_at?->toDateTimeString())->toBe('2026-12-14 03:00:00')
        ->and($dataset->status)->toBe(DatasetStatus::Ready)
        ->and($dataset->failed_attempts)->toBe(0)
        ->and($dataset->last_error)->toBeNull()
        ->and($dataset->pause_reason)->toBeNull()
        ->and($dataset->admins_notified_at)->toBeNull()
        ->and($dataset->checked_at?->toDateTimeString())->toBe('2026-12-14 03:00:00')
        ->and($dataset->next_check_at?->toDateTimeString())->toBe('2026-12-15 03:00:00');
});

it('compares both the files and the held versions, without asking a container that is gone', function (array $held, DatasetUpdateStatus $status, int $versions) {
    dataUpdatePublished(fingerprint: 'fingerprint-1', held: $held);
    $update = dataUpdateRow(['fingerprint' => 'fingerprint-1', 'wanted_versions' => ['1441'], 'snapshot_name' => '20261214-030000']);
    $this->sandbox->failures['state'] = DatasetCommandFailed::for('read download state', 1, 'Instance not found');
    $this->sandbox->failures['fingerprint'] = DatasetCommandFailed::for('fingerprint', 1, 'Instance not found');

    $dataset = dataUpdateAdvance();

    expect($update->fresh()->status)->toBe($status)
        ->and($dataset->versions()->count())->toBe($versions)
        ->and($dataset->currentVersion->held_versions)->toBe(['1441'])
        ->and($update->fresh()->snapshot_name)->toBeNull()
        ->and($dataset->checked_at)->not->toBeNull()
        ->and($this->sandbox->calls)->toBe($status === DatasetUpdateStatus::Unchanged ? ['remove'] : ['stop', 'remove'])
        ->and(dataUpdateRan('snapshot create'))->toBe($versions - 1)
        ->and(dataUpdateRan('snapshot delete tank yak-data-acme-app 20261214-030000'))->toBe($versions === 1 ? 1 : 0);
})->with([
    'the same versions' => [['1441'], DatasetUpdateStatus::Unchanged, 1],
    'other versions' => [['main'], DatasetUpdateStatus::Changed, 2],
]);

it('takes the snapshot under the name the row stored, also when an earlier run already took it', function (bool $exists) {
    $this->travelTo('2026-12-14 09:00:00');
    $update = dataUpdateRow(['fingerprint' => 'fingerprint-1', 'snapshot_name' => '20261214-030000']);
    dataUpdateIncus($exists ? 'snapshot create' : null, 'Error: Snapshot "20261214-030000" already in use');

    $dataset = dataUpdateAdvance();

    expect($dataset->currentVersion->version)->toBe('20261214-030000')
        ->and($update->fresh()->status)->toBe(DatasetUpdateStatus::Changed)
        ->and(dataUpdateRan('incus storage volume snapshot create tank yak-data-acme-app 20261214-030000'))->toBe(1);
})->with(['not taken yet' => false, 'taken before the worker died' => true]);

it('ends a command that did not succeed with a sentence and keeps the current data', function (DatasetUnitState $unit, ?string $fingerprint, DatasetUpdateStatus $status, string $sentence, ?string $tail) {
    $version = dataUpdatePublished();
    dataUpdateAdvance();
    $this->sandbox->unit = $unit;
    $this->sandbox->fingerprint = $fingerprint;
    $this->sandbox->tail = 'exit with store-pass-9';

    $dataset = dataUpdateAdvance();

    $update = $dataset->updates()->sole();
    expect($update->status)->toBe($status)
        ->and($update->error)->toBe($sentence)
        ->and($update->output_tail)->toBe($tail)
        ->and($update->sandbox_name)->toBeNull()
        ->and($update->finished_at?->toDateTimeString())->toBe(now()->toDateTimeString())
        ->and($this->sandbox->count('remove'))->toBe(1)
        ->and($dataset->failed_attempts)->toBe(1)
        ->and($dataset->last_error)->toBe($sentence)
        ->and($dataset->status)->toBe(DatasetStatus::Ready)
        ->and($dataset->current_version_id)->toBe($version->id)
        ->and(dataUpdateRan('snapshot create'))->toBe(0);
})->with([
    'failed' => [DatasetUnitState::Failed, 'fingerprint-1', DatasetUpdateStatus::Failed, 'The command stopped with an error.', 'exit with [redacted]'],
    'timed out' => [DatasetUnitState::TimedOut, 'fingerprint-1', DatasetUpdateStatus::TimedOut, 'The command ran longer than 720 minutes.', 'exit with [redacted]'],
    'lost' => [DatasetUnitState::Lost, 'fingerprint-1', DatasetUpdateStatus::Lost, 'The sandbox stopped before the command ended.', null],
    'empty folder' => [DatasetUnitState::Succeeded, null, DatasetUpdateStatus::Failed, 'The command finished, but the folder is empty.', 'exit with [redacted]'],
]);

it('waits 10 minutes, then 1 hour, then the regular time after failures in a row', function () {
    $this->travelTo('2026-12-14 03:00:00');

    foreach (['2026-12-14 03:10:00', '2026-12-14 04:00:00', '2026-12-15 03:00:00'] as $attempt => $nextCheck) {
        Dataset::whereKey($this->dataset->id)->update(['next_check_at' => now()]);
        $this->sandbox->unit = DatasetUnitState::Running;
        dataUpdateAdvance();
        $this->sandbox->unit = DatasetUnitState::Failed;
        $dataset = dataUpdateAdvance();

        expect($dataset->next_check_at?->toDateTimeString())->toBe($nextCheck)
            ->and($dataset->failed_attempts)->toBe($attempt + 1)
            ->and($dataset->status)->toBe(DatasetStatus::Failed);
    }
});

it('ends a row that stayed in Starting as failed and does not start it again', function () {
    $this->travelTo('2026-12-14 03:00:00');
    $stale = dataUpdateRow(['started_at' => now()->subMinutes(2)], DatasetUpdateStatus::Starting);

    $dataset = dataUpdateAdvance();

    expect($this->sandbox->calls)->toBe(['remove'])
        ->and($stale->fresh()->status)->toBe(DatasetUpdateStatus::Failed)
        ->and($stale->fresh()->error)->toBe('The data sandbox could not be started in time.')
        ->and($stale->fresh()->sandbox_name)->toBeNull()
        ->and($dataset->next_check_at?->toDateTimeString())->toBe('2026-12-14 03:10:00')
        ->and($dataset->updates()->count())->toBe(1);
});

it('ends a command only after the time limit plus 30 minutes, whether or not the sandbox answers', function (bool $answers) {
    $update = dataUpdateRow(['started_at' => now()->subMinutes(750)]);
    if (! $answers) {
        $this->sandbox->failures['state'] = DatasetCommandFailed::for('read download state', 1, 'Failed to connect to bus');
    }

    dataUpdateAdvance();

    expect($update->fresh()->status)->toBe(DatasetUpdateStatus::Running)
        ->and($this->sandbox->count('remove'))->toBe(0);

    $this->travel(1)->seconds();
    $dataset = dataUpdateAdvance();

    expect($update->fresh()->status)->toBe(DatasetUpdateStatus::TimedOut)
        ->and($update->fresh()->error)->toBe('The command ran longer than 720 minutes.')
        ->and($this->sandbox->count('remove'))->toBe(1)
        ->and($dataset->failed_attempts)->toBe(1);
})->with(['still running' => true, 'no answer' => false]);

it('ends an update as failed when the sandbox cannot be made, and reports only unexpected errors', function (string $call, Throwable $failure, int $reports) {
    Exceptions::fake();
    $this->sandbox->failures[$call] = $failure;

    $dataset = dataUpdateAdvance();

    $update = $dataset->updates()->sole();
    expect($update->status)->toBe(DatasetUpdateStatus::Failed)
        ->and($update->error)->toBe('The data sandbox could not be started.')
        ->and($update->output_tail)->toContain('no space left with [redacted]')->not->toContain('store-pass-9')
        ->and($dataset->failed_attempts)->toBe(1);
    Exceptions::assertReportedCount($reports);
})->with([
    'a sandbox command' => ['create', DatasetCommandFailed::for('copy', 1, 'no space left with store-pass-9'), 0],
    'anything else' => ['start', new RuntimeException('no space left with store-pass-9'), 1],
]);

it('tries to delete a leftover sandbox every 10 minutes and starts nothing while it is there', function () {
    $this->sandbox->failures['create'] = DatasetCommandFailed::for('copy', 1, 'no space left');
    $this->sandbox->failures['remove'] = DatasetCommandFailed::for('delete', 1, 'busy');
    dataUpdateAdvance();
    $update = $this->dataset->updates()->sole();
    expect($update->sandbox_name)->toBe('yak-data-acme-app');

    $this->sandbox->failures = [];
    Dataset::whereKey($this->dataset->id)->update(['next_check_at' => now()]);
    $this->sandbox->calls = [];
    $this->travel(599)->seconds();
    dataUpdateAdvance();

    expect($this->sandbox->calls)->toBe([])
        ->and($this->dataset->updates()->count())->toBe(1);

    $this->travel(1)->seconds();
    dataUpdateAdvance();

    expect($this->sandbox->calls)->toBe(['remove', 'create', 'start'])
        ->and($update->fresh()->sandbox_name)->toBeNull();
});

it('keeps the name of a snapshot it cannot delete and tries again after 10 minutes', function () {
    $update = dataUpdateRow(['snapshot_name' => '20261214-030000', 'sandbox_name' => null, 'updated_at' => now()->subMinutes(11)], DatasetUpdateStatus::Failed);
    $this->dataset->update(['next_check_at' => now()->addDay()]);
    dataUpdateIncus('snapshot delete');

    dataUpdateAdvance();
    dataUpdateAdvance();

    expect($update->fresh()->snapshot_name)->toBe('20261214-030000')
        ->and(dataUpdateRan('snapshot delete'))->toBe(1);

    dataUpdateIncus();
    $this->travel(10)->minutes();
    dataUpdateAdvance();

    expect($update->fresh()->snapshot_name)->toBeNull()
        ->and(dataUpdateRan('snapshot delete'))->toBe(2);
});

it('deletes the snapshot an update named when it ends in another way, unless a version has the name', function (bool $hasVersion) {
    $update = dataUpdateRow(['fingerprint' => 'fingerprint-1', 'snapshot_name' => '20261214-030000']);
    if ($hasVersion) {
        dataUpdatePublished(name: '20261214-030000');
    }
    $this->dataset->update(['enabled_at' => null]);

    dataUpdateAdvance();

    expect($update->fresh()->status)->toBe(DatasetUpdateStatus::Failed)
        ->and($update->fresh()->snapshot_name)->toBeNull()
        ->and(dataUpdateRan('snapshot delete tank yak-data-acme-app 20261214-030000'))->toBe($hasVersion ? 0 : 1);
})->with(['no version' => false, 'a version has it' => true]);

it('keeps the current data and removes what it made when publishing fails', function (bool $stopFails) {
    $version = dataUpdatePublished();
    $update = dataUpdateRow(['fingerprint' => 'fingerprint-1']);
    if ($stopFails) {
        $this->sandbox->failures['stop'] = DatasetCommandFailed::for('stop', 1, 'busy');
    } else {
        dataUpdateIncus('snapshot create', 'Error: no space');
    }

    $dataset = dataUpdateAdvance();

    expect($update->fresh()->status)->toBe(DatasetUpdateStatus::Failed)
        ->and($update->fresh()->error)->toBe('The update could not be finished.')
        ->and($update->fresh()->snapshot_name)->toBeNull()
        ->and($dataset->current_version_id)->toBe($version->id)
        ->and($dataset->versions()->count())->toBe(1)
        // The name is stored before the stop, so even a failed stop leaves a name to delete.
        ->and(dataUpdateRan('snapshot delete tank yak-data-acme-app ' . now('UTC')->format('Ymd-His')))->toBe(1);
})->with(['the sandbox does not stop' => true, 'the snapshot fails' => false]);

it('reads the switch, the approval and the visibility again before it stops the sandbox', function (Closure $change, string $sentence) {
    $update = dataUpdateRow();
    $this->sandbox->unit = DatasetUnitState::Succeeded;
    $this->sandbox->onCall = function (string $call) use ($change): void {
        if ($call === 'fingerprint') {
            $change($this);
        }
    };

    dataUpdateAdvance();

    expect($update->fresh()->status)->toBe(DatasetUpdateStatus::Failed)
        ->and($update->fresh()->error)->toBe($sentence)
        ->and($this->sandbox->calls)->toBe(['state', 'outputTail', 'fingerprint', 'remove'])
        ->and(dataUpdateRan('snapshot create'))->toBe(0);
})->with([
    'turned off' => [fn ($test) => Dataset::whereKey($test->dataset->id)->update(['enabled_at' => null]), 'Updates were turned off.'],
    'needs a yes' => [fn ($test) => Dataset::whereKey($test->dataset->id)->update(['size_cap_gb' => 100]), 'The data settings changed and need a new yes.'],
    'public now' => [fn ($test) => Repository::whereKey($test->repository->id)->update(['github_visibility' => 'public']), 'A public repository cannot use a login for its data.'],
]);

it('reads the gate again after the sandbox is made and before the login reaches it', function (Closure $change, string $sentence) {
    $this->sandbox->afterCreate = fn () => $change($this);

    dataUpdateAdvance();

    $update = $this->dataset->updates()->sole();
    expect($update->status)->toBe(DatasetUpdateStatus::Failed)
        ->and($update->error)->toBe($sentence)
        ->and($update->sandbox_name)->toBeNull()
        ->and($this->sandbox->calls)->toBe(['create', 'remove']);
})->with([
    'turned off' => [fn ($test) => Dataset::whereKey($test->dataset->id)->update(['enabled_at' => null]), 'Updates were turned off.'],
    'needs a yes' => [fn ($test) => Dataset::whereKey($test->dataset->id)->update(['size_cap_gb' => 100]), 'The data settings changed and need a new yes.'],
    'public now' => [fn ($test) => Repository::whereKey($test->repository->id)->update(['github_visibility' => 'public']), 'A public repository cannot use a login for its data.'],
]);

it('deletes the sandbox when the dataset row is gone after it was made', function () {
    $this->sandbox->afterCreate = fn () => Dataset::whereKey($this->dataset->id)->delete();

    app(DatasetUpdates::class)->advance($this->dataset);

    expect($this->sandbox->calls)->toBe(['create', 'remove']);
});

it('waits for the next call when too little time is left for the next step', function (int $seconds, string $movesAt, bool $isSame, string $next, bool $runs) {
    dataUpdatePublished($isSame ? 'fingerprint-1' : 'fingerprint-0');
    $update = dataUpdateRow();
    $this->sandbox->unit = DatasetUnitState::Succeeded;
    $this->sandbox->onCall = function (string $call) use ($movesAt, $seconds): void {
        if ($call === $movesAt) {
            $this->travel($seconds)->seconds();
        }
    };

    dataUpdateAdvance();

    expect(in_array($next, $this->sandbox->calls, true))->toBe($runs);
    if (! $runs) {
        expect($update->fresh()->status)->toBe(DatasetUpdateStatus::Running)
            ->and($update->fresh()->fingerprint !== null)->toBe($next !== 'fingerprint');
    }
})->with([
    'fingerprint needs 700 s: enough' => [170, 'outputTail', false, 'fingerprint', true],
    'fingerprint needs 700 s: too late' => [171, 'outputTail', false, 'fingerprint', false],
    'publish needs 570 s: enough' => [300, 'fingerprint', false, 'stop', true],
    'publish needs 570 s: too late' => [301, 'fingerprint', false, 'stop', false],
    'unchanged needs 420 s: enough' => [450, 'fingerprint', true, 'remove', true],
    'unchanged needs 420 s: too late' => [451, 'fingerprint', true, 'remove', false],
]);

it('does nothing while another call holds the lock, and holds it for longer than the job may run', function () {
    $key = 'yak:dataset-advance:' . $this->dataset->id;
    $lock = Cache::lock($key, 60);
    $lock->get();

    dataUpdateAdvance();

    expect($this->sandbox->calls)->toBe([])
        ->and($this->dataset->updates()->count())->toBe(0);

    $lock->release();
    $isFree = null;
    $this->sandbox->onCall = function () use (&$isFree, $key): void {
        $this->travel(870)->seconds();
        $isFree ??= Cache::lock($key, 1)->get();
    };
    dataUpdateAdvance();

    expect($isFree)->toBeFalse()
        ->and(Cache::lock($key, 1)->get())->toBeTrue();
});

it('keeps the newest 30 updates and every row that still names a snapshot', function () {
    DatasetUpdate::query()->insert(array_fill(0, 35, ['dataset_id' => $this->dataset->id, 'status' => 'failed', 'created_at' => now(), 'updated_at' => now()]));
    [$named, $second] = $this->dataset->updates()->orderBy('id')->limit(2)->get()->all();
    $named->update(['snapshot_name' => '20261214-030000']);

    dataUpdateAdvance();

    expect($this->dataset->updates()->count())->toBe(31)
        ->and($named->fresh())->not->toBeNull()
        ->and($second->fresh())->toBeNull()
        ->and($this->dataset->activeUpdate())->not->toBeNull();
});

it('still ends an update when telling the admins fails', function () {
    $this->mock(DatasetNotifier::class)->shouldReceive('problem')->once()->andThrow(new RuntimeException('mail is down'));
    $update = dataUpdateRow();
    $this->sandbox->unit = DatasetUnitState::Failed;

    dataUpdateAdvance();

    expect($update->fresh()->status)->toBe(DatasetUpdateStatus::Failed);
});

it('leaves no login value in rows or commands with the real sandbox', function () {
    app()->bind(DatasetSandbox::class, fn () => new DatasetSandbox(app(DatasetVolumes::class), app(IncusSandboxManager::class)));
    app()->forgetInstance(DatasetSandbox::class);
    User::factory()->create(['is_admin' => true]);
    $state = "LoadState=not-found\nActiveState=inactive\nSubState=dead\nResult=success\n";
    Process::fake(function (PendingProcess $process) use (&$state) {
        $command = implode(' ', (array) $process->command);

        return match (true) {
            str_contains($command, 'is-system-running') => Process::result("running\n"),
            str_contains($command, 'git init') => Process::result(str_repeat('b', 40) . "\n"),
            str_contains($command, 'systemctl show') => Process::result($state),
            str_contains($command, 'tail -c') => Process::result('downloading as store-user with store-pass-9'),
            str_contains($command, 'sha256sum') => Process::result(str_repeat('c', 64) . "  -\n"),
            str_contains($command, 'incus query') => Process::result('{"usage":{"used":1}}'),
            default => Process::result(),
        };
    });

    dataUpdateAdvance();
    $state = "LoadState=loaded\nActiveState=active\nSubState=running\nResult=success\n";
    dataUpdateAdvance();
    $state = "LoadState=loaded\nActiveState=active\nSubState=exited\nResult=success\n";
    dataUpdateAdvance();

    $rows = json_encode([DB::table('datasets')->get(), DB::table('dataset_updates')->get(), DB::table('dataset_versions')->get()]);
    expect($rows)->not->toContain('store-pass-9')->not->toContain('store-user')
        ->and($this->dataset->updates()->sole()->status)->toBe(DatasetUpdateStatus::Changed)
        ->and(implode("\n", ranProcessCommands()))->not->toContain('store-pass-9')->not->toContain('store-user');
    Process::assertRan(fn (PendingProcess $process) => str_contains((string) $process->input, 'store-pass-9'));
});
