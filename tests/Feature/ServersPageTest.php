<?php

use App\Enums\RepositoryPermission;
use App\Enums\TaskMode;
use App\Enums\TemplateCopyStatus;
use App\Http\Resources\ServersData;
use App\Jobs\Sandboxes\CopyTemplateToServerJob;
use App\Models\ActionRun;
use App\Models\CapacitySample;
use App\Models\Repository;
use App\Models\SandboxServer;
use App\Models\SandboxTemplateCopy;
use App\Models\User;
use App\Models\YakTask;
use App\Services\HealthCheck\HealthStatus;
use App\Services\HealthCheck\Registry;
use App\Services\Sandboxes\SandboxServers;
use App\Services\Sandboxes\TemplateCopies;
use App\Services\SandboxPoolUsage;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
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
        ->where('servers.0.reviews', 0)
        ->where('servers.1.name', 'runner-1')
        ->where('servers.1.state', 'active')
        ->where('servers.1.memory', ['percent' => 60, 'total' => 100])
        ->where('servers.1.cpu', ['percent' => 6, 'threads' => 8])
        ->where('servers.1.disk', ['percent' => 25, 'total' => 100])
        ->where('servers.1.templates', ['ready' => 1, 'total' => 1])
        ->where('servers.1.reviews', 0));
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
    ActionRun::factory()->create(['subject_type' => $copy->getMorphClass(), 'subject_id' => $copy->id, 'kind' => 'template-copy', 'status' => 'failed', 'message' => 'No space.', 'finished_at' => now()]);

    runnerProps(fn (Assert $page) => $page
        ->where('servers.1.state', 'problem')
        ->where('servers.1.problem', '1 template copy failed')
        ->where('servers.1.problemCount', 1)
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

it('shows no failed run that is older than the last try', function (): void {
    $copy = pageCopy(null, TemplateCopyStatus::Failed, ['error' => 'There is not enough disk space on runner-1.', 'last_attempt_at' => now()]);
    ActionRun::factory()->failed('The connection stopped.')->create(['subject_type' => $copy->getMorphClass(), 'subject_id' => $copy->id, 'kind' => 'template-copy', 'finished_at' => now()->subHour()]);

    runnerProps(fn (Assert $page) => $page
        ->where('copies.0.error', 'There is not enough disk space on runner-1.')
        ->where('copies.0.retry', null));
});

it('shows a full disk of the main server as a problem', function (int $used, string $state, ?string $problem): void {
    Cache::put('yak:sandbox-pool:main', ['usedBytes' => $used, 'totalBytes' => 100]);

    $this->actingAs($this->admin)->get(route('servers.index'))->assertInertia(fn (Assert $page) => $page
        ->where('servers.0.state', $state)
        ->where('servers.0.problem', $problem)
        ->where('servers.0.problemCount', $problem === null ? 0 : 1));
})->with([
    'at the limit' => [90, 'active', null],
    'over it' => [95, 'problem', 'The sandbox disk is over 90% full'],
]);

it('names a failed copy and a full disk together', function (): void {
    reachableServer('runner-1', ['pool_used' => 91]);
    pageCopy(null, TemplateCopyStatus::Failed);

    runnerProps(fn (Assert $page) => $page
        ->where('servers.1.problem', '1 template copy failed. The sandbox disk is over 90% full')
        ->where('servers.1.problemCount', 2));
});

it('hides a copy from an admin who cannot open its repository on GitHub', function (): void {
    askGitHubWhoOpensRepositories();
    $priya = User::factory()->admin()->withGitHub(102, 'priya')->create();
    $jane = User::factory()->admin()->withGitHub(101, 'jane')->create();
    $repository = pageRepository(['slug' => 'acme/secret', 'github_full_name' => 'acme/secret']);
    letOpen($repository, RepositoryPermission::Write, $jane);
    $copy = pageCopy($repository, TemplateCopyStatus::Failed);

    runnerProps(fn (Assert $page) => $page->where('copies', [])->where('servers.1.templates', ['ready' => 0, 'total' => 1]), $priya);
    $this->post(route('servers.copies.retry', ['runner-1', $copy]))->assertNotFound();
    Queue::assertNotPushed(CopyTemplateToServerJob::class);

    runnerProps(fn (Assert $page) => $page->where('copies.0.name', 'acme/secret'), $jane);
    $this->post(route('servers.copies.retry', ['runner-1', $copy]))->assertRedirect()->assertSessionHasNoErrors();
    Queue::assertPushed(CopyTemplateToServerJob::class, 1);
});

it('shows a full disk as a problem', function (): void {
    reachableServer('runner-1', ['pool_used' => 91]);
    pageCopy(null, TemplateCopyStatus::Ready);

    runnerProps(fn (Assert $page) => $page->where('servers.1.state', 'problem')->where('servers.1.problem', 'The sandbox disk is over 90% full')->where('servers.1.problemCount', 1));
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

    $this->post(route('servers.copies.retry', ['runner-1', $copy]))->assertSessionHasErrors(['copy' => 'This copy is being removed or is no longer failed.']);
    Queue::assertPushed(CopyTemplateToServerJob::class, 1);
});

it('refuses "Try again" for members, another server and a copy that did not fail', function (): void {
    $failed = pageCopy(null, TemplateCopyStatus::Failed);
    $ready = SandboxTemplateCopy::factory()->ready()->create();

    $this->actingAs(User::factory()->create())->post(route('servers.copies.retry', ['runner-1', $failed]))->assertForbidden();
    $this->actingAs($this->admin)->post(route('servers.copies.retry', ['runner-2', $failed]))->assertNotFound();
    $removed = SandboxTemplateCopy::factory()->create(['status' => TemplateCopyStatus::Deleting]);

    foreach ([$ready, $removed] as $copy) {
        $this->post(route('servers.copies.retry', ['runner-1', $copy]))->assertRedirect()->assertSessionHasErrors(['copy' => 'This copy is being removed or is no longer failed.']);
    }

    Queue::assertNothingPushed();
});

it('refuses "Try again" on a runner that gives no answer, and leaves the row', function (): void {
    $copy = pageCopy(null, TemplateCopyStatus::Failed);
    runnerGivesNoAnswer();

    $this->actingAs($this->admin)->post(route('servers.copies.retry', ['runner-1', $copy]))
        ->assertRedirect()
        ->assertSessionHasErrors(['copy' => 'runner-1 gives no answer, so Yak cannot copy to it now.']);

    expect($copy->refresh()->status)->toBe(TemplateCopyStatus::Failed)->and(ActionRun::count())->toBe(0);
    Queue::assertNothingPushed();
});

it('asks the same number of queries for 2 and for 12 repositories', function (): void {
    $this->actingAs($this->admin);
    $repository = function (int $number): void {
        $repository = pageRepository(['slug' => "app-{$number}", 'sandbox_snapshot' => "yak-tpl-app-{$number}/ready-v2"]);
        $copy = pageCopy($repository, TemplateCopyStatus::Failed, [
            'source' => "yak-tpl-app-{$number}/ready-v2",
            'container' => TemplateCopies::containerName("yak-tpl-app-{$number}", '2', $repository->id),
        ]);
        ActionRun::factory()->create(['subject_type' => $copy->getMorphClass(), 'subject_id' => $copy->id, 'kind' => 'template-copy', 'status' => 'failed']);
    };
    $queries = function (int $expected): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $props = app(ServersData::class)->for('runner-1', $this->admin);

        expect($props['copies'])->toHaveCount($expected);

        return count(DB::getQueryLog());
    };

    array_map($repository, [1, 2]);
    // The first call warms what is asked once, such as the person's access.
    $queries(2);
    $two = $queries(2);
    array_map($repository, range(3, 12));

    expect($queries(12))->toBe($two);
});

it('gives no disk for the main server when the cache fails', function (): void {
    $this->mock(SandboxPoolUsage::class)->shouldReceive('cached')->andThrow(new RuntimeException('Cache is down'));

    $this->actingAs($this->admin)->get(route('servers.index'))->assertOk()->assertInertia(fn (Assert $page) => $page->where('servers.0.disk', null));
});

it('treats a reading with impossible numbers as no answer', function (string $field, int $number): void {
    reachableServer('runner-1', [$field => $number]);

    $this->actingAs($this->admin)->get(route('servers.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('servers.1.memory', null)
        ->where('servers.1.disk', null));
})->with(['at', 'memory_total', 'memory_available', 'load1', 'cpu_threads', 'pool_used', 'pool_total'])
    ->with([PHP_INT_MAX, -PHP_INT_MAX]);

it('counts the running PR reviews of each server', function (): void {
    foreach (['local', 'runner-1', 'runner-1'] as $server) {
        YakTask::factory()->running()->create(['mode' => TaskMode::Review, 'sandbox_host' => $server]);
    }
    YakTask::factory()->running()->create(['mode' => TaskMode::Setup, 'sandbox_host' => 'local']);
    YakTask::factory()->pending()->create(['mode' => TaskMode::Review, 'sandbox_host' => 'runner-1']);

    $this->actingAs($this->admin)->get(route('servers.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('servers.0.reviews', 1)
        ->where('servers.1.reviews', 2));
});

it('names a runner whose Incus does not respond as a problem, with any other', function (): void {
    pageCopy(null, TemplateCopyStatus::Ready);
    app(SandboxServers::class)->pause('runner-1');
    $sentence = 'Incus on this server does not respond. Yak tries again in a few minutes.';

    runnerProps(fn (Assert $page) => $page
        ->where('servers.1.state', 'problem')
        ->where('servers.1.problem', $sentence)
        ->where('servers.1.problemCount', 1));

    $check = app(Registry::class)->get('sandbox-servers')->run();
    expect($check->status)->toBe(HealthStatus::Warn)
        ->and($check->detail)->toBe('Incus on runner-1 does not respond');

    pageCopy(pageRepository(), TemplateCopyStatus::Failed);

    runnerProps(fn (Assert $page) => $page
        ->where('servers.1.problem', "1 template copy failed. {$sentence}")
        ->where('servers.1.problemCount', 2));

    runnerGivesNoAnswer();
    Cache::forever('sandbox-server-answered:runner-1', now()->getTimestamp());

    runnerProps(fn (Assert $page) => $page
        ->where('servers.1.state', 'unreachable')
        ->where('servers.1.problemCount', 1));
    expect(app(Registry::class)->get('sandbox-servers')->run()->detail)->not->toContain('does not respond');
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

    $this->travelTo(now()->setTime(15, 0));
    Cache::forever('sandbox-server-answered:runner-1', now()->getTimestamp());
    SandboxServer::factory()->create(['name' => 'runner-1', 'unreachable_since' => now()->setTime(14, 2)]);
    runnerGivesNoAnswer();
    $error = $check->run();
    expect($error->status)->toBe(HealthStatus::Error)
        ->and($error->detail)->toBe('runner-1 gives no answer since 14:02. 1 template copy failed on runner-1')
        ->and($error->action?->label)->toBe('Open servers');
});

it('names three runners that are down, with the date of an older silence, and counts the rest', function (): void {
    $this->travelTo('2026-03-02 15:00:00');
    config(['yak.sandbox.servers' => 'runner-1,runner-2,runner-3,runner-4,runner-5']);
    app()->forgetInstance(SandboxServers::class);
    runnerGivesNoAnswer();
    Cache::forever('sandbox-server-answered:runner-1', now()->subDay()->getTimestamp());
    SandboxServer::factory()->create(['name' => 'runner-1', 'unreachable_since' => now()->subDay()]);
    SandboxServer::factory()->create(['name' => 'runner-2', 'unreachable_since' => now()]);

    expect(app(Registry::class)->get('sandbox-servers')->run()->detail)
        ->toBe('runner-1 gives no answer since Mar 1, 15:00, runner-2 has never answered, runner-3 has never answered and 2 more');
});

it('links to the pages of the docs about sandbox servers', function (): void {
    $this->actingAs($this->admin)->get(route('servers.index'))->assertInertia(fn (Assert $page) => $page
        ->where('docs.addServer', 'https://geocodio.github.io/yak/docs/setup/#add-a-sandbox-server')
        ->where('docs.serverTrouble', 'https://geocodio.github.io/yak/docs/troubleshooting/#a-sandbox-server-does-not-work')
        ->where('docs.telemetry', 'https://geocodio.github.io/yak/docs/dashboard/#system'));
});
