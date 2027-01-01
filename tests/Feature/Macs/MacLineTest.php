<?php

use App\Enums\BuildMacState;
use App\Enums\MacRunState;
use App\Enums\RepositoryPermission;
use App\Enums\ThreadSource;
use App\Enums\TurnState;
use App\Exceptions\MacRunRefused;
use App\Models\BuildMac;
use App\Models\MacRun;
use App\Models\Repository;
use App\Models\RepositoryConfigFile;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Macs\MacAccess;
use App\Services\Macs\MacLine;
use App\Services\Macs\MacRunFiles;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';

const MAC_RESTARTED = 'The Mac restarted during the run, or never received it.';
const MAC_SILENT = 'The Mac stopped answering.';
const MAC_TOO_LONG = 'The run took longer than its limit.';
const MAC_NONE_ANSWERS = 'No Mac answers.';
const MAC_NONE_CAN = 'No Mac can take work right now.';

beforeEach(function (): void {
    $this->freezeSecond();
    Storage::fake('artifacts');
    $this->repository = Repository::factory()->create(['slug' => 'acme/widgets', 'mac_builds_enabled' => true]);
    // The sweep ran a moment ago, so it trusts that a quiet Mac is silent.
    Cache::put('mac-line:swept-at', now()->getTimestamp());
});

function line(): MacLine
{
    return app(MacLine::class);
}

/** A waiting run, or what `$state` says, of a thread of its own unless one is given. */
function lineRun(?Thread $thread = null, array $attributes = []): MacRun
{
    $thread ??= Thread::factory()->create();

    return MacRun::factory()->create($attributes + ['thread_id' => $thread->id, 'family_thread_id' => $thread->root_thread_id ?? $thread->id]);
}

function lineActive(BuildMac $mac, ?Thread $thread = null, MacRunState $state = MacRunState::Running): MacRun
{
    $thread ??= Thread::factory()->create();

    return MacRun::factory()->on($mac, $state)->create(['thread_id' => $thread->id, 'family_thread_id' => $thread->root_thread_id ?? $thread->id]);
}

function lineFinished(Thread $thread, int $minutesAgo): MacRun
{
    return MacRun::factory()->finished()->create(['thread_id' => $thread->id, 'family_thread_id' => $thread->root_thread_id ?? $thread->id, 'finished_at' => now()->subMinutes($minutesAgo)]);
}

/** @return array{Thread, Thread} a thread and its sub-thread */
function family(): array
{
    $parent = Thread::factory()->create();

    return [$parent, Thread::factory()->child($parent)->create()];
}

/**
 * @param  list<Thread|string>  $vms
 * @param  array<int, string>  $runs  id => state
 * @return array{run: ?MacRun, stopRuns: list<int>, deleteVms: list<string>}
 */
function macReport(BuildMac $mac, array $vms = [], array $runs = [], array $changes = []): array
{
    return line()->ordersFor($mac, $changes + [
        'version' => '1.0.0',
        'macos' => '26.1',
        'xcode' => '26.1',
        'slots' => $mac->slots,
        'memory_bytes' => 32 * 1024 ** 3,
        'free_disk_bytes' => 200 * 1024 ** 3,
        'problem' => null,
        'vms' => array_map(fn (Thread|string $vm): string => $vm instanceof Thread ? $vm->public_id : $vm, $vms),
        'runs' => array_map(fn (int $id, string $state): array => ['id' => $id, 'state' => $state], array_keys($runs), array_values($runs)),
    ]);
}

// Reports

test('a report is stored on the Mac', function () {
    $mac = BuildMac::factory()->create(['last_reported_at' => null]);

    macReport($mac, ['abc'], changes: ['problem' => 'No licence', 'slots' => 2]);

    expect($mac->fresh())
        ->version->toBe('1.0.0')->macos->toBe('26.1')->xcode->toBe('26.1')->slots->toBe(2)
        ->memory_bytes->toBe(32 * 1024 ** 3)->free_disk_bytes->toBe(200 * 1024 ** 3)->problem->toBe('No licence')
        ->vms->toBe(['abc'])->last_reported_at->toEqual(now()->toImmutable());
});

test('a claimed run that the next report does not list fails and is not handed out again', function () {
    $mac = BuildMac::factory()->create();
    $run = lineRun();

    $claimed = macReport($mac)['run'];
    expect($claimed?->id)->toBe($run->id)
        ->and($run->fresh())->state->toBe(MacRunState::Starting)->build_mac_id->toBe($mac->id)->claimed_at->not->toBeNull();

    expect(macReport($mac)['run'])->toBeNull()
        ->and($run->fresh())->state->toBe(MacRunState::Failed)->error->toBe(MAC_RESTARTED);
});

test('a run listed as running starts', function () {
    $mac = BuildMac::factory()->create();
    $run = lineActive($mac, state: MacRunState::Starting);

    macReport($mac, runs: [$run->id => 'starting']);
    expect($run->fresh())->state->toBe(MacRunState::Starting)->started_at->toBeNull();

    macReport($mac, runs: [$run->id => 'running']);
    expect($run->fresh())->state->toBe(MacRunState::Running)->started_at->toEqual(now()->toImmutable());
});

test('a run that nobody waits for is stopped', function (Closure $abandon) {
    $mac = BuildMac::factory()->create();
    $active = lineActive($mac);
    $waiting = lineRun();
    $abandon($active);
    $abandon($waiting);

    $orders = macReport($mac, runs: [$active->id => 'running']);

    expect($waiting->fresh()->state)->toBe(MacRunState::Stopped)
        ->and($active->fresh())->state->toBe(MacRunState::Running)->stop_requested_at->not->toBeNull()
        ->and($orders['stopRuns'])->toBe([$active->id])
        ->and($orders['run'])->toBeNull();
})->with([
    'closed thread' => [fn (MacRun $run) => $run->thread->update(['status' => 'closed'])],
    'no thread' => [fn (MacRun $run) => $run->update(['thread_id' => null])],
    'switch off' => [fn () => Repository::query()->update(['mac_builds_enabled' => false])],
    'failed turn' => [fn (MacRun $run) => $run->update(['task_run_id' => TaskRun::factory()->create(['turn_state' => TurnState::Failed])->id])],
    'interrupted turn' => [fn (MacRun $run) => $run->update(['task_run_id' => TaskRun::factory()->create(['turn_state' => TurnState::Interrupted])->id])],
    'turn stopped by the guard' => [fn (MacRun $run) => $run->update(['task_run_id' => TaskRun::factory()->create(['turn_state' => TurnState::StoppedByGuard])->id])],
]);

test('a completed turn leaves its run alone', function () {
    $mac = BuildMac::factory()->create();
    $run = lineRun(attributes: ['task_run_id' => TaskRun::factory()->create(['turn_state' => TurnState::Completed])->id]);

    expect(macReport($mac)['run']?->id)->toBe($run->id);
});

test('a listed run that is not an active run of this Mac is stopped', function () {
    $mac = BuildMac::factory()->create();
    $other = lineActive(BuildMac::factory()->create());
    $finished = lineFinished(Thread::factory()->create(), 1);
    $mine = lineActive($mac);

    expect(macReport($mac, runs: [$other->id => 'running', $finished->id => 'running', $mine->id => 'running', 999999 => 'running'])['stopRuns'])
        ->toEqualCanonicalizing([$other->id, $finished->id, 999999])
        ->and($other->fresh()->state)->toBe(MacRunState::Running);
});

// VMs

test('an idle VM stays 19 minutes and goes after 21', function (int $minutesAgo, bool $goes) {
    $mac = BuildMac::factory()->create();
    $thread = Thread::factory()->create();
    lineFinished($thread, $minutesAgo);

    expect(macReport($mac, [$thread])['deleteVms'])->toBe($goes ? [$thread->public_id] : []);
})->with([[19, false], [21, true]]);

test('a VM of a thread that never ran, is closed or is unknown goes', function () {
    $mac = BuildMac::factory()->create(['slots' => 2]);
    $closed = Thread::factory()->closed()->create();
    lineFinished($closed, 1);
    $never = Thread::factory()->create();

    expect(macReport($mac, [$closed, $never, 'unknown'])['deleteVms'])->toBe([$closed->public_id, $never->public_id, 'unknown']);
});

test('the VM of a deleted thread stays while a run is active in it', function () {
    $mac = BuildMac::factory()->create(['slots' => 2]);
    $thread = Thread::factory()->create();
    $vm = $thread->public_id;
    $run = lineActive($mac, $thread);
    $thread->delete();

    expect(macReport($mac, [$vm], [$run->id => 'running']))->toMatchArray(['stopRuns' => [$run->id], 'deleteVms' => []]);

    line()->finish($run->fresh(), MacRunState::Stopped, null, null);

    expect(macReport($mac, [$vm])['deleteVms'])->toBe([$vm]);
});

test('a full Mac does not evict the VM of a deleted thread while a run is active in it', function () {
    $mac = BuildMac::factory()->create();
    $thread = Thread::factory()->create();
    $vm = $thread->public_id;
    $run = lineActive($mac, $thread);
    $thread->delete();
    lineRun();

    expect(macReport($mac, [$vm], [$run->id => 'running'])['deleteVms'])->toBe([]);
});

test('a closed thread stops its run, and loses its VM once the run ended', function () {
    $mac = BuildMac::factory()->create();
    $thread = Thread::factory()->create();
    $run = lineActive($mac, $thread);
    $thread->update(['status' => 'closed']);

    $orders = macReport($mac, [$thread], [$run->id => 'running']);
    expect($orders)->toMatchArray(['stopRuns' => [$run->id], 'deleteVms' => []]);

    line()->finish($run, MacRunState::Passed, 0, null);
    expect($run->fresh()->state)->toBe(MacRunState::Stopped)
        ->and(macReport($mac, [$thread])['deleteVms'])->toBe([$thread->public_id]);
});

test('the idle VM of a thread goes when a thread of its family waits, which is claimed on the next report', function () {
    $mac = BuildMac::factory()->create();
    [$parent, $child] = family();
    lineFinished($parent, 1);
    $run = lineRun($child);

    expect(macReport($mac, [$parent]))->toMatchArray(['run' => null, 'deleteVms' => [$parent->public_id]])
        ->and(macReport($mac)['run']?->id)->toBe($run->id);
});

test('a second run of a thread, added after a run of its sub-thread, does not overtake it', function () {
    $mac = BuildMac::factory()->create();
    [$parent, $child] = family();
    $first = lineActive($mac, $parent);
    $childRun = lineRun($child);
    line()->finish($first, MacRunState::Passed, 0, null);
    $second = lineRun($parent);

    expect(macReport($mac, [$parent]))->toMatchArray(['run' => null, 'deleteVms' => [$parent->public_id]])
        ->and(macReport($mac)['run']?->id)->toBe($childRun->id)
        ->and($second->fresh()->state)->toBe(MacRunState::Waiting);
});

test('two threads of a family that wait on two Macs with a VM each do not wait for each other', function () {
    [$parent, $child] = family();
    $one = BuildMac::factory()->create(['vms' => [$parent->public_id]]);
    $two = BuildMac::factory()->create(['vms' => [$child->public_id]]);
    $parentRun = lineRun($parent);
    $childRun = lineRun($child);

    expect(macReport($one, [$parent]))->toMatchArray(['run' => null, 'deleteVms' => []])
        ->and(macReport($two, [$child])['deleteVms'])->toBe([$child->public_id])
        ->and(macReport($two)['run'])->toBeNull()
        ->and(macReport($one, [$parent])['run']?->id)->toBe($parentRun->id);

    line()->finish($parentRun, MacRunState::Passed, 0, null);

    expect(macReport($one, [$parent]))->toMatchArray(['run' => null, 'deleteVms' => [$parent->public_id]])
        ->and(macReport($one)['run']?->id)->toBe($childRun->id);
});

test('a thread whose VM two Macs hold gets its run once, and the other copy goes', function () {
    $thread = Thread::factory()->create();
    [$one, $two] = BuildMac::factory()->count(2)->create(['vms' => [$thread->public_id]])->all();
    $run = lineRun($thread);

    expect(macReport($one, [$thread]))->toMatchArray(['deleteVms' => []])
        ->and($run->fresh())->state->toBe(MacRunState::Starting)->build_mac_id->toBe($one->id)
        ->and(macReport($two, [$thread]))->toMatchArray(['run' => null, 'deleteVms' => [$thread->public_id]])
        ->and(macReport($one, [$thread], [$run->id => 'running']))->toMatchArray(['run' => null, 'deleteVms' => [], 'stopRuns' => []]);
});

test('a Mac that comes back with the VM of a thread does not leave its next run waiting', function (bool $isOfSubThread) {
    [$parent, $child] = family();
    [$one, $two] = BuildMac::factory()->count(2)->create()->all();
    $work = function (BuildMac $mac, Thread $thread, array $vms): MacRun {
        $run = macReport($mac, $vms)['run'];
        macReport($mac, [$thread], [$run->id => 'running']);
        line()->finish($run, MacRunState::Passed, 0, null);

        return $run;
    };
    lineRun($parent);
    $work($one, $parent, []);

    $this->travel(BuildMac::SILENT_SECONDS + 1)->seconds();
    lineRun($parent);
    $work($two, $parent, []);

    macReport($one, [$parent]);
    $last = lineRun($isOfSubThread ? $child : $parent);
    $vms = [$one->id => [$parent->public_id], $two->id => [$parent->public_id]];

    foreach ([$one, $two, $one, $two, $one, $two] as $mac) {
        $orders = macReport($mac, $vms[$mac->id], $last->fresh()->build_mac_id === $mac->id && $last->fresh()->state->isActive() ? [$last->id => 'running'] : []);
        $vms[$mac->id] = array_values(array_diff($vms[$mac->id], $orders['deleteVms']));

        if ($orders['run'] !== null) {
            $vms[$mac->id] = [($isOfSubThread ? $child : $parent)->public_id];
        }
    }

    expect($last->fresh()->state)->toBe(MacRunState::Running)
        ->and(array_merge(...array_values($vms)))->toBe([($isOfSubThread ? $child : $parent)->public_id]);

    line()->finish($last, MacRunState::Passed, 0, null);

    expect($last->fresh()->state)->toBe(MacRunState::Passed);
})->with(['the same thread' => false, 'its sub-thread' => true]);

// Claiming

test('two Macs that report in turn never get the same run', function () {
    [$one, $two] = BuildMac::factory()->count(2)->create()->all();
    $first = lineRun();
    $second = lineRun();

    expect(macReport($one)['run']?->id)->toBe($first->id)
        ->and(macReport($two)['run']?->id)->toBe($second->id);
});

test('a report claims one run at most', function () {
    $mac = BuildMac::factory()->create(['slots' => 2]);
    lineRun();
    $later = lineRun();

    macReport($mac);

    expect($later->fresh()->state)->toBe(MacRunState::Waiting);
});

test('the run of a sub-thread waits while its parent runs', function () {
    [$parent, $child] = family();
    lineActive(BuildMac::factory()->create(), $parent);
    $run = lineRun($child);

    expect(macReport(BuildMac::factory()->create())['run'])->toBeNull()
        ->and($run->fresh()->state)->toBe(MacRunState::Waiting);
});

test('a VM of a sibling on a Mac that takes no work does not hold the family', function (array $fault) {
    [$parent, $child] = family();
    BuildMac::factory()->create($fault + ['vms' => [$parent->public_id]]);
    $run = lineRun($child);

    expect(macReport(BuildMac::factory()->create())['run']?->id)->toBe($run->id);
})->with([
    'with a problem' => [['problem' => 'No licence']],
    'not active' => [['state' => 'paused']],
]);

test('an active run on a Mac that takes no work still holds the family', function (array $fault) {
    [$parent, $child] = family();
    $faulty = BuildMac::factory()->create($fault);
    lineActive($faulty, $parent);
    lineRun($child);

    expect(macReport(BuildMac::factory()->create())['run'])->toBeNull();
})->with([
    'with a problem' => [['problem' => 'No licence']],
    'not active' => [['state' => 'paused']],
]);

test('a next run goes to the Mac that holds the VM of the thread, and to another when that one is silent', function () {
    $thread = Thread::factory()->create();
    $holder = BuildMac::factory()->create(['vms' => [$thread->public_id]]);
    $other = BuildMac::factory()->create();
    $run = lineRun($thread);

    expect(macReport($other)['run'])->toBeNull();

    $this->travel(BuildMac::SILENT_SECONDS + 1)->seconds();

    expect(macReport($other)['run']?->id)->toBe($run->id);
});

test('a VM of the thread of the run is claimed there without a free slot or disk', function () {
    $mac = BuildMac::factory()->create();
    $thread = Thread::factory()->create();
    $run = lineRun($thread);

    $orders = macReport($mac, [$thread], changes: ['free_disk_bytes' => 0]);

    expect($orders['run']?->id)->toBe($run->id)
        ->and($orders['deleteVms'])->toBe([]);
});

test('for a new VM without a free slot the VM that is idle longest goes', function () {
    $mac = BuildMac::factory()->create(['slots' => 2]);
    [$older, $newer] = Thread::factory()->count(2)->create()->all();
    lineFinished($newer, 2);
    lineFinished($older, 5);
    $run = lineRun();
    $later = lineRun($newer);

    expect(macReport($mac, [$newer, $older]))->toMatchArray(['run' => null, 'deleteVms' => [$older->public_id]])
        ->and($later->fresh()->state)->toBe(MacRunState::Waiting)
        ->and(macReport($mac, [$newer])['run']?->id)->toBe($run->id);
});

test('for a new VM without disk an idle VM goes, and the run is claimed once disk is free', function () {
    $mac = BuildMac::factory()->create(['slots' => 2]);
    $idle = Thread::factory()->create();
    lineFinished($idle, 1);
    $run = lineRun();
    $full = ['free_disk_bytes' => 0];

    expect(macReport($mac, [$idle], changes: $full))->toMatchArray(['run' => null, 'deleteVms' => [$idle->public_id]])
        ->and(macReport($mac)['run']?->id)->toBe($run->id);
});

test('an answer that already deletes a VM orders nothing more for a waiting run', function () {
    $mac = BuildMac::factory()->create(['slots' => 2]);
    $closed = Thread::factory()->closed()->create();
    $warm = Thread::factory()->create();
    lineFinished($closed, 1);
    lineFinished($warm, 10);
    $run = lineRun();

    expect(macReport($mac, [$closed, $warm]))->toMatchArray(['run' => null, 'deleteVms' => [$closed->public_id]])
        ->and(macReport($mac, [$warm])['run']?->id)->toBe($run->id);
});

test('a run that the Mac just claimed takes its slot before the VM shows', function () {
    $mac = BuildMac::factory()->create();
    $active = lineActive($mac);
    lineRun();

    expect(macReport($mac, runs: [$active->id => 'starting'])['run'])->toBeNull();
});

test('a Mac that takes no work gets no run, but its stops and deletions', function (array $changes) {
    $mac = BuildMac::factory()->create($changes);
    $idle = Thread::factory()->create();
    $active = lineActive($mac);
    $active->update(['stop_requested_at' => now()]);
    lineRun();

    $problem = $mac->state === BuildMacState::Paused ? null : 'No licence';

    $orders = macReport($mac, [$idle], [$active->id => 'running'], ['problem' => $problem]);

    expect($orders)->toMatchArray(['run' => null, 'stopRuns' => [$active->id], 'deleteVms' => [$idle->public_id]]);
})->with([
    'paused' => [['state' => 'paused', 'slots' => 3]],
    'with a problem' => [['slots' => 3]],
]);

test('the answer does not depend on who is signed in', function () {
    $thread = Thread::factory()->private()->create();
    $run = lineRun($thread);
    $this->actingAs(User::factory()->create());

    expect(macReport(BuildMac::factory()->create())['run']?->id)->toBe($run->id)
        ->and($run->fresh()->stop_requested_at)->toBeNull();
});

test('a report takes as many queries with many waiting runs as with one', function () {
    $count = function (int $runs): int {
        MacRun::query()->delete();
        $mac = BuildMac::factory()->create();
        lineActive($mac, state: MacRunState::Running);

        foreach (range(1, $runs) as $ignored) {
            lineRun();
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        macReport($mac);

        return count(DB::getQueryLog());
    };

    expect($count(5))->toBe($count(1));
});

test('a report loads only the columns of threads and turns that it reads', function () {
    $mac = BuildMac::factory()->create();
    lineRun(attributes: ['task_run_id' => TaskRun::factory()->create(['turn_state' => TurnState::Running])->id]);

    $run = macReport($mac)['run'];

    expect(array_keys($run->thread->getAttributes()))->toEqualCanonicalizing(['id', 'public_id', 'root_thread_id', 'status', 'repo'])
        ->and(array_keys($run->taskRun->getAttributes()))->toEqualCanonicalizing(['id', 'turn_state']);
});

test('the VMs of a repository without Mac builds go, after the stop of a run in them', function (Closure $off) {
    $mac = BuildMac::factory()->create(['slots' => 2]);
    $idle = Thread::factory()->create();
    lineFinished($idle, 1);
    $busy = Thread::factory()->create();
    $run = lineActive($mac, $busy);
    $off();

    $orders = macReport($mac, [$idle, $busy], [$run->id => 'running']);

    expect($orders)->toMatchArray(['stopRuns' => [$run->id], 'deleteVms' => [$idle->public_id]]);
    line()->finish($run, MacRunState::Stopped, null, null);
    expect(macReport($mac, [$busy])['deleteVms'])->toBe([$busy->public_id]);
})->with([
    'switch off' => [fn () => Repository::query()->update(['mac_builds_enabled' => false])],
    'repository gone' => [fn () => Repository::query()->delete()],
]);

// Eviction with several Macs

test('a full Mac evicts nothing while another has room, and still runs a younger run in its own VM', function () {
    [$full, $free] = BuildMac::factory()->count(2)->create()->all();
    $warm = Thread::factory()->create();
    lineFinished($warm, 1);
    $free->update(['vms' => []]);
    $older = lineRun();
    $younger = lineRun($warm);

    $orders = macReport($full, [$warm]);

    expect($orders['deleteVms'])->toBe([])
        ->and($orders['run']?->id)->toBe($younger->id)
        ->and(macReport($free)['run']?->id)->toBe($older->id);
});

test('a full Mac evicts when no other has room', function (Closure $other) {
    $full = BuildMac::factory()->create();
    $other();
    $warm = Thread::factory()->create();
    lineFinished($warm, 1);
    lineRun();

    expect(macReport($full, [$warm])['deleteVms'])->toBe([$warm->public_id]);
})->with([
    'none' => [fn () => null],
    'silent' => [fn () => BuildMac::factory()->silent()->create()],
    'paused' => [fn () => BuildMac::factory()->paused()->create()],
    'a full disk' => [fn () => BuildMac::factory()->create(['free_disk_bytes' => 0])],
    'its slot holds a VM' => [fn () => BuildMac::factory()->create(['vms' => ['abc']])],
    'its slot holds a claimed run' => [fn () => lineActive(BuildMac::factory()->create())],
]);

test('a full Mac evicts once the Mac with room stops reporting', function () {
    [$full] = BuildMac::factory()->count(2)->create()->all();
    $warm = Thread::factory()->create();
    lineFinished($warm, 1);
    $run = lineRun();
    expect(macReport($full, [$warm])['deleteVms'])->toBe([]);

    $this->travel(BuildMac::SILENT_SECONDS + 1)->seconds();

    expect(macReport($full, [$warm])['deleteVms'])->toBe([$warm->public_id])
        ->and(macReport($full)['run']?->id)->toBe($run->id);
});

// Stop and finish

test('stop ends a waiting run, asks an active one and leaves a finished one', function () {
    $waiting = lineRun();
    $active = lineActive(BuildMac::factory()->create());
    $finished = lineFinished(Thread::factory()->create(), 1);
    Storage::disk('artifacts')->put($waiting->folder() . '/files.tar.gz', 'files');

    foreach ([$waiting, $active, $finished] as $run) {
        line()->stop($run);
    }

    expect($waiting->fresh())->state->toBe(MacRunState::Stopped)->finished_at->not->toBeNull()
        ->and($active->fresh())->state->toBe(MacRunState::Running)->stop_requested_at->not->toBeNull()
        ->and($finished->fresh())->state->toBe(MacRunState::Passed)->stop_requested_at->toBeNull();
    Storage::disk('artifacts')->assertMissing($waiting->folder() . '/files.tar.gz');
});

test('finish ends an active run once and deletes its files', function () {
    $run = lineActive(BuildMac::factory()->create());
    Storage::disk('artifacts')->put($run->folder() . '/files.tar.gz', 'files');
    Storage::disk('artifacts')->put($run->folder() . '/log.txt', 'log');

    expect(line()->finish($run, MacRunState::Failed, 65, 'Tests failed'))->toBeTrue()
        ->and(line()->finish($run, MacRunState::Passed, 0, null))->toBeFalse()
        ->and($run->fresh())->state->toBe(MacRunState::Failed)->exit_code->toBe(65)->error->toBe('Tests failed')->finished_at->not->toBeNull()
        ->and(line()->finish(lineRun(), MacRunState::Passed, 0, null))->toBeFalse();
    Storage::disk('artifacts')->assertMissing($run->folder() . '/files.tar.gz');
    Storage::disk('artifacts')->assertExists($run->folder() . '/log.txt');
});

// Sweep

test('the sweep fails the runs of a Mac that is gone', function (Closure $lose) {
    $mac = BuildMac::factory()->create();
    BuildMac::factory()->create();
    $run = lineActive($mac);
    $asked = lineActive($mac);
    $asked->update(['stop_requested_at' => now()]);
    $lose($mac);

    line()->sweep();

    expect($run->fresh())->state->toBe(MacRunState::Failed)->error->toBe(MAC_SILENT)
        ->and($asked->fresh()->state)->toBe(MacRunState::Stopped);
})->with([
    'silent' => [fn (BuildMac $mac) => $mac->update(['last_reported_at' => now()->subSeconds(BuildMac::SILENT_SECONDS + 1)])],
    'removed' => [fn (BuildMac $mac) => $mac->delete()],
]);

test('the sweep fails a run past its limit', function (MacRunState $state, int $minutes, bool $fails) {
    $run = lineActive(BuildMac::factory()->create(), state: $state);
    $run->update(['minutes' => 10, $state === MacRunState::Starting ? 'claimed_at' : 'started_at' => now()->subMinutes($minutes)]);

    line()->sweep();

    expect($run->fresh()->error)->toBe($fails ? MAC_TOO_LONG : null);
})->with([
    [MacRunState::Starting, 29, false],
    [MacRunState::Starting, 31, true],
    [MacRunState::Running, 14, false],
    [MacRunState::Running, 16, true],
]);

test('the sweep settles runs that nobody waits for', function () {
    BuildMac::factory()->create();
    $run = lineRun(Thread::factory()->closed()->create());

    line()->sweep();

    expect($run->fresh()->state)->toBe(MacRunState::Stopped);
});

test('the sweep fails waiting runs that no Mac can serve', function (array $macs, ?string $error) {
    foreach ($macs as $mac) {
        BuildMac::factory()->create($mac);
    }
    $run = lineRun();

    line()->sweep();
    $this->travel(30)->seconds();
    BuildMac::query()->where('last_reported_at', '>', now()->subMinute())->update(['last_reported_at' => now()]);
    line()->sweep();

    expect($run->fresh()->error)->toBe($error)
        ->and($run->fresh()->state)->toBe($error === null ? MacRunState::Waiting : MacRunState::Failed);
})->with([
    'no Mac' => [[], MAC_NONE_ANSWERS],
    'paused' => [[['state' => 'paused']], MAC_NONE_ANSWERS],
    'full disk without a VM' => [[['free_disk_bytes' => 0]], MAC_NONE_CAN],
    'a problem' => [[['problem' => 'No licence']], MAC_NONE_CAN],
    'full disk with a VM' => [[['free_disk_bytes' => 0, 'vms' => ['abc']]], null],
    'all slots busy' => [[[]], null],
]);

test('the sweep ends a run as stopped when its stop is not confirmed for two minutes', function (int $seconds, MacRunState $state) {
    $run = lineActive(BuildMac::factory()->create());
    $run->update(['stop_requested_at' => now()->subSeconds($seconds)]);

    line()->sweep();

    expect($run->fresh())->state->toBe($state)->error->toBeNull();
})->with([[119, MacRunState::Running], [121, MacRunState::Stopped]]);

test('a Mac with an active run can still serve, so a waiting run keeps waiting', function (array $mac) {
    allowMac();
    lineActive(BuildMac::factory()->create($mac));
    $waiting = lineRun();

    line()->sweep();

    expect($waiting->fresh()->state)->toBe(MacRunState::Waiting)
        ->and(line()->queue(Thread::factory()->create(), 'make', ['.'], archive())->state)->toBe(MacRunState::Waiting);
})->with(['with a problem' => [['problem' => 'No licence']], 'with a full disk' => [['free_disk_bytes' => 0]]]);

test('a sweep after a pause does not take quiet Macs for silent ones', function (?int $sweptSecondsAgo, bool $trusts) {
    $sweptSecondsAgo === null ? Cache::forget('mac-line:swept-at') : Cache::put('mac-line:swept-at', now()->subSeconds($sweptSecondsAgo)->getTimestamp());
    $mac = BuildMac::factory()->silent()->create();
    $active = lineActive($mac);
    $waiting = lineRun();
    $late = lineActive($mac, state: MacRunState::Starting);
    $late->update(['claimed_at' => now()->subHour()]);
    $abandoned = lineRun(Thread::factory()->closed()->create());

    line()->sweep();

    expect($active->fresh()->error)->toBe($trusts ? MAC_SILENT : null)
        ->and($waiting->fresh()->error)->toBe($trusts ? MAC_NONE_ANSWERS : null)
        ->and($late->fresh()->error)->toBe($trusts ? MAC_SILENT : MAC_TOO_LONG)
        ->and($abandoned->fresh()->state)->toBe(MacRunState::Stopped);

    $this->travel(30)->seconds();
    line()->sweep();

    expect($active->fresh()->error)->toBe(MAC_SILENT)->and($waiting->fresh()->error)->toBe(MAC_NONE_ANSWERS);
})->with([[null, false], [61, false], [60, true], [30, true]]);

test('a sweep after a pause leaves the waiting runs for the next one to judge', function () {
    Cache::forget('mac-line:swept-at');
    BuildMac::factory()->create(['problem' => 'No licence']);
    BuildMac::factory()->silent()->create();
    $run = lineRun();

    line()->sweep();
    expect($run->fresh()->state)->toBe(MacRunState::Waiting);

    $this->travel(30)->seconds();
    line()->sweep();
    expect($run->fresh()->state)->toBe(MacRunState::Waiting);

    $this->travel(30)->seconds();
    line()->sweep();
    expect($run->fresh()->error)->toBe(MAC_NONE_CAN);
});

test('one sweep that sees no Mac that can serve fails nothing, also after a Mac could serve in between', function (Closure $recover) {
    $mac = BuildMac::factory()->create(['free_disk_bytes' => 0]);
    $run = lineRun();
    line()->sweep();

    $recover($mac);
    $mac->update(['free_disk_bytes' => 0]);
    $this->travel(30)->seconds();
    line()->sweep();

    expect($run->fresh()->state)->toBe(MacRunState::Waiting);
})->with([
    'seen by a sweep' => [function (BuildMac $mac): void {
        $mac->update(['free_disk_bytes' => 200 * 1024 ** 3]);
        line()->sweep();
    }],
    'seen only by a report' => [function (BuildMac $mac): void {
        // The report claims the run, so another one has to wait for the next sweep.
        $claimed = macReport($mac->refresh(), changes: ['free_disk_bytes' => 200 * 1024 ** 3])['run'];
        $claimed->update(['state' => MacRunState::Waiting, 'build_mac_id' => null, 'claimed_at' => null]);
    }],
]);

test('the command ends the runs that the sweep ends', function () {
    $run = lineRun(Thread::factory()->closed()->create());

    $this->artisan('yak:mac-runs')->assertSuccessful();

    expect($run->fresh()->state)->toBe(MacRunState::Stopped);
});

test('the sweep is scheduled every thirty seconds', function () {
    $event = collect(app(Schedule::class)->events())->first(fn (Event $event): bool => str_contains((string) $event->command, 'yak:mac-runs'));

    expect($event?->repeatSeconds)->toBe(30)
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->expiresAt)->toBe(1);

    $this->artisan('yak:mac-runs')->assertSuccessful();
});

// Whole lines

/**
 * Macs that do what their orders say, reporting in turn every five seconds until nothing waits.
 *
 * @param  list<BuildMac>  $macs
 * @param  array<int, int>  $more  thread id => runs still to queue after the one it has
 * @param  ?BuildMac  $goesSilent  stops reporting once it holds a VM and runs nothing, and comes back with it while another
 *                                 Mac runs the thread of that VM
 */
function workTheLine(array $macs, array $more = [], ?BuildMac $goesSilent = null): void
{
    // Only Macs that start empty can be held to one VM for each family.
    $startsEmpty = collect($macs)->every(fn (BuildMac $mac): bool => $mac->vmThreadIds() === []);
    $vms = $runs = [];

    foreach ($macs as $mac) {
        $vms[$mac->id] = $mac->vmThreadIds();
        $runs[$mac->id] = [];
    }

    $familyOf = Thread::query()->get()->mapWithKeys(fn (Thread $thread): array => [$thread->public_id => $thread->root_thread_id ?? $thread->id]);

    $silentSince = null;
    $isBack = false;

    for ($turn = 0; $turn < 400; $turn++) {
        $mac = $macs[$turn % count($macs)];
        test()->travel(5)->seconds();

        if ($mac->id === $goesSilent?->id && $silentSince !== null && ! $isBack) {
            $elsewhere = MacRun::query()->whereIn('state', MacRunState::ACTIVE)->where('build_mac_id', '!=', $mac->id)->get();
            // Long enough to count as silent, and another Mac took over one of its threads.
            $isBack = $turn - $silentSince > intdiv(BuildMac::SILENT_SECONDS, 5)
                && $elsewhere->contains(fn (MacRun $run): bool => in_array($run->thread->public_id, $vms[$mac->id], true));

            if (! $isBack) {
                continue;
            }
        }

        foreach ($runs[$mac->id] as $id => $state) {
            if ($state === 'running') {
                line()->finish(MacRun::findOrFail($id), MacRunState::Passed, 0, null);
                unset($runs[$mac->id][$id]);
                $thread = MacRun::findOrFail($id)->thread;

                if (($more[$thread->id] ?? 0) > 0) {
                    $more[$thread->id]--;
                    lineRun($thread);
                }
            }
        }

        // It goes silent between the end of a run and its next report.
        if ($silentSince === null && $mac->id === $goesSilent?->id && $turn > 4 && $runs[$mac->id] === [] && $vms[$mac->id] !== []) {
            $silentSince = $turn;

            continue;
        }

        $orders = macReport($mac, $vms[$mac->id], $runs[$mac->id]);

        expect($orders['stopRuns'])->toBe([]);
        $vms[$mac->id] = array_values(array_diff($vms[$mac->id], $orders['deleteVms']));
        $runs[$mac->id] = array_map(fn (): string => 'running', $runs[$mac->id]);

        if ($orders['run'] !== null) {
            $runs[$mac->id][$orders['run']->id] = 'starting';
            $vms[$mac->id] = array_values(array_unique([...$vms[$mac->id], $orders['run']->thread->public_id]));
        }

        foreach ($macs as $each) {
            expect(count($vms[$each->id]))->toBeLessThanOrEqual($each->slots);
        }

        $families = array_map(fn (string $vm): int => $familyOf[$vm], array_merge(...array_values($vms)));
        $active = MacRun::query()->whereIn('state', MacRunState::ACTIVE)->pluck('family_thread_id')->all();

        expect($active)->toBe(array_values(array_unique($active)));

        // A Mac that was silent may bring a second copy along.
        if ($startsEmpty && $silentSince === null) {
            expect($families)->toBe(array_values(array_unique($families)));
        }

        if (MacRun::query()->whereIn('state', MacRunState::UNFINISHED)->doesntExist()) {
            break;
        }
    }

    expect(MacRun::query()->where('state', '!=', MacRunState::Passed)->count())->toBe(0)
        ->and($goesSilent === null || $isBack)->toBeTrue();
}

test('two Macs that each hold a VM of the same family get both runs done', function () {
    [$parent, $child] = family();
    $macs = [BuildMac::factory()->create(['vms' => [$parent->public_id]]), BuildMac::factory()->create(['vms' => [$child->public_id]])];
    lineRun($parent);
    lineRun($child);

    workTheLine($macs);

    expect(MacRun::count())->toBe(2);
});

test('five threads in three families get all their runs done on two Macs', function () {
    [$first, $firstChild] = family();
    [$second, $secondChild] = family();
    $threads = [$first, $firstChild, $second, $secondChild, Thread::factory()->create()];

    foreach ($threads as $thread) {
        lineRun($thread);
    }

    workTheLine(
        [BuildMac::factory()->create(), BuildMac::factory()->create(['slots' => 2])],
        array_fill_keys(array_map(fn (Thread $thread): int => $thread->id, $threads), 1),
    );

    expect(MacRun::count())->toBe(10);
});

test('the line gets done when a Mac goes silent and comes back with its old VMs', function (int $silent) {
    [$first, $firstChild] = family();
    [$second, $secondChild] = family();
    $threads = [$first, $firstChild, $second, $secondChild, Thread::factory()->create()];

    foreach ($threads as $thread) {
        lineRun($thread);
    }

    $macs = [BuildMac::factory()->create(), BuildMac::factory()->create(['slots' => 2])];

    workTheLine($macs, array_fill_keys(array_map(fn (Thread $thread): int => $thread->id, $threads), 3), $macs[$silent]);

    expect(MacRun::count())->toBe(20);
})->with(['the Mac with one slot' => 0, 'the Mac with two slots' => 1]);

test('one thread gets all its runs done when its Mac goes silent and comes back with its VM', function () {
    $thread = Thread::factory()->create();
    lineRun($thread);
    $macs = [BuildMac::factory()->create(), BuildMac::factory()->create()];

    workTheLine($macs, [$thread->id => 3], $macs[0]);

    expect(MacRun::count())->toBe(4);
});

// Queue

function archive(string $contents = 'files'): string
{
    $path = tempnam(sys_get_temp_dir(), 'mac');
    file_put_contents($path, $contents);

    return $path;
}

function allowMac(?User $person = null, ?string $refusal = null): void
{
    test()->mock(MacAccess::class)->shouldReceive(['refusal' => $refusal, 'personFor' => $person]);
}

function refusedWith(Closure $queue): ?string
{
    try {
        $queue();
    } catch (MacRunRefused $refused) {
        return $refused->getMessage();
    }

    return null;
}

test('a queued run holds what the Mac needs and moves the files', function () {
    $jane = User::factory()->create();
    allowMac($jane);
    BuildMac::factory()->create();
    [, $child] = family();
    $turn = TaskRun::factory()->create(['thread_id' => $child->id, 'turn_state' => TurnState::Running]);
    RepositoryConfigFile::create(['repository_id' => $this->repository->id, 'name' => 'config.yml', 'content' => '', 'data' => ['mac' => ['setup' => 'brew install xcodegen']]]);
    $archive = archive();

    $run = line()->queue($child, 'xcodebuild test', ['App'], $archive, 30)->fresh();

    expect($run)
        ->thread_id->toBe($child->id)->family_thread_id->toBe($child->root_thread_id)->task_run_id->toBe($turn->id)
        ->user_id->toBe($jane->id)->command->toBe('xcodebuild test')->setup->toBe('brew install xcodegen')
        ->paths->toBe(['App'])->minutes->toBe(30)->state->toBe(MacRunState::Waiting)
        ->files_bytes->toBe(5)->files_sha256->toBe(hash('sha256', 'files'))
        ->and(File::exists($archive))->toBeFalse();
    Storage::disk('artifacts')->assertExists($run->folder() . '/files.tar.gz');
});

test('a thread of a person with write access queues a run', function () {
    askGitHubWhoOpensRepositories();
    $jane = User::factory()->withGitHub(101, 'jane')->create();
    letOpen($this->repository, RepositoryPermission::Write, $jane);
    BuildMac::factory()->create();
    $thread = Thread::factory()->create(['source' => ThreadSource::Dashboard, 'created_by_user_id' => $jane->id]);
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => $thread->repo]);
    $turn = TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $task->id, 'turn_state' => TurnState::Running]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $turn->id, 'author_user_id' => $jane->id, 'source' => 'thread', 'text' => 'Build']);

    expect(line()->queue($thread, 'make', ['.'], archive())->fresh())->user_id->toBe($jane->id)->minutes->toBe(60)->setup->toBeNull();
});

test('queue refuses with a sentence and leaves no row or file', function (Closure $arrange, string $sentence, int $minutes = 60) {
    allowMac();
    $mac = BuildMac::factory()->create();
    $thread = Thread::factory()->create();
    $archive = archive();
    $arrange($mac, $thread, $archive);
    $rows = MacRun::count();

    expect(refusedWith(fn () => line()->queue($thread, 'make', ['.'], $archive, $minutes)))->toBe($sentence)
        ->and(MacRun::count())->toBe($rows)
        ->and(Storage::disk('artifacts')->allFiles())->toBe([])
        ->and(File::exists($archive))->toBeFalse();
})->with([
    'access' => [fn () => allowMac(refusal: 'No.'), 'No.'],
    'no Mac answers' => [fn (BuildMac $mac) => $mac->update(['state' => 'paused']), 'No Mac answers right now. Finish without one and tell the person.'],
    'no Mac can take work' => [fn (BuildMac $mac) => $mac->update(['free_disk_bytes' => 0]), 'No Mac can take work right now. Finish without one and tell the person.'],
    'a run already' => [fn (BuildMac $mac, Thread $thread) => lineRun($thread), 'This thread already has a Mac run. Wait for it with mac_wait.'],
    'too large' => [function (BuildMac $mac, Thread $thread, string $archive): void {
        $handle = fopen($archive, 'r+');
        ftruncate($handle, MacLine::MAX_FILES_BYTES + 1);
        fclose($handle);
    }, 'The files are larger than 1 GB.'],
    'no minutes' => [fn () => null, 'A Mac run takes 1 to 120 minutes.', 0],
    'too many minutes' => [fn () => null, 'A Mac run takes 1 to 120 minutes.', 121],
]);

test('queue refuses a command or paths past their limits', function (string $command, array $paths, ?string $sentence) {
    allowMac();
    BuildMac::factory()->create();

    expect(refusedWith(fn () => line()->queue(Thread::factory()->create(), $command, $paths, archive())))->toBe($sentence);
})->with([
    'a command of 16 KB' => [str_repeat('a', 16 * 1024), ['.'], null],
    'a longer command' => [str_repeat('a', 16 * 1024 + 1), ['.'], 'The command is longer than 16 KB. Put it in a script in the repository.'],
    '50 paths of 255 characters' => ['make', array_fill(0, 50, str_repeat('é', 255)), null],
    '51 paths' => ['make', array_fill(0, 51, 'a'), 'A Mac run takes at most 50 paths of 255 characters.'],
    'a path of 256 characters' => ['make', [str_repeat('a', 256)], 'A Mac run takes at most 50 paths of 255 characters.'],
]);

test('a move that fails leaves no row', function () {
    allowMac();
    BuildMac::factory()->create();
    $archive = archive();
    File::partialMock()->shouldReceive('move')->andReturn(false);

    expect(fn () => line()->queue(Thread::factory()->create(), 'make', ['.'], $archive))->toThrow(RuntimeException::class)
        ->and(MacRun::count())->toBe(0);
});

test('the files are on the artifacts disk before the line is locked, and go with a refusal', function (Closure $refuse) {
    BuildMac::factory()->create();
    $archive = archive();
    test()->mock(MacAccess::class)->shouldReceive('refusal')->andReturnUsing(function () use ($archive, $refuse): string {
        expect(File::exists($archive))->toBeFalse()
            ->and(Storage::disk('artifacts')->allFiles())->toHaveCount(1);

        return $refuse();
    });

    expect(fn () => line()->queue(Thread::factory()->create(), 'make', ['.'], $archive))->toThrow(RuntimeException::class, 'No.')
        ->and(Storage::disk('artifacts')->allFiles())->toBe([]);
})->with([
    'refused' => [fn () => 'No.'],
    'an error' => [fn () => throw new RuntimeException('No.')],
]);

test('a rename that fails leaves no row', function () {
    allowMac();
    BuildMac::factory()->create();
    File::partialMock()->shouldReceive('move')->andReturn(true, false);

    expect(fn () => line()->queue(Thread::factory()->create(), 'make', ['.'], archive()))->toThrow(RuntimeException::class)
        ->and(MacRun::count())->toBe(0);
});

test('the sweep drops files that a queue left behind an hour ago', function () {
    Storage::disk('artifacts')->put('mac-incoming/old', 'files');
    Storage::disk('artifacts')->put('mac-incoming/new', 'files');
    touch(Storage::disk('artifacts')->path('mac-incoming/old'), now()->subMinutes(61)->getTimestamp());

    line()->sweep();

    expect(Storage::disk('artifacts')->allFiles())->toBe(['mac-incoming/new']);
});

test('staged files are new, whatever time the archive had', function () {
    $archive = archive();
    touch($archive, now()->subYears(10)->getTimestamp());
    Storage::disk('artifacts')->put('written-before', '');

    $staged = app(MacRunFiles::class)->stage($archive);
    clearstatcache();

    expect(filemtime($staged))->toBeGreaterThanOrEqual(filemtime(Storage::disk('artifacts')->path('written-before')));
});

test('the sweep passes over a staged file that vanishes while it looks', function () {
    $disk = Mockery::mock(Storage::disk('artifacts'));
    $disk->shouldReceive('files')->once()->andReturn(['mac-incoming/gone']);
    Storage::set('artifacts', $disk);

    expect(fn () => line()->sweep())->not->toThrow(Throwable::class);
});

test('a place in line counts the waiting runs before it', function () {
    lineActive(BuildMac::factory()->create());
    $first = lineRun();
    $second = lineRun();

    expect([line()->placeInLine($first), line()->placeInLine($second)])->toBe([1, 2]);
});
