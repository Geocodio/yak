<?php

use App\DataTransferObjects\PreviewManifest;
use App\Enums\RepositoryRole;
use App\Enums\TaskStatus;
use App\Enums\ThreadKind;
use App\Enums\TurnState;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\ThreadShare;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\Preview\ThreadPreviewDevServer;
use App\Services\Threads\Preview\ThreadPreviewPanelState;
use Illuminate\Support\Facades\Cache;

beforeEach(function () {
    config(['yak.deployments.hostname_suffix' => 'yak.example.com']);
});

function panelState(Thread $thread, ?User $viewer = null): array
{
    return app(ThreadPreviewPanelState::class)->build($thread, $viewer ?? User::factory()->create());
}

function previewRunningThread(): Thread
{
    return Thread::factory()->paused()->create(['sandbox_state' => 'running']);
}

it('builds each state from recorded state', function (Closure $make, ?string $devState, string $state) {
    $thread = $make();
    if ($devState !== null) {
        Cache::put("thread-preview:state:{$thread->id}", $devState);
    }

    expect(panelState($thread)['state'])->toBe($state);
})->with([
    'ready' => [fn () => previewRunningThread(), 'ready', 'ready'],
    'asleep paused' => [fn () => Thread::factory()->paused()->create(), null, 'sandbox_asleep'],
    'asleep stopped' => [fn () => Thread::factory()->stopped()->create(), null, 'sandbox_asleep'],
    'waking' => [fn () => Thread::factory()->paused()->create(['sandbox_state' => 'starting']), null, 'waking_sandbox'],
    'starting dev server' => [fn () => previewRunningThread(), 'starting', 'starting_dev_server'],
    'failing' => [fn () => previewRunningThread(), 'failing', 'failing'],
    'no manifest' => [fn () => previewRunningThread(), 'no_manifest', 'no_manifest'],
    'invalid manifest' => [fn () => previewRunningThread(), 'invalid_manifest', 'invalid_manifest'],
    'destroyed' => [fn () => Thread::factory()->destroyed()->create(), null, 'destroyed'],
    'being created, before the first turn is written' => [fn () => YakTask::factory()->create(['thread_id' => Thread::factory()->create()->id, 'status' => TaskStatus::Running])->thread, null, 'not_created'],
    'not created, the first task was stopped' => [fn () => YakTask::factory()->create(['thread_id' => Thread::factory()->create()->id, 'status' => TaskStatus::Cancelled])->thread, null, 'not_started'],
    'not created, the account is at its limit' => [fn () => YakTask::factory()->create(['thread_id' => Thread::factory()->create(['blocked_reason' => 'usage_limit'])->id, 'status' => TaskStatus::Pending])->thread, null, 'not_started'],
    'not created, no free place' => [fn () => Thread::factory()->create(['blocked_reason' => 'waiting_for_sandbox']), null, 'waiting_for_slot'],
    'could not be created' => [fn () => Thread::factory()->create(['blocked_reason' => 'restore_failed']), null, 'create_failed'],
    'closed' => [fn () => Thread::factory()->paused()->closed()->create(), null, 'closed'],
    'local machine' => [fn () => Thread::factory()->ownedByDevice()->create(), null, 'local_machine'],
    'waiting for slot' => [fn () => Thread::factory()->paused()->create(['sandbox_state' => 'starting', 'blocked_reason' => 'waiting_for_sandbox']), null, 'waiting_for_slot'],
]);

it('gives the url only when the preview is reachable', function () {
    $thread = previewRunningThread();
    Cache::put("thread-preview:state:{$thread->id}", 'ready');
    $ready = panelState($thread);

    expect($ready['url'])->toStartWith('https://t-')->and($ready['host'])->toStartWith('t-');

    expect(panelState(Thread::factory()->destroyed()->create()))->toMatchArray(['url' => null, 'host' => null]);
});

it('carries the config values and the teleport command for a local machine thread', function () {
    config(['yak.threads.preview_safari_fallback' => false, 'yak.threads.awake_cap' => 8, 'yak.threads.person_awake_cap' => 4]);
    $thread = Thread::factory()->ownedByDevice()->create();
    $deviceOwner = $thread->ownerDevice->user;

    expect(panelState($thread))->toMatchArray(['teleportCommand' => null]);
    expect(panelState($thread, $deviceOwner))->toMatchArray([
        'safariFallback' => false,
        'awakeCap' => 8,
        'personAwakeCap' => 4,
        'teleportCommand' => "yak teleport {$thread->public_id}",
    ]);
});

it('lists children with their own sandbox as targets and skips research children', function () {
    $parent = previewRunningThread();
    $implement = Thread::factory()->child($parent)->paused()->create();
    $mockup = Thread::factory()->child($parent)->paused()->create(['kind' => ThreadKind::Mockup]);
    Thread::factory()->child($parent)->create(['kind' => ThreadKind::Research]);
    Thread::factory()->child($parent)->create();

    $targets = panelState($parent)['targets'];

    expect(array_column($targets, 'threadId'))->toBe([$parent->public_id, $implement->public_id, $mockup->public_id])
        ->and($targets[1]['state'])->toBe('sandbox_asleep');
});

it('lets whoever can see the thread restore a destroyed preview', function () {
    $owner = User::factory()->create();
    $thread = Thread::factory()->private($owner)->destroyed()->create();
    $guest = User::factory()->create();
    ThreadShare::factory()->create(['thread_id' => $thread->id, 'user_id' => $guest->id]);

    expect(panelState($thread, $owner)['canRestore'])->toBeTrue()
        ->and(panelState($thread, $guest)['canRestore'])->toBeTrue()
        ->and(panelState($thread, User::factory()->create())['canRestore'])->toBeFalse()
        ->and(panelState(Thread::factory()->paused()->closed()->create())['canRestore'])->toBeFalse();
});

it('offers a new try only for a sandbox that could not be created', function () {
    $owner = User::factory()->create();

    expect(panelState(Thread::factory()->private($owner)->create(['blocked_reason' => 'restore_failed']), $owner)['canRestore'])->toBeTrue()
        ->and(panelState(Thread::factory()->private($owner)->create(), $owner)['canRestore'])->toBeFalse();
});

it('uses the primary repository as the label', function () {
    expect(panelState(Thread::factory()->create(['repo' => 'acme/site']))['repoLabel'])->toBe('acme/site');
});

it('builds preview data only for people who may see the thread', function () {
    $thread = Thread::factory()->private()->create();

    $this->withoutVite()->actingAs(User::factory()->create())->get("/threads/{$thread->public_id}")->assertForbidden();
});

it('carries the manifest port and cold start command once the dev server has read them', function () {
    $thread = previewRunningThread();

    expect(panelState($thread))->toMatchArray(['port' => null, 'coldStartCommand' => null]);

    Cache::put("thread-preview:manifest:{$thread->id}", ['port' => 5173, 'coldStart' => 'pnpm dev']);

    expect(panelState($thread))->toMatchArray(['port' => 5173, 'coldStartCommand' => 'pnpm dev']);
});

function setupRequest(Thread $thread, string $intent, TurnState $turnState): void
{
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => $turnState]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'intent' => $intent]);
}

it('reports no setup request when the card never asked Claude', function () {
    expect(panelState(previewRunningThread())['setup'])->toBe(['intent' => null, 'isRunning' => false, 'endedWithoutManifest' => false]);
});

it('reports a running setup turn', function () {
    $thread = previewRunningThread();
    Cache::put("thread-preview:state:{$thread->id}", 'no_manifest');
    setupRequest($thread, 'add_preview_manifest', TurnState::Running);

    expect(panelState($thread)['setup'])->toBe(['intent' => 'add_preview_manifest', 'isRunning' => true, 'endedWithoutManifest' => false]);
});

it('reports a setup turn that ended with the manifest still missing', function () {
    $thread = previewRunningThread();
    Cache::put("thread-preview:state:{$thread->id}", 'no_manifest');
    setupRequest($thread, 'add_preview_manifest', TurnState::Completed);

    expect(panelState($thread)['setup'])->toBe(['intent' => 'add_preview_manifest', 'isRunning' => false, 'endedWithoutManifest' => true]);
});

it('does not report a failed setup once a manifest exists', function () {
    $thread = previewRunningThread();
    Cache::put("thread-preview:state:{$thread->id}", 'ready');
    setupRequest($thread, 'add_preview_manifest', TurnState::Completed);

    expect(panelState($thread)['setup']['endedWithoutManifest'])->toBeFalse();
});

it('lists one default app without declared apps', function () {
    $thread = previewRunningThread();
    Cache::put("thread-preview:state:{$thread->id}", 'ready');

    expect(panelState($thread)['apps'])->toBe([['name' => 'default', 'url' => panelState($thread)['url'], 'path' => '/', 'isDefault' => true, 'hasApi' => false]]);
});

it('lists declared apps with the default first and an app hostname for the others', function () {
    $thread = previewRunningThread();
    $thread->forceFill(['preview_hostname' => 't-abc.yak.example.com'])->save();
    Cache::put("thread-preview:state:{$thread->id}", 'ready');
    app(ThreadPreviewDevServer::class)->cacheManifest($thread, PreviewManifest::fromArray([
        'apps' => [['name' => 'api', 'path' => '/docs'], ['name' => 'web', 'default' => true]],
    ]));

    expect(panelState($thread)['apps'])->toBe([
        ['name' => 'web', 'url' => 'https://t-abc.yak.example.com/', 'path' => '/', 'isDefault' => true, 'hasApi' => false],
        ['name' => 'api', 'url' => 'https://t-abc--api.yak.example.com/', 'path' => '/docs', 'isDefault' => false, 'hasApi' => false],
    ]);
});

it('marks the apps with an api block, from the cached manifest or the stored settings', function () {
    $thread = previewRunningThread();
    Cache::put("thread-preview:state:{$thread->id}", 'ready');
    app(ThreadPreviewDevServer::class)->cacheManifest($thread, PreviewManifest::fromArray([
        'apps' => [['name' => 'web', 'default' => true], ['name' => 'api', 'api' => ['test_keys' => []]]],
    ]));

    expect(collect(panelState($thread)['apps'])->pluck('hasApi', 'name')->all())->toBe(['web' => false, 'api' => true]);
});

it('falls back to the stored settings of the repository for hasApi', function () {
    $thread = previewRunningThread();
    Cache::put("thread-preview:state:{$thread->id}", 'ready');
    Repository::factory()->create(['slug' => $thread->repo, 'preview_manifest' => ['port' => 3000, 'api' => ['test_keys' => []]]]);

    expect(panelState($thread)['apps'][0]['hasApi'])->toBeTrue();
});

it('gives no url to an app whose hostname would be too long', function () {
    $thread = previewRunningThread();
    $thread->forceFill(['preview_hostname' => 't-abc.yak.example.com'])->save();
    Cache::put("thread-preview:state:{$thread->id}", 'ready');
    app(ThreadPreviewDevServer::class)->cacheManifest($thread, PreviewManifest::fromArray([
        'apps' => [['name' => 'web', 'default' => true], ['name' => str_repeat('a', 62)]],
    ]));

    expect(panelState($thread)['apps'][1]['url'])->toBeNull();
});

it('gives every target the apps of its own sandbox on its own hostname', function () {
    $parent = previewRunningThread();
    $child = Thread::factory()->child($parent)->create(['sandbox_state' => 'running', 'preview_hostname' => 't-def.yak.example.com']);
    Cache::put("thread-preview:state:{$child->id}", 'ready');
    app(ThreadPreviewDevServer::class)->cacheManifest($child, PreviewManifest::fromArray([
        'apps' => [['name' => 'web', 'default' => true], ['name' => 'api']],
    ]));

    $targets = panelState($parent)['targets'];

    expect($targets[0]['apps'])->toHaveCount(1)
        ->and($targets[1]['apps'])->toBe([
            ['name' => 'web', 'url' => 'https://t-def.yak.example.com/', 'path' => '/', 'isDefault' => true, 'hasApi' => false],
            ['name' => 'api', 'url' => 'https://t-def--api.yak.example.com/', 'path' => '/', 'isDefault' => false, 'hasApi' => false],
        ]);
});

it('keeps the apps and the waking hint after a turn forgets the dev server state', function () {
    $thread = previewRunningThread();
    app(ThreadPreviewDevServer::class)->cacheManifest($thread, PreviewManifest::fromArray([
        'port' => 3000,
        'cold_start' => 'bin/serve',
        'apps' => [['name' => 'web', 'default' => true], ['name' => 'api', 'port' => 4000]],
    ]));

    app(ThreadPreviewDevServer::class)->forgetState($thread);
    $state = panelState($thread);

    expect(array_column($state['apps'], 'name'))->toBe(['web', 'api'])
        ->and($state['port'])->toBe(3000)
        ->and($state['coldStartCommand'])->toBe('bin/serve');
});

it('shows no app on an idea that only reads a repository, whatever its sandbox does', function (Closure $make) {
    $idea = $make();
    ThreadRepository::factory()->create(['thread_id' => $idea->id, 'repo' => 'acme/app', 'role' => RepositoryRole::Context]);
    Repository::factory()->create(['slug' => 'acme/app', 'preview_manifest' => ['port' => 3000]]);

    $state = panelState($idea);

    expect($state['state'])->toBe('no_manifest')->and($state['url'])->toBeNull()
        ->and($state['targets'][0]['state'])->toBe('no_manifest')->and($state['targets'][0]['url'])->toBeNull();
})->with([
    'running' => [fn () => Thread::factory()->idea()->create(['sandbox_state' => 'running'])],
    'asleep' => [fn () => Thread::factory()->idea()->paused()->create()],
    'stopped' => [fn () => Thread::factory()->idea()->stopped()->create()],
    'closed' => [fn () => Thread::factory()->idea()->paused()->closed()->create()],
    'destroyed' => [fn () => Thread::factory()->idea()->destroyed()->create()],
]);

it('keeps the app of an idea while its sandbox sleeps, also after the cached manifest is gone', function () {
    $idea = Thread::factory()->idea()->create(['sandbox_state' => 'running']);
    app(ThreadPreviewDevServer::class)->cacheManifest($idea, PreviewManifest::fromArray(['port' => 3000]));
    Cache::put("thread-preview:state:{$idea->id}", 'ready');

    expect(panelState($idea)['targets'][0]['state'])->toBe('ready');

    Cache::flush();
    $idea->update(['sandbox_state' => 'paused']);
    $target = panelState($idea->fresh())['targets'][0];

    expect($target['state'])->toBe('sandbox_asleep')->and($target['url'])->not->toBeNull();
});

it('shows a build of an idea as an app only when that build has one', function () {
    $idea = Thread::factory()->idea()->paused()->create();
    Repository::factory()->create(['slug' => 'acme/site', 'preview_manifest' => ['port' => 3000]]);
    $build = fn (array $attributes): Thread => Thread::factory()->child($idea)->paused()->create($attributes);
    $build(['repo' => 'acme/library', 'has_preview_app' => false]);
    $build(['repo' => 'acme/unread']);
    $build(['repo' => 'acme/app', 'has_preview_app' => true]);
    $build(['repo' => 'acme/site']);

    expect(array_column(panelState($idea)['targets'], 'state'))->toBe(['no_manifest', 'no_manifest', 'no_manifest', 'sandbox_asleep', 'sandbox_asleep']);
});

it('offers to restore the removed app of a build of an idea, and nothing for a build without an app', function () {
    $idea = Thread::factory()->idea()->paused()->create();
    Thread::factory()->child($idea)->destroyed()->create(['repo' => 'acme/app', 'has_preview_app' => true]);
    Thread::factory()->child($idea)->destroyed()->create(['repo' => 'acme/library', 'has_preview_app' => false]);

    [, $withApp, $withoutApp] = panelState($idea, $idea->owner)['targets'];

    expect($withApp)->toMatchArray(['state' => 'destroyed', 'canRestore' => true])
        ->and($withoutApp)->toMatchArray(['state' => 'no_manifest', 'canRestore' => false]);
});

it('gives search no preview address for an idea without an app', function () {
    $idea = Thread::factory()->idea()->paused()->create(['preview_hostname' => 't-abc.yak.example.com']);
    $panel = app(ThreadPreviewPanelState::class);

    expect($panel->loadedUrlFor($idea))->toBeNull();

    $idea->update(['has_preview_app' => true]);

    expect($panel->loadedUrlFor($idea))->toBe('https://t-abc.yak.example.com/');
});
