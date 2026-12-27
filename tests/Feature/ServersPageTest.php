<?php

use App\Enums\TemplateCopyStatus;
use App\Jobs\Sandboxes\CopyTemplateToServerJob;
use App\Models\ActionRun;
use App\Models\CapacitySample;
use App\Models\Repository;
use App\Models\SandboxServer;
use App\Models\SandboxTemplateCopy;
use App\Models\User;
use App\Services\HealthCheck\HealthStatus;
use App\Services\HealthCheck\Registry;
use App\Services\Sandboxes\SandboxServers;
use App\Services\Sandboxes\TemplateCopies;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function (): void {
    Process::preventStrayProcesses();
    Http::preventStrayRequests();
    Queue::fake();
    $this->freezeSecond();
    config(['yak.sandbox.servers' => 'runner-1', 'yak.sandbox.base_extras_hash' => '']);
    $this->admin = User::factory()->admin()->create();
    reachableServer('runner-1');
});

function pageRepository(array $attributes = []): Repository
{
    return Repository::factory()->create([
        'slug' => 'secret-app',
        'name' => 'Secret app',
        'sandbox_snapshot' => 'yak-tpl-app/ready-v2',
        'sandbox_base_version' => (int) config('yak.sandbox.base_version'),
        'sandbox_base_extras_hash' => '',
        'sandbox_built_limited' => false,
        'github_visibility' => 'private',
        ...$attributes,
    ]);
}

function pageCopy(?Repository $repository, TemplateCopyStatus $status, array $attributes = []): SandboxTemplateCopy
{
    $version = (string) config('yak.sandbox.base_version', 1);

    return SandboxTemplateCopy::factory()->create([
        'repository_id' => $repository?->id,
        'source' => $repository === null ? 'yak-base/ready' : 'yak-tpl-app/ready-v2',
        'version' => $repository === null ? $version : '2',
        'container' => $repository === null ? TemplateCopies::containerName('yak-base', $version) : TemplateCopies::containerName('yak-tpl-app', '2', $repository->id),
        'status' => $status,
        ...$attributes,
    ]);
}

function runnerProps(Closure $assert, ?User $user = null): void
{
    test()->actingAs($user ?? test()->admin)->get(route('servers.show', 'runner-1'))->assertOk()->assertInertia($assert);
}

function runnerGivesNoAnswer(): void
{
    app('test.reachable-servers')->offsetUnset('broker:host@runner-1');
}

it('shows the values of the main server and of a runner', function (): void {
    Cache::put('yak:sandbox-pool:main', ['usedBytes' => 18, 'totalBytes' => 100]);
    pageCopy(null, TemplateCopyStatus::Ready);

    $this->actingAs($this->admin)->get(route('servers.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('System/Servers')
        ->where('selected', null)
        ->where('mainService', config('telemetry.service.name'))
        ->where('copies', null)
        ->where('servers.0.name', 'local')
        ->where('servers.0.label', 'Main server')
        ->where('servers.0.state', 'active')
        ->where('servers.0.disk', ['percent' => 18, 'total' => 100])
        ->where('servers.0.templates', null)
        ->where('servers.0.placesSandboxes', true)
        ->where('servers.1.name', 'runner-1')
        ->where('servers.1.state', 'active')
        ->where('servers.1.memory', ['percent' => 60, 'total' => 100])
        ->where('servers.1.cpu', ['percent' => 6, 'threads' => 8])
        ->where('servers.1.disk', ['percent' => 25, 'total' => 100])
        ->where('servers.1.templates', ['ready' => 1, 'total' => 1])
        ->where('servers.1.placesSandboxes', false));
});

it('says preparing while copies are missing, and counts wanted copies only', function (): void {
    pageCopy(null, TemplateCopyStatus::Ready);
    pageCopy(pageRepository(), TemplateCopyStatus::Copying, ['started_at' => now()]);
    pageCopy(null, TemplateCopyStatus::Ready, ['container' => 'yak-base-v0', 'version' => '0']);
    SandboxTemplateCopy::factory()->create(['status' => TemplateCopyStatus::Deleting]);

    runnerProps(fn (Assert $page) => $page
        ->where('servers.1.state', 'preparing')
        ->where('servers.1.templates', ['ready' => 1, 'total' => 2])
        ->has('copies', 2)
        ->where('copies.0.state', 'copying')
        ->where('copies.1.name', 'Base image'));
});

it('says preparing on a runner without any row', function (): void {
    runnerProps(fn (Assert $page) => $page->where('servers.1.state', 'preparing')->where('copies', []));
});

it('shows a failed copy as a problem, first in the list, with its next try', function (): void {
    pageCopy(null, TemplateCopyStatus::Ready);
    $copy = pageCopy(pageRepository(), TemplateCopyStatus::Failed, ['error' => 'There is not enough disk space on runner-1.', 'attempts' => 3, 'last_attempt_at' => now()]);
    ActionRun::factory()->create(['subject_type' => $copy->getMorphClass(), 'subject_id' => $copy->id, 'kind' => 'template-copy', 'status' => 'failed', 'message' => 'No space.']);

    runnerProps(fn (Assert $page) => $page
        ->where('servers.1.state', 'problem')
        ->where('servers.1.problem', '1 template copy failed')
        ->where('copies.0.name', 'secret-app')
        ->where('copies.0.error', 'There is not enough disk space on runner-1.')
        ->where('copies.0.attempts', 3)
        ->where('copies.0.nextTryAt', now()->addHour()->toIso8601String())
        ->where('copies.0.retry.message', 'No space.'));
});

it('shows no failed run while the row waits', function (): void {
    $copy = pageCopy(null, TemplateCopyStatus::Pending);
    ActionRun::factory()->create(['subject_type' => $copy->getMorphClass(), 'subject_id' => $copy->id, 'kind' => 'template-copy', 'status' => 'failed']);

    runnerProps(fn (Assert $page) => $page->where('copies.0.state', 'pending')->where('copies.0.retry', null));
});

it('shows a full disk as a problem', function (): void {
    reachableServer('runner-1', ['pool_used' => 91]);
    pageCopy(null, TemplateCopyStatus::Ready);

    runnerProps(fn (Assert $page) => $page->where('servers.1.state', 'problem')->where('servers.1.problem', 'The sandbox disk is over 90% full'));
});

it('tells a runner that is down from one that never answered', function (): void {
    pageCopy(null, TemplateCopyStatus::Ready);
    // The sync stamps both.
    SandboxServer::factory()->create(['name' => 'runner-1', 'unreachable_since' => now()->subMinutes(5)]);
    runnerGivesNoAnswer();

    runnerProps(fn (Assert $page) => $page->where('servers.1.state', 'never')->where('servers.1.unreachableSince', null));

    Cache::forever('sandbox-server-answered:runner-1', now()->subMinutes(5)->getTimestamp());

    runnerProps(fn (Assert $page) => $page
        ->where('servers.1.state', 'unreachable')
        ->where('servers.1.unreachableSince', now()->subMinutes(5)->toIso8601String())
        ->where('servers.1.memory', null)
        ->where('servers.1.templates', ['ready' => 1, 'total' => 1]));
});

it('opens with Redis down, and reads the runners as unreachable', function (): void {
    Redis::swap(Mockery::mock()->shouldReceive('connection')->andThrow(new RuntimeException('Redis is down'))->getMock());
    CapacitySample::query()->create(['server' => 'runner-1', 'recorded_at' => now(), 'awake_count' => 0, 'awake_cap' => 8, 'memory_total_bytes' => 1, 'memory_used_bytes' => 0, 'cpu_used_ratio' => 0, 'memory_floor_evictions' => 0]);

    runnerProps(fn (Assert $page) => $page->where('servers.1.state', 'unreachable'));
});

it('lists the old copy of a repository that became public, and no other copy that goes', function (): void {
    $public = pageRepository(['github_visibility' => 'public']);
    pageCopy($public, TemplateCopyStatus::Deleting);
    pageCopy(pageRepository(['slug' => 'gone', 'sandbox_snapshot' => 'yak-tpl-gone/ready-v1']), TemplateCopyStatus::Deleting);
    SandboxTemplateCopy::factory()->create(['status' => TemplateCopyStatus::Deleting]);

    runnerProps(fn (Assert $page) => $page
        ->has('copies', 1)
        ->where('copies.0.state', 'deleting')
        ->where('copies.0.note', 'This repository is public now, so its old copy must go. Yak no longer uses it and deletes it.'));
});

it('gives members the counts, and no copy or repository name', function (): void {
    pageCopy(pageRepository(), TemplateCopyStatus::Failed);

    $response = $this->actingAs(User::factory()->create())->get(route('servers.show', 'runner-1'));

    $response->assertInertia(fn (Assert $page) => $page
        ->where('copies', null)
        ->where('awakeSlots', null)
        ->where('servers.1.templates', ['ready' => 0, 'total' => 1]));
    expect($response->getContent())->not->toContain('secret-app')->not->toContain('Secret app')->not->toContain('yak-tpl-');
});

it('knows its servers', function (): void {
    $this->actingAs($this->admin)->get(route('servers.show', 'runner-9'))->assertNotFound();
    $this->get(route('servers.show', 'local'))->assertOk();
});

it('has no list with one server', function (): void {
    config(['yak.sandbox.servers' => '']);

    $this->actingAs($this->admin)->get(route('servers.show', 'local'))->assertRedirect(route('servers.index'));
});

it('redirects guests', function (): void {
    $this->get(route('servers.index'))->assertRedirect(route('login'));
});

it('queues one copy on "Try again", however often it is asked', function (): void {
    $copy = pageCopy(null, TemplateCopyStatus::Failed, ['last_attempt_at' => now()->subHour()]);

    $this->actingAs($this->admin)->post(route('servers.copies.retry', ['runner-1', $copy]))->assertRedirect();

    expect($copy->refresh()->status)->toBe(TemplateCopyStatus::Pending)
        ->and($copy->last_attempt_at->getTimestamp())->toBe(now()->getTimestamp());
    Queue::assertPushed(CopyTemplateToServerJob::class, fn (CopyTemplateToServerJob $job): bool => $job->copyId === $copy->id && $job->actionRunId === ActionRun::sole()->id);

    $this->post(route('servers.copies.retry', ['runner-1', $copy]))->assertStatus(422);
    Queue::assertPushed(CopyTemplateToServerJob::class, 1);
});

it('refuses "Try again" for members, another server and a copy that did not fail', function (): void {
    $failed = pageCopy(null, TemplateCopyStatus::Failed);
    $ready = SandboxTemplateCopy::factory()->ready()->create();

    $this->actingAs(User::factory()->create())->post(route('servers.copies.retry', ['runner-1', $failed]))->assertForbidden();
    $this->actingAs($this->admin)->post(route('servers.copies.retry', ['runner-2', $failed]))->assertNotFound();
    $this->post(route('servers.copies.retry', ['runner-1', $ready]))->assertStatus(422);
    Queue::assertNothingPushed();
});

it('has a health line only with runners', function (): void {
    expect(app(Registry::class)->ids())->toContain('sandbox-servers');

    config(['yak.sandbox.servers' => '']);
    app()->forgetInstance(SandboxServers::class);

    expect(app(Registry::class)->ids())->not->toContain('sandbox-servers');
});

it('reports the health of the runners', function (): void {
    $check = app(Registry::class)->get('sandbox-servers');

    expect($check->run()->status)->toBe(HealthStatus::Ok);

    pageCopy(null, TemplateCopyStatus::Failed);
    $warning = $check->run();
    expect($warning->status)->toBe(HealthStatus::Warn)
        ->and($warning->detail)->toBe('1 template copy failed on runner-1')
        ->and($warning->action?->url)->toBe(route('servers.index'));

    SandboxServer::factory()->create(['name' => 'runner-1', 'unreachable_since' => now()->setTime(14, 2)]);
    runnerGivesNoAnswer();
    $error = $check->run();
    expect($error->status)->toBe(HealthStatus::Error)
        ->and($error->detail)->toBe('runner-1 gives no answer since 14:02')
        ->and($error->action?->label)->toBe('Open servers');
});
