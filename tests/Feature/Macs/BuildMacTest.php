<?php

use App\Enums\MacRunState;
use App\Models\BuildMac;
use App\Models\MacRun;
use Illuminate\Support\Facades\Storage;

it('takes work only when it is active, answers, has no problem and has room', function (Closure $mac, bool $takesWork) {
    $this->freezeSecond();

    expect($mac()->takesWork())->toBe($takesWork);
})->with([
    'ready' => [fn () => BuildMac::factory()->create(), true],
    'silent for 90 seconds' => [fn () => BuildMac::factory()->create(['last_reported_at' => now()->subSeconds(90)]), true],
    'paused' => [fn () => BuildMac::factory()->paused()->create(), false],
    'silent for 91 seconds' => [fn () => BuildMac::factory()->silent()->create(), false],
    'never reported' => [fn () => BuildMac::factory()->create(['last_reported_at' => null]), false],
    'with a problem' => [fn () => BuildMac::factory()->create(['problem' => 'No virtual machine support']), false],
    'with 59 GB free' => [fn () => BuildMac::factory()->create(['free_disk_bytes' => 59 * 1024 ** 3]), false],
    'with 60 GB free' => [fn () => BuildMac::factory()->create(['free_disk_bytes' => 60 * 1024 ** 3]), true],
]);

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
    expect(file_get_contents(base_path('routes/console.php')))->toContain('MacRun::class');
});
