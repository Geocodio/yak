<?php

use App\DataTransferObjects\RepositoryAccessResult;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Services\Push\PushPayloadFactory;
use App\Services\Push\RepositoryRequestPush;
use App\Services\Threads\Repos\RepositoryCardPublisher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

require_once __DIR__ . '/../../../Support/RecapHelpers.php';

beforeEach(function () {
    $keyPair = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($keyPair, $privateKey);
    config()->set('yak.channels.github.app_id', '999');
    config()->set('yak.channels.github.private_key', $privateKey);
    config()->set('yak.channels.github.installation_id', 42);

    [$this->thread, $this->priya] = recapWorld();
    $this->admin = User::factory()->create(['is_admin' => true, 'name' => 'Ada Admin']);
    $this->otherAdmin = User::factory()->create(['is_admin' => true, 'name' => 'Bo Admin']);
    $this->visible = function (array $slugs): void {
        $fakes = [
            'api.github.com/app/installations/42/access_tokens' => Http::response(['token' => 'ghs_x', 'expires_at' => now()->addHour()->toIso8601String()], 201),
            'api.github.com/app' => Http::response(['slug' => 'yak-app']),
            ...installationFakes(['contents' => 'read'], $slugs),
        ];

        foreach ($slugs as $slug) {
            $fakes["api.github.com/repos/{$slug}"] = Http::response(['description' => 'Docs', 'private' => true, 'language' => 'PHP', 'default_branch' => 'main', 'pushed_at' => '2026-12-10T10:00:00Z']);
        }

        Http::fake([...$fakes, 'api.github.com/repos/*' => Http::response([], 404)]);
    };
    $this->denied = function (string $cause = 'not_in_yak') {
        app(RepositoryCardPublisher::class)->publishDenied($this->thread->id, 'acme/docs', 'changes', null, new RepositoryAccessResult(false, 'x', $cause, $cause === 'not_in_yak' ? ['description' => 'Docs', 'isPrivate' => true, 'language' => 'PHP', 'defaultBranch' => 'main', 'pushedAt' => null] : null));
    };
    $this->cards = fn (?Thread $thread = null): array => DB::table('thread_events')->where('thread_id', ($thread ?? $this->thread)->id)->where('type', 'repository')->orderBy('sequence')->get()
        ->map(fn (object $row): array => json_decode($row->payload, true))->all();
});

it('lists every admin, the install link for a missing app, and nobody who asked yet on a denied card', function () {
    ($this->visible)([]);
    ($this->denied)('app_missing');

    $card = ($this->cards)()[0];

    expect($card['cause'])->toBe('app_missing')
        ->and($card['github'])->toBeNull()
        ->and(collect($card['admins'])->pluck('name')->all())->toBe(['Ada Admin', 'Bo Admin'])
        ->and($card['installUrl'])->toBe('https://github.com/apps/yak-app/installations/new')
        ->and($card['askedBy'])->toBeNull()
        ->and($card['askedAt'])->toBeNull();
});

it('lets a member ask the admins once: every admin is pushed, the card names the asker, a repeat sends nothing', function () {
    ($this->visible)(['acme/docs']);
    ($this->denied)();
    $sent = [];
    $this->mock(RepositoryRequestPush::class, function ($mock) use (&$sent): void {
        $mock->shouldReceive('send')->andReturnUsing(function (User $admin, User $asker, string $repository, string $url) use (&$sent): void {
            $sent[] = [$admin->name, $asker->name, $repository, $url];
        });
    });

    $this->actingAs($this->priya)->post(route('threads.repository-access.ask', $this->thread), ['repo' => 'acme/docs'])->assertRedirect();
    $this->actingAs($this->priya)->post(route('threads.repository-access.ask', $this->thread), ['repo' => 'acme/docs'])->assertRedirect();

    $url = '/repos/create?repo=acme%2Fdocs&thread=' . $this->thread->public_id;
    expect($sent)->toBe([['Ada Admin', 'Priya Nair', 'acme/docs', $url], ['Bo Admin', 'Priya Nair', 'acme/docs', $url]])
        ->and(($this->cards)())->toHaveCount(2)
        ->and(($this->cards)()[1]['askedBy'])->toBe(['id' => $this->priya->id, 'name' => 'Priya Nair'])
        ->and(($this->cards)()[1]['askedAt'])->not->toBeNull()
        ->and(($this->cards)()[1]['state'])->toBe('no_access');
});

it('shows a push payload that names the asker and the repository but no thread', function () {
    $payload = app(PushPayloadFactory::class)->forRepositoryRequest('Priya Nair', 'acme/docs', '/repos/create?repo=acme%2Fdocs');

    expect($payload['body'])->toBe('Priya Nair asked for acme/docs to be connected to Yak.')
        ->and($payload['kind'])->toBe('account');
});

it('keeps who asked when the person checks again and the repository is still out of reach', function () {
    ($this->visible)([]);
    ($this->denied)();
    app(RepositoryCardPublisher::class)->publishDenied($this->thread->id, 'acme/docs', 'changes', null, new RepositoryAccessResult(false, 'x', 'not_in_yak'), ['id' => $this->priya->id, 'name' => 'Priya Nair'], now()->toIso8601String());

    $this->actingAs($this->priya)->post(route('threads.repository-access.check', $this->thread), ['repo' => 'acme/docs'])->assertRedirect();

    $card = collect(($this->cards)())->last();
    expect($card['cause'])->toBe('app_missing')
        ->and($card['askedBy']['name'])->toBe('Priya Nair')
        ->and($card['state'])->toBe('no_access');
});

it('refuses the card actions to a person who cannot drive the thread', function () {
    ($this->denied)();
    $this->thread->forceFill(['visibility' => 'private'])->save();

    $this->actingAs(User::factory()->create())->post(route('threads.repository-access.check', $this->thread), ['repo' => 'acme/docs'])->assertNotFound();
});

it('collapses the card and continues the thread by itself when a check finds the repository connected', function () {
    Repository::factory()->create(['slug' => 'acme/docs']);
    ($this->visible)(['acme/docs']);
    ($this->denied)();
    $turns = TaskRun::query()->where('thread_id', $this->thread->id)->count();

    $this->actingAs($this->priya)->post(route('threads.repository-access.check', $this->thread), ['repo' => 'acme/docs'])->assertRedirect();

    $latest = collect(($this->cards)())->last();
    $turn = TaskRun::query()->where('thread_id', $this->thread->id)->latest('id')->first();
    expect($latest['state'])->toBe('connected')
        ->and(TaskRun::query()->where('thread_id', $this->thread->id)->count())->toBe($turns + 1)
        ->and($turn->prompt)->toContain('acme/docs is now connected to Yak. Continue the request that needed it.');
});

it('continues only the threads that waited for the repository when it becomes ready', function () {
    $waiting = $this->thread;
    [$other] = recapWorld();
    $unrelated = $other;
    app(RepositoryCardPublisher::class)->publishDenied($unrelated->id, 'acme/other', 'changes', null, new RepositoryAccessResult(false, 'x', 'not_in_yak'));
    ($this->denied)();
    $repository = Repository::factory()->create(['slug' => 'acme/docs', 'setup_status' => 'running']);
    $before = fn (Thread $thread): int => TaskRun::query()->where('thread_id', $thread->id)->count();
    $waitingTurns = $before($waiting);
    $unrelatedTurns = $before($unrelated);

    $repository->update(['setup_status' => 'ready']);
    $repository->update(['setup_status' => 'pending']);
    $repository->update(['setup_status' => 'ready']);

    expect(collect(($this->cards)($waiting))->last()['state'])->toBe('connected')
        ->and($before($waiting))->toBe($waitingTurns + 1)
        ->and(collect(($this->cards)($unrelated))->last()['state'])->toBe('no_access')
        ->and($before($unrelated))->toBe($unrelatedTurns)
        ->and(PendingSteeringMessage::query()->where('text', 'like', '%acme/docs is now connected%')->count())->toBeLessThanOrEqual(1);
});
