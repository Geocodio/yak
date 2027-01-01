<?php

use App\Enums\PlacementReason;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Enums\TemplateCopyStatus;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadLockHolder;
use App\Enums\ThreadSandboxState;
use App\Models\ActionRun;
use App\Models\Repository;
use App\Models\SandboxServer;
use App\Models\SandboxTemplateCopy;
use App\Models\Thread;
use App\Models\ThreadPlacement;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Sandboxes\TemplateCopies;
use App\Services\Threads\ThreadPublishGuard;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\SavedPage;

/*
 * The servers pages that the page tests (tests/Pages/system) open. UPDATE_PAGE_FIXTURES=1 saves them again.
 */
beforeEach(function (): void {
    SavedPage::start();
    Queue::fake();
    // The bootstrap of the package asks for its metrics; here nobody answers.
    Http::fake(['localhost:9090/*' => Http::failedConnection()]);
    config([
        'yak.sandbox.servers' => 'runner-1,runner-2', 'yak.sandbox.base_extras_hash' => '',
        'yak.threads.awake_cap' => 10, 'yak.threads.person_awake_cap' => 5,
        'telemetry.enabled' => true,
    ]);
    $this->jane = User::factory()->admin()->create(['name' => 'Jane Cooper', 'email' => 'jane@example.com']);
    $this->priya = User::factory()->create(['name' => 'Priya Shah', 'email' => 'priya@example.com']);
    $this->actingAs($this->jane);
    Cache::put('yak:sandbox-pool:main', ['usedBytes' => 360 * 1024 ** 3, 'totalBytes' => 2000 * 1024 ** 3]);
    savedReading('runner-1');
    savedReading('runner-2');

    foreach ([$this->priya, $this->priya, $this->jane] as $index => $owner) {
        Thread::factory()->create(['owner_user_id' => $owner->id, 'sandbox_state' => ThreadSandboxState::Running, 'sandbox_container' => "yak-thread-{$index}"]);
    }

    $this->repositories = collect(['acme/api', 'acme/shop', 'acme/website'])->map(fn (string $slug): Repository => Repository::factory()->create([
        'slug' => $slug,
        'sandbox_snapshot' => 'yak-tpl-' . str_replace('/', '-', $slug) . '/ready-v1',
        'sandbox_base_version' => (int) config('yak.sandbox.base_version'),
        'sandbox_base_extras_hash' => '',
        'sandbox_built_limited' => false,
        'github_visibility' => 'private',
    ]));
});

/** @param  array<string, mixed>  $reading */
function savedReading(string $server, array $reading = []): void
{
    reachableServer($server, [
        'memory_total' => 128 * 1024 ** 3, 'memory_available' => 68 * 1024 ** 3, 'load1' => 10.9, 'cpu_threads' => 32,
        'pool_used' => 400 * 1024 ** 3, 'pool_total' => 1800 * 1024 ** 3, ...$reading,
    ]);
}

/**
 * The base image and one copy per repository, ready unless `$changes` says other for a slug or "base".
 *
 * @param  array<string, array<string, mixed>>  $changes
 */
function savedCopies(string $server, array $changes = []): void
{
    $version = (string) config('yak.sandbox.base_version', 1);
    $copies = [['base', null, 'yak-base/ready', $version, TemplateCopies::containerName('yak-base', $version)]];

    foreach (test()->repositories as $repository) {
        $template = explode('/', $repository->sandbox_snapshot)[0];
        $copies[] = [$repository->slug, $repository->id, $repository->sandbox_snapshot, '1', TemplateCopies::containerName($template, '1', $repository->id)];
    }

    foreach ($copies as [$key, $repositoryId, $source, $copyVersion, $container]) {
        SandboxTemplateCopy::factory()->ready()->create([
            'server' => $server, 'repository_id' => $repositoryId, 'source' => $source, 'version' => $copyVersion, 'container' => $container,
            'ready_at' => now()->subHours(3), ...$changes[$key] ?? [],
        ]);
    }
}

function savedServers(string $name, ?string $server = null): void
{
    SavedPage::matches("system/{$name}", test()->get($server === null ? route('servers.index') : route('servers.show', $server)), ['/telemetry-ui/api/v2/bootstrap']);
}

function savedFailure(): array
{
    return ['status' => TemplateCopyStatus::Failed, 'ready_at' => null, 'error' => 'There is not enough disk space on runner-1.', 'attempts' => 3, 'last_attempt_at' => now()->subMinutes(10)];
}

it('saves the page of one server', function (): void {
    config(['yak.sandbox.servers' => '']);

    savedServers('servers-one');
});

it('saves all servers', function (): void {
    savedCopies('runner-1');
    savedCopies('runner-2');
    SandboxServer::factory()->create(['name' => 'runner-1', 'accepts_threads' => true, 'awake_cap' => 14]);
    Thread::factory()->create(['owner_user_id' => $this->jane->id, 'sandbox_state' => ThreadSandboxState::Running, 'sandbox_host' => 'runner-1', 'sandbox_container' => 'yak-thread-9']);

    savedServers('servers');
});

it('saves all servers with the routes of threads', function (): void {
    savedCopies('runner-1');
    savedCopies('runner-2');
    SandboxServer::factory()->create(['name' => 'runner-1', 'accepts_threads' => true, 'awake_cap' => 1]);
    Thread::factory()->create(['owner_user_id' => $this->jane->id, 'sandbox_state' => ThreadSandboxState::Running, 'sandbox_host' => 'runner-1', 'sandbox_container' => 'yak-thread-9']);
    config(['yak.threads.awake_cap' => 3]);
    $routed = fn (string $title, array $placement, array $thread = []): ThreadPlacement => ThreadPlacement::factory()
        ->for(Thread::factory()->create(['title' => $title, 'repo' => 'acme/shop', 'owner_user_id' => $this->jane->id, ...$thread]))
        ->create(['created_at' => now()->subMinutes(20), ...$placement]);
    $routed('Update the invoice template', ['server' => 'local', 'reason' => PlacementReason::OnlyOption, 'compared' => [
        ['server' => 'local', 'awake' => 3, 'cap' => 10, 'cpu' => 22, 'memory' => 48, 'full' => 48, 'result' => 'Chosen'],
        ['server' => 'runner-1', 'awake' => 0, 'cap' => 14, 'cpu' => null, 'memory' => null, 'full' => null, 'result' => 'No answer'],
        ['server' => 'runner-2', 'awake' => 0, 'cap' => 10, 'cpu' => 34, 'memory' => 47, 'full' => 47, 'result' => 'Takes no threads'],
    ]]);
    $routed('Write the export tests', ['reason' => PlacementReason::Parent, 'compared' => []], ['parent_thread_id' => Thread::query()->value('id')]);
    $routed('Add CSV export to the orders page', []);
    Thread::factory()->create(['title' => 'Translate the checkout', 'repo' => 'acme/shop', 'owner_user_id' => $this->jane->id, 'blocked_reason' => ThreadBlockReason::WaitingForSandbox, 'blocked_at' => now()->subMinutes(2)]);

    savedServers('servers-routing');
});

it('saves all servers with problems', function (): void {
    savedReading('runner-1', ['pool_used' => 1640 * 1024 ** 3]);
    savedCopies('runner-1', ['acme/shop' => savedFailure()]);
    savedCopies('runner-2');
    app('test.reachable-servers')->offsetUnset('broker:host@runner-2');
    SandboxServer::factory()->create(['name' => 'runner-2', 'unreachable_since' => now()->subMinutes(27)]);
    Cache::forever('sandbox-server-answered:runner-2', now()->subMinutes(27)->getTimestamp());

    savedServers('servers-trouble');
});

it('saves a runner that is copying', function (): void {
    savedCopies('runner-1', [
        'acme/shop' => ['status' => TemplateCopyStatus::Copying, 'ready_at' => null, 'started_at' => now()->subSeconds(40), 'last_attempt_at' => now()->subSeconds(40)],
        'acme/website' => ['status' => TemplateCopyStatus::Pending, 'ready_at' => null],
    ]);

    savedServers('server-copying', 'runner-1');
});

it('saves a runner with a failed copy', function (): void {
    savedCopies('runner-1', ['acme/shop' => savedFailure()]);
    $copy = SandboxTemplateCopy::query()->where('status', TemplateCopyStatus::Failed)->sole();
    ActionRun::factory()->create(['subject_type' => $copy->getMorphClass(), 'subject_id' => $copy->id, 'kind' => 'template-copy', 'status' => 'failed', 'message' => $copy->error, 'finished_at' => now()]);

    savedServers('server-failed', 'runner-1');
});

it('saves a runner that drains', function (): void {
    savedCopies('runner-1');
    SandboxServer::factory()->draining()->create(['name' => 'runner-1', 'accepts_threads' => true]);
    $sandbox = fn (int $number, array $attributes = []): Thread => Thread::factory()->create([
        'sandbox_host' => 'runner-1', 'sandbox_container' => "yak-thread-1{$number}", 'sandbox_state' => ThreadSandboxState::Paused, 'title' => 'Sort the list of orders', ...$attributes,
    ]);
    $sandbox(1, ['sandbox_state' => ThreadSandboxState::Running, 'lock_holder' => ThreadLockHolder::Sandbox]);
    $sandbox(2);
    $sandbox(3, ['sandbox_state' => ThreadSandboxState::Stopped]);
    $failed = $sandbox(4, ['title' => 'Fix the invoice export', 'last_activity_at' => now()->subHour()]);
    Cache::put("wip-preserver:failure:{$failed->id}", ['text' => 'WIP push failed (exit 1): the branch is protected', 'pushed' => []]);
    $sandbox(5, ['visibility' => 'private', 'owner_user_id' => $this->priya->id, 'sandbox_state' => ThreadSandboxState::Stopped, 'unpushed_commits_error' => ThreadPublishGuard::HELD_MESSAGE]);
    YakTask::factory()->create(['mode' => TaskMode::Review, 'status' => TaskStatus::Running, 'sandbox_host' => 'runner-1']);

    savedServers('server-draining', 'runner-1');
});

it('saves a runner that is down', function (): void {
    savedCopies('runner-1');
    app('test.reachable-servers')->offsetUnset('broker:host@runner-1');
    SandboxServer::factory()->create(['name' => 'runner-1', 'unreachable_since' => now()->subMinutes(27)]);
    Cache::forever('sandbox-server-answered:runner-1', now()->subMinutes(27)->getTimestamp());

    savedServers('server-down', 'runner-1');
});

it('saves a runner that never answered', function (): void {
    app('test.reachable-servers')->offsetUnset('broker:host@runner-1');

    savedServers('server-never', 'runner-1');
});

it('saves a runner as a member sees it', function (): void {
    savedCopies('runner-1', ['acme/shop' => savedFailure()]);
    $this->actingAs($this->priya);

    savedServers('server-member', 'runner-1');
});
