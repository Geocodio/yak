<?php

use App\Models\SandboxServer;
use App\Models\Thread;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('seeds the main server as local and accepting threads', function () {
    $local = SandboxServer::where('name', 'local')->sole();

    expect($local->accepts_threads)->toBeTrue()
        ->and($local->accepts_reviews)->toBeTrue()
        ->and($local->state->value)->toBe('active');
});

it('defaults the server of a capacity sample and an eviction to local', function () {
    DB::table('capacity_samples')->insert([
        'recorded_at' => now(), 'awake_count' => 1, 'awake_cap' => 2,
        'memory_total_bytes' => 1, 'memory_used_bytes' => 1, 'cpu_used_ratio' => 0.1,
    ]);
    DB::table('sandbox_evictions')->insert(['reason' => 'awake_cap', 'created_at' => now()]);

    expect(DB::table('capacity_samples')->value('server'))->toBe('local')
        ->and(DB::table('sandbox_evictions')->value('server'))->toBe('local');
});

it('refuses a second server with the same name', function () {
    SandboxServer::factory()->create(['name' => 'runner-1']);

    SandboxServer::factory()->create(['name' => 'runner-1']);
})->throws(UniqueConstraintViolationException::class);

it('stores a sandbox host on tasks and warmups and indexes it on threads', function () {
    expect(Schema::hasColumn('tasks', 'sandbox_host'))->toBeTrue()
        ->and(Schema::hasColumn('sandbox_warmups', 'sandbox_host'))->toBeTrue()
        ->and(Schema::hasIndex('threads', ['sandbox_host', 'sandbox_state']))->toBeTrue();
});

it('indexes the container of a thread, so an update by container locks only the threads that share it', function () {
    expect(Schema::hasIndex('threads', ['sandbox_container']))->toBeTrue();
});

it('moves a thread with a free label to local when the migration runs again', function () {
    $thread = Thread::factory()->create(['sandbox_host' => 'my-remote']);
    $other = Thread::factory()->create(['sandbox_host' => null]);

    (require database_path('migrations/2027_01_19_000001_create_sandbox_servers_table.php'))->up();

    expect($thread->fresh()->sandbox_host)->toBe('local')
        ->and($other->fresh()->sandbox_host)->toBeNull();
});
