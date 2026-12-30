<?php

use App\Enums\RepositoryRole;
use App\Enums\TaskStatus;
use App\Enums\ThreadKind;
use App\Enums\TurnState;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\ThreadShare;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\Preview\ThreadPreviewPanelState;
use Illuminate\Support\Facades\Cache;

beforeEach(function () {
    config(['yak.deployments.hostname_suffix' => 'yak.example.com']);
    $this->viewer = User::factory()->create();
});

function previewPanel(Thread $thread, ?User $viewer = null): array
{
    return app(ThreadPreviewPanelState::class)->build($thread, $viewer ?? test()->viewer);
}

/** @param  array<string, mixed>  $attributes */
function previewStatePanelThread(string $devServerState, array $attributes = []): Thread
{
    $thread = previewSandboxThread(['preview_hostname' => 't-panel00001.yak.example.com', ...$attributes]);
    cachePreviewState($thread, $devServerState, manifest: null);

    return $thread;
}

it('names each state from what is recorded, with an address only while the preview can be opened', function (Closure $make, string $state, bool $hasUrl) {
    $panel = previewPanel($make());

    expect($panel['state'])->toBe($state)
        ->and($panel['url'] !== null)->toBe($hasUrl)
        ->and($panel['host'] !== null)->toBe($hasUrl);
})->with([
    'ready' => [fn () => previewStatePanelThread('ready'), 'ready', true],
    'starting the dev server' => [fn () => previewStatePanelThread('starting'), 'starting_dev_server', true],
    'paused' => [fn () => Thread::factory()->paused()->create(), 'sandbox_asleep', true],
    'stopped' => [fn () => Thread::factory()->stopped()->create(), 'sandbox_asleep', true],
    'waking' => [fn () => Thread::factory()->paused()->create(['sandbox_state' => 'starting']), 'waking_sandbox', true],
    'failing' => [fn () => previewStatePanelThread('failing'), 'failing', false],
    'no manifest' => [fn () => previewStatePanelThread('no_manifest'), 'no_manifest', false],
    'invalid manifest' => [fn () => previewStatePanelThread('invalid_manifest'), 'invalid_manifest', false],
    'destroyed' => [fn () => Thread::factory()->destroyed()->create(), 'destroyed', false],
    'being created' => [fn () => YakTask::factory()->create(['thread_id' => Thread::factory()->create()->id, 'status' => TaskStatus::Running])->thread, 'not_created', false],
    'the first task was stopped' => [fn () => YakTask::factory()->create(['thread_id' => Thread::factory()->create()->id, 'status' => TaskStatus::Cancelled])->thread, 'not_started', false],
    'the account is at its limit' => [fn () => YakTask::factory()->create(['thread_id' => Thread::factory()->create(['blocked_reason' => 'usage_limit'])->id, 'status' => TaskStatus::Pending])->thread, 'not_started', false],
    'no free place for a new sandbox' => [fn () => Thread::factory()->create(['blocked_reason' => 'waiting_for_sandbox']), 'waiting_for_slot', false],
    'no free place to wake' => [fn () => Thread::factory()->paused()->create(['sandbox_state' => 'starting', 'blocked_reason' => 'waiting_for_sandbox']), 'waiting_for_slot', false],
    'could not be created' => [fn () => Thread::factory()->create(['blocked_reason' => 'restore_failed']), 'create_failed', false],
    'closed' => [fn () => Thread::factory()->paused()->closed()->create(), 'closed', false],
    'local machine' => [fn () => Thread::factory()->ownedByDevice()->create(), 'local_machine', false],
]);

it('carries the limits, the repository and the manifest hint, and the teleport command for the owner of the machine only', function () {
    config(['yak.threads.preview_safari_fallback' => false, 'yak.threads.awake_cap' => 8, 'yak.threads.person_awake_cap' => 4]);
    $thread = Thread::factory()->ownedByDevice()->create(['repo' => 'acme/site']);

    expect(previewPanel($thread))->toMatchArray(['teleportCommand' => null, 'port' => null, 'coldStartCommand' => null]);

    Cache::put("thread-preview:manifest:{$thread->id}", ['port' => 5173, 'coldStart' => 'pnpm dev']);

    expect(previewPanel($thread, $thread->ownerDevice->user))->toMatchArray([
        'repoLabel' => 'acme/site', 'safariFallback' => false, 'awakeCap' => 8, 'personAwakeCap' => 4,
        'port' => 5173, 'coldStartCommand' => 'pnpm dev', 'teleportCommand' => "yak teleport {$thread->public_id}",
    ]);
});

it('offers a restore to whoever can see a thread whose sandbox is gone', function () {
    $thread = Thread::factory()->private($this->viewer)->destroyed()->create();
    $guest = User::factory()->create();
    ThreadShare::factory()->create(['thread_id' => $thread->id, 'user_id' => $guest->id]);

    expect(previewPanel($thread)['canRestore'])->toBeTrue()
        ->and(previewPanel($thread, $guest)['canRestore'])->toBeTrue()
        ->and(previewPanel($thread, User::factory()->create())['canRestore'])->toBeFalse();
});

it('offers a new try for a sandbox that could not be created, and nothing for one that is to come or closed', function (array $attributes, bool $canRestore) {
    $thread = Thread::factory()->private($this->viewer)->create($attributes);

    expect(previewPanel($thread)['canRestore'])->toBe($canRestore);
})->with([
    'could not be created' => [['blocked_reason' => 'restore_failed'], true],
    'not started' => [[], false],
    'closed' => [['status' => 'closed', 'sandbox_state' => 'destroyed'], false],
]);

it('lists children with their own sandbox and their own apps, without research children', function () {
    $parent = previewStatePanelThread('ready');
    $implement = Thread::factory()->child($parent)->paused()->create(['preview_hostname' => 't-child00001.yak.example.com']);
    $mockup = Thread::factory()->child($parent)->paused()->create(['kind' => ThreadKind::Mockup]);
    Thread::factory()->child($parent)->paused()->create(['kind' => ThreadKind::Research]);
    Thread::factory()->child($parent)->create();
    cachePreviewState($implement, 'ready', manifest: ['manifest' => ['port' => 3000, 'apps' => [['name' => 'web', 'default' => true], ['name' => 'api']]]]);

    $targets = previewPanel($parent)['targets'];

    expect(array_column($targets, 'threadId'))->toBe([$parent->public_id, $implement->public_id, $mockup->public_id])
        ->and($targets[1]['state'])->toBe('sandbox_asleep')
        ->and($targets[0]['apps'])->toHaveCount(1)
        ->and(array_column($targets[1]['apps'], 'url'))->toBe(['https://t-child00001.yak.example.com/', 'https://t-child00001--api.yak.example.com/']);
});

it('lists one default app when none are declared', function () {
    expect(previewPanel(previewStatePanelThread('ready'))['apps'])->toBe([
        ['name' => 'default', 'url' => 'https://t-panel00001.yak.example.com/', 'path' => '/', 'isDefault' => true, 'hasApi' => false],
    ]);
});

it('lists declared apps with the default first, its own host per app and none for a name too long for a host', function () {
    $thread = previewStatePanelThread('ready');
    $long = str_repeat('a', 62);
    cachePreviewState($thread, 'ready', manifest: ['manifest' => ['port' => 3000, 'apps' => [
        ['name' => 'api', 'path' => '/docs', 'api' => ['test_keys' => []]], ['name' => 'web', 'default' => true], ['name' => $long],
    ]]]);

    expect(previewPanel($thread)['apps'])->toBe([
        ['name' => 'web', 'url' => 'https://t-panel00001.yak.example.com/', 'path' => '/', 'isDefault' => true, 'hasApi' => false],
        ['name' => 'api', 'url' => 'https://t-panel00001--api.yak.example.com/', 'path' => '/docs', 'isDefault' => false, 'hasApi' => true],
        ['name' => $long, 'url' => null, 'path' => '/', 'isDefault' => false, 'hasApi' => false],
    ]);
});

it('takes the API mark from the stored settings of the repository before a manifest was read', function () {
    $thread = previewStatePanelThread('ready');
    Repository::factory()->create(['slug' => $thread->repo, 'preview_manifest' => ['port' => 3000, 'api' => ['test_keys' => []]]]);

    expect(previewPanel($thread)['apps'][0]['hasApi'])->toBeTrue();
});

it('reports the setup that the card asked Claude for', function (?TurnState $turn, string $devState, bool $isRunning, bool $endedWithoutManifest) {
    $thread = previewStatePanelThread($devState);
    if ($turn !== null) {
        runningPreviewSetup($thread, 'add_preview_manifest', $turn);
    }

    expect(previewPanel($thread)['setup'])->toBe([
        'intent' => $turn === null ? null : 'add_preview_manifest', 'isRunning' => $isRunning, 'endedWithoutManifest' => $endedWithoutManifest,
    ]);
})->with([
    'never asked' => [null, 'no_manifest', false, false],
    'still running' => [TurnState::Running, 'no_manifest', true, false],
    'ended without the file' => [TurnState::Completed, 'no_manifest', false, true],
    'ended with the file' => [TurnState::Completed, 'ready', false, false],
]);

it('shows no app on an idea that only reads a repository, whatever its sandbox does', function (?string $state) {
    $factory = Thread::factory()->idea();
    $idea = ($state === null ? $factory : $factory->{$state}())->create();
    ThreadRepository::factory()->create(['thread_id' => $idea->id, 'repo' => 'acme/app', 'role' => RepositoryRole::Context]);
    Repository::factory()->create(['slug' => 'acme/app', 'preview_manifest' => ['port' => 3000]]);

    $panel = previewPanel($idea);

    expect([$panel['state'], $panel['url'], $panel['targets'][0]['state'], $panel['targets'][0]['url']])->toBe(['no_manifest', null, 'no_manifest', null]);
})->with(['not created' => null, 'asleep' => 'paused', 'destroyed' => 'destroyed']);

it('keeps the app of an idea while its sandbox sleeps, also after the cached manifest is gone', function () {
    $idea = Thread::factory()->idea()->paused()->create(['has_preview_app' => true]);

    $target = previewPanel($idea)['targets'][0];

    expect($target['state'])->toBe('sandbox_asleep')->and($target['url'])->not->toBeNull();
});

it('shows a build of an idea as an app only when that build has one, and restores only those', function () {
    $idea = Thread::factory()->idea()->paused()->create();
    Repository::factory()->create(['slug' => 'acme/site', 'preview_manifest' => ['port' => 3000]]);
    $build = fn (string $state, array $attributes) => Thread::factory()->child($idea)->{$state}()->create($attributes);
    $build('paused', ['repo' => 'acme/library', 'has_preview_app' => false]);
    $build('paused', ['repo' => 'acme/unread']);
    $build('paused', ['repo' => 'acme/site']);
    $build('destroyed', ['repo' => 'acme/app', 'has_preview_app' => true]);
    $build('destroyed', ['repo' => 'acme/library', 'has_preview_app' => false]);

    $builds = array_slice(previewPanel($idea, $idea->owner)['targets'], 1);

    expect(array_column($builds, 'state'))->toBe(['no_manifest', 'no_manifest', 'sandbox_asleep', 'destroyed', 'no_manifest'])
        ->and(array_column($builds, 'canRestore'))->toBe([false, false, false, true, false]);
});

it('gives search no preview address for an idea without an app or a thread without a host', function () {
    $idea = Thread::factory()->idea()->paused()->create(['preview_hostname' => 't-panel00001.yak.example.com']);
    $panel = app(ThreadPreviewPanelState::class);

    expect($panel->loadedUrlFor($idea))->toBeNull()
        ->and($panel->loadedUrlFor(Thread::factory()->paused()->create()))->toBeNull();

    $idea->update(['has_preview_app' => true]);

    expect($panel->loadedUrlFor($idea))->toBe('https://t-panel00001.yak.example.com/');
});
