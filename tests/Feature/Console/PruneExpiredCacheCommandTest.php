<?php

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

it('deletes the cache rows that expired and keeps the others', function (): void {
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

it('leaves another cache store alone', function (): void {
    $this->artisan('yak:prune-expired-cache')->expectsOutputToContain('Pruned 0 expired')->assertSuccessful();
});
