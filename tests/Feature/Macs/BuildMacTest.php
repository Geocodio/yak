<?php

use App\Enums\MacRunState;
use App\Models\BuildMac;
use App\Models\MacRun;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

it('takes work only when it is active, answers and has no problem', function (Closure $mac, bool $takesWork) {
    $this->freezeSecond();

    expect($mac()->takesWork())->toBe($takesWork);
})->with([
    'ready' => [fn () => BuildMac::factory()->create(), true],
    'silent for 90 seconds' => [fn () => BuildMac::factory()->create(['last_reported_at' => now()->subSeconds(90)]), true],
    'paused' => [fn () => BuildMac::factory()->paused()->create(), false],
    'silent for 91 seconds' => [fn () => BuildMac::factory()->silent()->create(), false],
    'never reported' => [fn () => BuildMac::factory()->create(['last_reported_at' => null]), false],
    'with a problem' => [fn () => BuildMac::factory()->create(['problem' => 'No virtual machine support']), false],
    'with a full disk' => [fn () => BuildMac::factory()->create(['free_disk_bytes' => 0]), true],
]);

it('has disk for a new VM from 60 GB free', function () {
    expect(BuildMac::factory()->create(['free_disk_bytes' => 59 * 1024 ** 3])->hasDiskForVm())->toBeFalse()
        ->and(BuildMac::factory()->create(['free_disk_bytes' => 60 * 1024 ** 3])->hasDiskForVm())->toBeTrue()
        ->and(BuildMac::factory()->create(['free_disk_bytes' => null])->hasDiskForVm())->toBeFalse();
});

it('can serve when it takes work and has disk for a VM or holds one', function () {
    $full = ['free_disk_bytes' => 0];

    expect(BuildMac::factory()->create()->canServe(false))->toBeTrue()
        ->and(BuildMac::factory()->create($full + ['vms' => ['abc']])->canServe(false))->toBeTrue()
        ->and(BuildMac::factory()->create($full)->canServe(false))->toBeFalse()
        ->and(BuildMac::factory()->paused()->create(['vms' => ['abc']])->canServe(false))->toBeFalse()
        ->and(BuildMac::factory()->create($full + ['problem' => 'No licence'])->canServe(true))->toBeTrue()
        ->and(BuildMac::factory()->paused()->create()->canServe(true))->toBeFalse()
        ->and(BuildMac::factory()->silent()->create()->canServe(true))->toBeFalse();
});

it('lists the threads whose VM it holds and hides its token', function () {
    $mac = BuildMac::factory()->create()->fresh();

    expect($mac->vmThreadIds())->toBe([])
        ->and($mac->toArray())->not->toHaveKey('token_hash')
        ->and(BuildMac::generateToken())->toStartWith('yakmac_')->toHaveLength(47);
});

it('prunes old runs and runs whose thread is gone, with their files', function () {
    Storage::fake('artifacts');
    $mac = BuildMac::factory()->create();

    $old = MacRun::factory()->finished()->create(['finished_at' => now()->subDays(31)]);
    $orphan = MacRun::factory()->finished()->create();
    $orphan->thread->delete();
    $recent = MacRun::factory()->finished()->create(['finished_at' => now()->subDays(29)]);
    $running = MacRun::factory()->on($mac)->create();
    $unfinishedOrphan = MacRun::factory()->create(['thread_id' => null]);

    $runs = [$old, $orphan, $recent, $running, $unfinishedOrphan];
    foreach ($runs as $run) {
        Storage::disk('artifacts')->put($run->folder() . '/log.txt', 'log');
    }

    $this->artisan('model:prune', ['--model' => [MacRun::class]])->assertSuccessful();

    expect(MacRun::pluck('id')->all())->toEqualCanonicalizing([$recent->id, $running->id, $unfinishedOrphan->id]);
    Storage::disk('artifacts')->assertMissing([$old->folder() . '/log.txt', $orphan->folder() . '/log.txt']);
    Storage::disk('artifacts')->assertExists([$recent->folder() . '/log.txt', $running->folder() . '/log.txt']);
});

it('knows which states are active and which are finished', function () {
    $active = array_values(array_filter(MacRunState::cases(), fn (MacRunState $state) => $state->isActive()));
    $finished = array_values(array_filter(MacRunState::cases(), fn (MacRunState $state) => $state->isFinished()));

    expect($active)->toBe([MacRunState::Starting, MacRunState::Running])
        ->and($finished)->toBe([MacRunState::Passed, MacRunState::Failed, MacRunState::Stopped]);
});

it('prunes mac runs every day', function () {
    $prune = collect(app(Schedule::class)->events())
        ->first(fn (Event $event): bool => str_contains((string) $event->command, 'model:prune'));

    expect($prune->expression)->toBe('0 0 * * *')
        ->and($prune->command)->toContain('MacRun');
});

it('adds the indexes and foreign keys that a cut-off migration left out', function () {
    $migration = require database_path('migrations/2027_01_27_000001_create_mac_build_tables.php');
    $shape = fn (): array => collect(['build_macs', 'mac_runs'])->mapWithKeys(fn (string $table): array => [$table => [
        collect(Schema::getIndexes($table))->map(fn (array $index): array => [$index['columns'], $index['unique']])->sort()->values()->all(),
        collect(Schema::getForeignKeys($table))->map(fn (array $key): array => [$key['columns'], $key['foreign_table'], $key['on_delete']])->sort()->values()->all(),
    ]])->all();
    $complete = $shape();

    Schema::table('build_macs', fn (Blueprint $table) => $table->dropUnique(['token_hash']));
    Schema::table('mac_runs', function (Blueprint $table): void {
        $table->dropIndex(['state']);
        $table->dropForeign(['build_mac_id']);
    });
    expect($shape())->not->toEqual($complete);

    $migration->up();
    expect($shape())->toEqual($complete);

    $migration->up();
    expect($shape())->toEqual($complete);
});
