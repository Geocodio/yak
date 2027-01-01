<?php

use App\Enums\ClaudeAccountStatus;
use App\Facades\Telemetry as TelemetryFacade;
use App\Models\Artifact;
use App\Models\ClaudeAccount;
use App\Models\GitHubInstallationToken;
use App\Models\Repository;
use App\Models\TelemetryEvent;
use App\Models\VideoMetric;
use App\Models\YakTask;
use App\Services\HealthCheck\ClaudeAccountsCheck;
use App\Services\HealthCheck\DiskSpaceCheck;
use App\Services\HealthCheck\HealthSection;
use App\Services\HealthCheck\HealthStatus;
use App\Services\HealthCheck\LastTaskCompletedCheck;
use App\Services\HealthCheck\QueueWorkerCheck;
use App\Services\HealthCheck\RedisCheck;
use App\Services\HealthCheck\Registry;
use App\Services\HealthCheck\RenderHealthCheck;
use App\Services\HealthCheck\RepositoriesCheck;
use App\Services\HealthCheck\TelemetryCheck;
use App\Services\HealthCheck\VoiceoverHealthCheck;
use App\Services\HealthCheck\WebhookSignaturesCheck;
use App\Services\Sandboxes\SandboxServers;
use App\Services\Telemetry\Telemetry;
use App\Services\VoiceoverGenerator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Redis;

/**
 * A root disk with 50 GB free, and the sandbox pools of Incus. No pools means a host without Incus.
 *
 * @param  array<string, array{used: int, total: int}>  $pools
 */
function healthDisks(int $rootPercent, array $pools = []): void
{
    $fakes = ['df -Pk /' => Process::result("Filesystem 1024-blocks Used Available Capacity Mounted on\noverlay 457179136 400000000 52428800 {$rootPercent}% /\n")];

    foreach ($pools as $name => $space) {
        $fakes["incus query /1.0/storage-pools/{$name}/resources*"] = Process::result(json_encode(['space' => $space]));
    }

    $fakes['incus query /1.0/storage-pools *'] = $pools === []
        ? Process::result(errorOutput: 'incus: command not found', exitCode: 127)
        : Process::result(json_encode(array_map(fn (string $name): string => "/1.0/storage-pools/{$name}", array_keys($pools))));

    Process::fake($fakes);
}

it('sets the disk status by the fullest disk and says what to clean up when it is full', function (int $root, ?int $pool, HealthStatus $status, string $detail) {
    healthDisks($root, $pool === null ? [] : ['default' => ['used' => $pool, 'total' => 100]]);

    $result = (new DiskSpaceCheck)->run();

    expect($result->status)->toBe($status)->and($result->detail)->toBe($detail);
})->with([
    'plenty of room' => [84, null, HealthStatus::Ok, 'Root: 84% used, 50.0 GB free'],
    'root getting full' => [85, null, HealthStatus::Warn, 'Root: 85% used, 50.0 GB free'],
    'root nearly full' => [95, null, HealthStatus::Error, 'Root: 95% used, 50.0 GB free. Prune old Docker images with `docker image prune -f` on the host'],
    'pool getting full' => [17, 94, HealthStatus::Warn, 'Root: 17% used, 50.0 GB free · Sandbox pool default: 94% used, 6.0 B free'],
    'pool nearly full' => [17, 95, HealthStatus::Error, 'Root: 17% used, 50.0 GB free · Sandbox pool default: 95% used, 5.0 B free. Delete unused sandboxes and templates with `incus list` / `incus delete` on the host'],
]);

it('reports every sandbox pool next to the root disk', function () {
    $terabyte = 1024 ** 4;
    healthDisks(17, [
        'default' => ['used' => (int) ($terabyte * 0.03), 'total' => (int) ($terabyte * 1.5)],
        'scratch' => ['used' => $terabyte, 'total' => $terabyte * 4],
    ]);

    $result = (new DiskSpaceCheck)->run();

    expect($result->status)->toBe(HealthStatus::Ok)
        ->and($result->detail)->toBe('Root: 17% used, 50.0 GB free · Sandbox pool default: 2% used, 1.5 TB free · Sandbox pool scratch: 25% used, 3.0 TB free');
});

it('cannot say how full the disk is when df fails or prints something else', function (string $output, int $exitCode) {
    Process::fake(['df -Pk /' => Process::result(output: $output, exitCode: $exitCode)]);

    $result = (new DiskSpaceCheck)->run();

    expect($result->status)->toBe(HealthStatus::Error)->and($result->detail)->toBe('Could not read disk usage');
})->with([
    'df fails' => ['overlay 457179136 400000000 52428800 17% /', 1],
    'no root line' => ['df: nothing here', 0],
]);

it('reports the first queue worker process, or that none runs', function () {
    Process::fake(['pgrep *' => Process::sequence()
        ->push(Process::result(output: "4242\n4300\n"))
        ->push(Process::result(exitCode: 1))
        ->push(Process::result(output: "\n"))]);

    $results = [(new QueueWorkerCheck)->run(), (new QueueWorkerCheck)->run(), (new QueueWorkerCheck)->run()];

    expect(array_column($results, 'status'))->toBe([HealthStatus::Ok, HealthStatus::Error, HealthStatus::Error])
        ->and(array_column($results, 'detail'))->toBe(['Running, PID 4242', 'Not running', 'Not running']);
});

it('asks Redis itself whether it answers', function () {
    Redis::shouldReceive('connection->ping')->once()->andReturn(true);
    $reachable = (new RedisCheck)->run();

    Redis::swap(Mockery::mock()->shouldReceive('connection')->andThrow(new RedisException('Connection refused'))->getMock());
    $unreachable = (new RedisCheck)->run();

    expect($reachable->status)->toBe(HealthStatus::Ok)
        ->and($reachable->detail)->toBe('Reachable')
        ->and($unreachable->status)->toBe(HealthStatus::Error)
        ->and($unreachable->detail)->toBe('Unreachable: Connection refused');
});

it('names the task that finished last, with its ticket', function () {
    $none = (new LastTaskCompletedCheck)->run();

    YakTask::factory()->success()->create(['updated_at' => now()->subHours(3)]);
    $task = YakTask::factory()->failed()->create(['external_id' => 'GEO-9999', 'updated_at' => now()->subHour()]);
    YakTask::factory()->running()->create(['updated_at' => now()]);

    $last = (new LastTaskCompletedCheck)->run();

    expect($none->status)->toBe(HealthStatus::Ok)
        ->and($none->detail)->toBe('No completed tasks yet')
        ->and($last->status)->toBe(HealthStatus::Ok)
        ->and($last->detail)->toBe("1 hour ago (Task #{$task->id} — GEO-9999)");
});

it('warns about repositories that nobody can see or that GitHub cannot reach, and names none of them on the page', function (Closure $given, HealthStatus $status, string $detail, bool $logged) {
    config(['yak.channels.github.installation_id' => 42, 'services.github.client_id' => 'Iv1.test']);
    GitHubInstallationToken::query()->create(['installation_id' => 42, 'token' => 'ghs_fake', 'expires_at' => now()->addHour()]);
    Http::fake(['api.github.com/repos/acme/payroll' => fn () => Http::response([], config('test.status', 200)), 'api.github.com/repos/acme/api' => Http::response([])]);
    Log::spy();
    Repository::factory()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api', 'people_read_at' => now()]);
    Repository::factory()->create(['slug' => 'acme/old', 'github_full_name' => 'acme/old', 'is_active' => false]);
    $given(Repository::factory()->create(['slug' => 'acme/payroll', 'github_full_name' => 'acme/payroll', 'people_read_at' => now()]));

    $result = (new RepositoriesCheck)->run();

    expect($result->status)->toBe($status)->and($result->detail)->toContain($detail)->not->toContain('payroll');
    $logged
        ? Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => $context === ['repositories' => ['acme/payroll']])
        : Log::shouldNotHaveReceived('warning');
})->with([
    'all is well' => [fn () => null, HealthStatus::Ok, '2/2 reachable via GitHub API', false],
    'its people were not read lately' => [fn (Repository $repository) => $repository->update(['people_read_at' => now()->subHours(2)]), HealthStatus::Warn, 'who can open 1 of them', true],
    'its people were never read' => [fn (Repository $repository) => $repository->update(['people_read_at' => null]), HealthStatus::Warn, 'who can open 1 of them', true],
    'nobody can connect GitHub' => [fn () => config(['services.github.client_id' => null]), HealthStatus::Warn, 'YAK_GITHUB_APP_CLIENT_ID', false],
    'the GitHub App cannot reach it' => [fn () => config(['test.status' => 404]), HealthStatus::Error, '1/2 reachable', true],
    'no GitHub App installation' => [fn () => config(['yak.channels.github.installation_id' => null]), HealthStatus::Error, 'installation_id not configured', false],
]);

it('has nothing to reach without active repositories', function () {
    $result = (new RepositoriesCheck)->run();

    expect($result->status)->toBe(HealthStatus::Ok)->and($result->detail)->toBe('No active repositories');
});

it('counts the rejected webhooks of each channel', function () {
    $none = (new WebhookSignaturesCheck)->run();

    Cache::put('webhook-signature-failures:linear', 3);
    Cache::put('webhook-signature-failures:slack', 1);
    Cache::put('webhook-signature-failures:sentry', 2);
    Cache::put('webhook-signature-failures:github', 4);
    $some = (new WebhookSignaturesCheck)->run();

    expect($none->status)->toBe(HealthStatus::Ok)
        ->and($none->detail)->toBe('No rejected webhooks')
        ->and($some->status)->toBe(HealthStatus::Error)
        ->and($some->detail)->toBe('Rejected webhooks — check signing secrets: Slack (1), Linear (3), Sentry (2), GitHub (4)');
});

it('reports the video renders of the last day and the newest failure that no later render replaced', function () {
    $none = (new RenderHealthCheck)->run();

    $task = YakTask::factory()->success()->create();
    VideoMetric::factory()->for($task, 'task')->failed()->create(['created_at' => now()->subHours(3)]);
    VideoMetric::factory()->for($task, 'task')->create(['created_at' => now()->subHours(2)]);
    VideoMetric::factory()->for($task, 'task')->create(['created_at' => now()->subDays(2)]);
    VideoMetric::factory()->failed()->create(['created_at' => now()->subDays(2)]);
    $replaced = (new RenderHealthCheck)->run();

    VideoMetric::factory()->failed()->create(['created_at' => now()->subHours(5), 'error' => 'older']);
    $broken = VideoMetric::factory()->failed()->create(['created_at' => now()->subHour(), 'error' => str_repeat('x', 130)]);
    $failed = (new RenderHealthCheck)->run();

    expect($none->status)->toBe(HealthStatus::Ok)
        ->and($none->detail)->toBe('No renders in the last 24h')
        ->and($replaced->status)->toBe(HealthStatus::Ok)
        ->and($replaced->detail)->toBe('1 rendered, 0 failed (24h)')
        ->and($failed->status)->toBe(HealthStatus::Error)
        ->and($failed->detail)->toBe("1 rendered, 2 failed (24h). Last: Task #{$broken->yak_task_id}: " . str_repeat('x', 120));
});

it('reports the voiceover as off, working, or failing', function () {
    config(['yak.video.elevenlabs.api_key' => ' ']);
    $off = (new VoiceoverHealthCheck)->run();

    config(['yak.video.elevenlabs.api_key' => 'k']);
    $task = YakTask::factory()->create();
    foreach (['voiceover' => now(), 'screenshot' => now(), 'voiceover ' => now()->subDays(2)] as $role => $createdAt) {
        Artifact::create(['yak_task_id' => $task->id, 'type' => 'file', 'role' => trim($role), 'filename' => 'intro.mp3', 'disk_path' => "{$task->id}/{$role}", 'size_bytes' => 10, 'created_at' => $createdAt]);
    }
    $on = (new VoiceoverHealthCheck)->run();

    Cache::put(VoiceoverGenerator::FAILURE_CACHE_KEY, ['message' => 'HTTP 401', 'at' => now()->toIso8601String()], now()->addDay());
    $failing = (new VoiceoverHealthCheck)->run();

    expect($off->status)->toBe(HealthStatus::Ok)
        ->and($off->detail)->toBe('Off (no ELEVENLABS_API_KEY)')
        ->and($on->status)->toBe(HealthStatus::Ok)
        ->and($on->detail)->toBe('On · 1 lines generated (24h)')
        ->and($failing->status)->toBe(HealthStatus::Error)
        ->and($failing->detail)->toBe('Last generation failed: HTTP 401');
});

it('is an error without a Claude account that can run a turn', function () {
    $none = (new ClaudeAccountsCheck)->run();

    ClaudeAccount::factory()->create(['status' => ClaudeAccountStatus::Invalid]);
    ClaudeAccount::factory()->create(['expires_at' => now()->subDay()]);
    $unusable = (new ClaudeAccountsCheck)->run();

    ClaudeAccount::factory()->create();
    $one = (new ClaudeAccountsCheck)->run();

    ClaudeAccount::factory()->create();
    $two = (new ClaudeAccountsCheck)->run();

    expect($none->status)->toBe(HealthStatus::Error)
        ->and($none->detail)->toContain('No usable Claude account')
        ->and($unusable->status)->toBe(HealthStatus::Error)
        ->and($one->status)->toBe(HealthStatus::Ok)
        ->and($one->detail)->toBe('1 usable account')
        ->and($two->detail)->toBe('2 usable accounts');
});

it('reports what telemetry holds, and warns when it is off', function () {
    $empty = (new TelemetryCheck)->run();

    TelemetryEvent::factory()->count(2)->create(['occurred_at' => now()->subHours(2)]);
    TelemetryEvent::factory()->create(['occurred_at' => now()->subMinutes(5)]);
    $collecting = (new TelemetryCheck)->run();

    config(['yak.telemetry.enabled' => false]);
    app()->forgetInstance(Telemetry::class);
    TelemetryFacade::clearResolvedInstance(Telemetry::class);
    $off = (new TelemetryCheck)->run();

    expect($empty->status)->toBe(HealthStatus::Ok)
        ->and($empty->detail)->toBe('Enabled — no events recorded yet')
        ->and($collecting->status)->toBe(HealthStatus::Ok)
        ->and($collecting->detail)->toBe('Enabled — 3 events, last 5 minutes ago, 90-day retention')
        ->and($off->status)->toBe(HealthStatus::Warn)
        ->and($off->detail)->toContain('YAK_TELEMETRY_ENABLED=false');
});

it('lists the system checks, and the checks of the channels that are set up', function () {
    config([
        'yak.channels.slack.bot_token' => null,
        'yak.channels.slack.signing_secret' => null,
        'yak.channels.linear.webhook_secret' => null,
        'yak.channels.sentry.auth_token' => null,
        'yak.channels.drone.url' => null,
        'yak.channels.email.inbound_secret' => null,
        'yak.channels.github.app_id' => null,
    ]);
    $registry = app(Registry::class);
    $ids = fn (HealthSection $section): array => array_map(fn ($check): string => $check->id(), app(Registry::class)->forSection($section));

    expect($ids(HealthSection::System))->toBe(['queue-worker', 'redis', 'last-task-completed', 'video-render', 'voiceover', 'incus-daemon', 'disk-space', 'sandbox-base-template', 'claude-accounts', 'repositories', 'webhook-signatures', 'telemetry'])
        ->and($ids(HealthSection::Channels))->toBe([])
        ->and($registry->nameFor('queue-worker'))->toBe('Queue Worker')
        ->and(fn () => $registry->get('no-such-check'))->toThrow(InvalidArgumentException::class, 'Unknown health check: no-such-check')
        ->and(fn () => $registry->get('linear'))->toThrow(InvalidArgumentException::class);

    foreach ($registry->forSection(HealthSection::System) as $check) {
        expect($check->section())->toBe(HealthSection::System)->and($registry->get($check->id()))->toBeInstanceOf($check::class);
    }

    config([
        'yak.channels.slack.bot_token' => 'xoxb', 'yak.channels.slack.signing_secret' => 'sig',
        'yak.channels.linear.webhook_secret' => 'sec',
        'yak.channels.github.app_id' => '123', 'yak.channels.github.private_key' => 'fake-key', 'yak.channels.github.webhook_secret' => 'sec',
        'yak.sandbox.servers' => 'runner-1',
    ]);
    app()->forgetInstance(SandboxServers::class);

    expect($ids(HealthSection::Channels))->toEqualCanonicalizing(['slack', 'slack-interactivity', 'linear', 'github'])
        ->and($registry->nameFor('linear'))->toBe('Linear')
        ->and($ids(HealthSection::System))->toContain('sandbox-servers')
        ->and($registry->ids())->toContain('queue-worker')->toContain('linear')
        ->and(count($registry->all()))->toBe(17);
});
