<?php

use App\Enums\ThreadOwnerSide;
use App\Enums\ThreadSource;
use App\Http\Resources\ThreadOriginData;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\BackfillThreadOrigin;

it('filters threads by source and starter and hides repository research', function (): void {
    $user = User::factory()->create();
    $mine = Thread::factory()->create(['source' => 'slack', 'created_by_user_id' => $user->id])->id;
    $linear = Thread::factory()->create(['source' => 'linear', 'created_by_user_id' => $user->id])->id;
    $named = Thread::factory()->create(['source' => 'sentry', 'created_by_user_id' => null, 'starter_name' => 'Ada'])->id;
    $yak = Thread::factory()->create(['source' => 'slack', 'created_by_user_id' => null, 'starter_name' => null])->id;
    $research = Thread::factory()->create(['source' => 'repository_research', 'created_by_user_id' => null, 'starter_name' => 'Grace'])->id;
    $all = [$mine, $linear, $named, $yak, $research];
    $ids = fn ($query): array => $query->orderBy('id')->pluck('id')->all();

    expect($ids(Thread::query()->whereSources(['slack', 'linear', 'bogus'])))->toBe([$mine, $linear, $yak])
        ->and($ids(Thread::query()->whereSources(['bogus'])))->toBe($all)
        ->and($ids(Thread::query()->whereSources([])))->toBe($all)
        ->and($ids(Thread::query()->whereStarters(['user:' . $user->id])))->toBe([$mine, $linear])
        ->and($ids(Thread::query()->whereStarters(['name:Ada'])))->toBe([$named])
        ->and($ids(Thread::query()->whereStarters(['yak'])))->toBe([$yak])
        ->and($ids(Thread::query()->whereStarters(['name:Ada', 'yak'])))->toBe([$named, $yak])
        ->and($ids(Thread::query()->whereStarters([])))->toBe($all)
        ->and($ids(Thread::query()->whereSources(['slack'])->whereStarters(['user:' . $user->id])))->toBe([$mine])
        ->and($ids(Thread::query()->listed()))->toBe([$mine, $linear, $named, $yak]);
});

it('backfills origins from the request, the parent and the device, and keeps a source that exists', function (): void {
    $user = User::factory()->create();
    $requested = Thread::factory()->create(['created_by_user_id' => null]);
    YakTask::factory()->create(['thread_id' => $requested->id, 'source' => 'linear', 'external_id' => 'LINEAR-ENG-9', 'started_by_user_id' => $user->id]);
    $parent = Thread::factory()->create();
    $child = Thread::factory()->create(['parent_thread_id' => $parent->id]);
    $device = Thread::factory()->create(['owner_side' => ThreadOwnerSide::Device]);
    $plain = Thread::factory()->create();
    $kept = Thread::factory()->create(['source' => 'teleport']);

    app(BackfillThreadOrigin::class)();
    app(BackfillThreadOrigin::class)();

    expect($requested->refresh()->source)->toBe(ThreadSource::Linear)
        ->and($requested->source_reference)->toBe('ENG-9')
        ->and($requested->created_by_user_id)->toBe($user->id)
        ->and($requested->starter_name)->toBeNull()
        ->and($child->refresh()->source)->toBe(ThreadSource::Stack)
        ->and($device->refresh()->source)->toBe(ThreadSource::Teleport)
        ->and($plain->refresh()->source)->toBe(ThreadSource::Dashboard)
        ->and($kept->refresh()->source)->toBe(ThreadSource::Teleport);
});

it('shapes the source and starter of a thread row', function (): void {
    $user = User::factory()->create();
    $byUser = Thread::factory()->create(['source' => 'sentry', 'source_reference' => '123', 'source_url' => 'https://sentry.example.test/1', 'created_by_user_id' => $user->id]);
    $byName = Thread::factory()->make(['starter_name' => 'Ada', 'created_by_user_id' => null]);
    $byYak = Thread::factory()->make(['starter_name' => null, 'created_by_user_id' => null]);

    expect(ThreadOriginData::for($byUser))->toBe([
        'source' => ['key' => 'sentry', 'label' => 'Sentry', 'reference' => '123', 'url' => 'https://sentry.example.test/1'],
        'starter' => ['key' => 'user:' . $user->id, 'name' => $user->name, 'avatarUrl' => null],
    ])
        ->and(ThreadOriginData::for($byName)['starter'])->toBe(['key' => 'name:Ada', 'name' => 'Ada', 'avatarUrl' => null])
        ->and(ThreadOriginData::for($byYak)['starter'])->toBe(['key' => 'yak', 'name' => 'Yak', 'avatarUrl' => null]);
});
