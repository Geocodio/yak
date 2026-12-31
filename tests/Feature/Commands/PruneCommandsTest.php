<?php

use App\Enums\ThreadStatus;
use App\Models\Observation;
use App\Models\SessionFile;
use App\Models\Thread;
use App\Services\SessionStore\SessionStore;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/** A thread with one stored session file, below a folder of its own. */
function threadWithSession(Thread $thread): Thread
{
    $session = 'a0a0a0a0-0000-4000-8000-000000000001';
    app(SessionStore::class)->append($thread, $session, "{$session}.jsonl", 0, "one\n", hash('sha256', "one\n"), hash('sha256', ''));

    return $thread;
}

describe('session store', function () {
    beforeEach(function () {
        $this->storePath = sys_get_temp_dir() . '/yak-prune-' . uniqid();
        config()->set('yak.threads.session_store_path', $this->storePath);
        config()->set('yak.threads.session_store_key', base64_encode(sodium_crypto_secretbox_keygen()));
    });

    afterEach(fn () => File::deleteDirectory($this->storePath));

    it('deletes the session files of a thread once it is closed longer than the retention', function (?int $setting, int $days) {
        if ($setting !== null) {
            config()->set('yak.threads.session_retention_days', $setting);
        }
        $closed = threadWithSession(Thread::factory()->closed()->create());
        $open = threadWithSession(Thread::factory()->create(['status' => ThreadStatus::Open, 'created_at' => now()->subYear()]));

        $this->travel($days - 1)->days();
        $this->artisan('yak:prune-session-store')->expectsOutputToContain('0 thread')->assertSuccessful();
        expect(SessionFile::query()->count())->toBe(2);

        $this->travel(2)->days();
        $this->artisan('yak:prune-session-store')->expectsOutputToContain('1 thread')->assertSuccessful();

        expect(SessionFile::query()->pluck('thread_id')->all())->toBe([$open->id])
            ->and(File::isDirectory("{$this->storePath}/{$closed->id}"))->toBeFalse();

        $this->artisan('yak:prune-session-store')->expectsOutputToContain('0 thread')->assertSuccessful();
    })->with(['thirty days by default' => [null, 30], 'a changed setting' => [7, 7]]);
});

it('deletes the expired rows of the database cache and keeps the others', function () {
    config(['cache.default' => 'database']);
    Cache::put('old', 'image', 60);
    Cache::put('new', 'image', 3600);
    Cache::forever('always', 'image');
    $this->travel(2)->minutes();

    $this->artisan('yak:prune-expired-cache')->expectsOutputToContain('Pruned 1 expired')->assertSuccessful();

    expect(DB::table('cache')->count())->toBe(2)
        ->and(Cache::get('new'))->toBe('image')
        ->and(Cache::get('always'))->toBe('image');
});

it('leaves another cache store alone', function () {
    $this->artisan('yak:prune-expired-cache')->expectsOutputToContain('Pruned 0 expired')->assertSuccessful();
});

it('deletes observations past the retention', function () {
    config()->set('yak.ci_scan.observation_retention_days', 30);
    Observation::factory()->create(['summary' => 'stale', 'created_at' => now()->subDays(31)]);
    Observation::factory()->create(['summary' => 'fresh', 'created_at' => now()->subDays(29)]);

    $this->artisan('yak:observations:prune')->expectsOutputToContain('Pruned 1 observation(s) older than 30 days.')->assertSuccessful();

    expect(Observation::pluck('summary')->all())->toBe(['fresh']);
});
