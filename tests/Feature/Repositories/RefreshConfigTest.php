<?php

use App\Jobs\RefreshRemoteReadJob;
use App\Models\Repository;
use App\Models\User;
use App\Services\Remote\RemoteAudience;
use App\Services\Remote\RemoteRead;
use App\Services\Repositories\RepositoryRemoteReads;
use App\Services\RepositoryConfig;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $this->actingAs(User::factory()->create(['is_admin' => true]));
});

test('refresh config clears the config head cache', function () {
    $repo = Repository::factory()->create();
    Cache::put(RepositoryConfig::headCacheKey($repo), str_repeat('1', 40));

    $this->post(route('repos.config.refresh', $repo))
        ->assertRedirect()
        ->assertSessionHas('success', 'Yak will read .yak/ again.');

    expect(Cache::has(RepositoryConfig::headCacheKey($repo)))->toBeFalse();
});

test('refresh config keeps the shown config and makes it due, with no GitHub call', function () {
    Queue::fake();
    Http::preventStrayRequests();
    $repo = Repository::factory()->create();
    $key = RepositoryRemoteReads::key($repo, 'yak-config');
    RemoteRead::put($key, ['state' => 'read']);

    $this->post(route('repos.config.refresh', $repo))->assertRedirect();

    expect(RemoteRead::read($key, 60, static fn () => [], RemoteAudience::forRepository($repo))['state'])->toBe('refreshing');
    Queue::assertPushed(RefreshRemoteReadJob::class);
    Http::assertNothingSent();
});
