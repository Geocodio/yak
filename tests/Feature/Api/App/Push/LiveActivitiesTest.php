<?php

use App\Enums\RepositoryPermission;
use App\Enums\ThreadShareMode;
use App\Models\DeviceLiveActivity;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\ThreadSharing;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

const LIVE_ACTIVITIES_PATH = '/api/app/v1/live-activities';

beforeEach(function () {
    $this->user = User::factory()->create(['name' => 'Test person']);
    [$this->device, $this->headers] = phoneWithHeaders(['user_id' => $this->user->id]);
});

it('replaces the set of this phone, changes nothing on a repeat and clears it with an empty list', function () {
    [$a, $b, $c] = [privateThreadOf($this->user), privateThreadOf($this->user), privateThreadOf($this->user)];
    $old = CarbonImmutable::parse('2026-11-16 08:00:00', 'UTC');
    DeviceLiveActivity::factory()->create(['device_id' => $this->device->id, 'thread_id' => $a->id, 'started_at' => $old]);
    DeviceLiveActivity::factory()->create(['device_id' => $this->device->id, 'thread_id' => $b->id, 'source' => 'server', 'started_at' => $old]);
    $otherPhone = DeviceLiveActivity::factory()->create(['thread_id' => $a->id]);
    $body = ['threads' => [$b->public_id, $c->public_id]];
    $mine = fn () => DeviceLiveActivity::query()->where('device_id', $this->device->id)->get()->keyBy('thread_id');

    $this->putJson(LIVE_ACTIVITIES_PATH, $body, $this->headers)->assertNoContent();

    $rows = $mine();
    expect($rows->keys()->sort()->values()->all())->toBe([$b->id, $c->id])
        ->and($rows[$b->id]->started_at->equalTo($old))->toBeTrue()
        ->and($rows[$b->id]->source)->toBe('server')
        ->and($rows[$c->id]->source)->toBe('app');

    $this->travel(5)->minutes();
    $this->putJson(LIVE_ACTIVITIES_PATH, $body, $this->headers)->assertNoContent();
    expect($mine())->toHaveCount(2)
        ->and($mine()[$c->id]->updated_at->equalTo($rows[$c->id]->updated_at))->toBeTrue();

    $this->putJson(LIVE_ACTIVITIES_PATH, ['threads' => [], 'extra' => 1], $this->headers)->assertNoContent();
    expect(DeviceLiveActivity::query()->pluck('id')->all())->toBe([$otherPhone->id]);
});

it('drops hidden, closed off and unknown threads without a word, and takes a shared one', function () {
    askGitHubWhoOpensRepositories();
    $repository = Repository::factory()->create(['slug' => 'example/secret', 'github_full_name' => 'example/secret']);
    $owner = User::factory()->create();
    letOpen($repository, RepositoryPermission::Write, $owner);
    letOpen(Repository::factory()->create(['slug' => 'example/open', 'github_full_name' => 'example/open']), RepositoryPermission::Write, $owner, $this->user);
    $hidden = privateThreadOf($owner, ['repo' => 'example/open']);
    $closedOff = Thread::factory()->create(['repo' => 'example/secret', 'owner_user_id' => $owner->id, 'created_by_user_id' => $owner->id]);
    $visible = privateThreadOf($this->user, ['repo' => 'example/open']);

    $accepted = $this->putJson(LIVE_ACTIVITIES_PATH, ['threads' => [$visible->public_id]], $this->headers)->assertNoContent();
    DeviceLiveActivity::query()->delete();
    $dropped = $this->putJson(LIVE_ACTIVITIES_PATH, ['threads' => [$hidden->public_id, $closedOff->public_id, 'zzzzzzzz']], $this->headers);

    expect([$dropped->status(), $dropped->getContent()])->toBe([$accepted->status(), $accepted->getContent()])
        ->and(DeviceLiveActivity::query()->count())->toBe(0);

    app(ThreadSharing::class)->apply($hidden, $owner, ThreadShareMode::People, [$this->user->id]);
    $this->putJson(LIVE_ACTIVITIES_PATH, ['threads' => [$hidden->public_id]], $this->headers)->assertNoContent();
    expect(DeviceLiveActivity::query()->sole()->thread_id)->toBe($hidden->id);
});

it('survives a locked device row and a server that starts the same activity at the same moment', function () {
    $thread = privateThreadOf($this->user);
    $atInsert = null;
    DB::beforeExecuting(function (string $query) use (&$atInsert): void {
        if ($atInsert !== null && str_starts_with($query, 'insert') && str_contains($query, 'device_live_activities')) {
            $run = $atInsert;
            $atInsert = null;
            $run();
        }
    });
    $body = ['threads' => [$thread->public_id]];

    $atInsert = fn () => throw lockWaitTimeout();
    $this->putJson(LIVE_ACTIVITIES_PATH, $body, $this->headers)
        ->assertStatus(503)
        ->assertJsonPath('error', 'unavailable')
        ->assertJsonPath('message', 'Yak is busy with another request for this device. Try again in a few seconds.');

    $atInsert = fn () => DeviceLiveActivity::factory()->create(['device_id' => $this->device->id, 'thread_id' => $thread->id, 'source' => 'server']);
    $this->putJson(LIVE_ACTIVITIES_PATH, $body, $this->headers)->assertNoContent();
    expect(DeviceLiveActivity::query()->sole()->source)->toBe('server');
});

it('refuses a list that does not fit', function () {
    $this->putJson(LIVE_ACTIVITIES_PATH, ['threads' => ['abcdefgh', 'abcdefgh']], $this->headers)->assertUnprocessable();

    expect(DeviceLiveActivity::query()->count())->toBe(0);
});
