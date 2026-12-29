<?php

use App\Enums\SandboxServerState;
use App\Enums\TaskMode;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadSandboxState;
use App\Http\Resources\AwakeShareData;
use App\Http\Resources\LimitsData;
use App\Http\Resources\ThreadNoticeData;
use App\Models\ClaudeAccount;
use App\Models\Dataset;
use App\Models\Repository;
use App\Models\SandboxServer;
use App\Models\SandboxTemplateCopy;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Sandboxes\SandboxServers;
use App\Services\Sandboxes\TemplateCopies;
use App\Services\Settings\CapacitySuggestion;
use App\Services\Settings\EditableSettings;
use App\Services\Threads\SandboxCapacity;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    Process::preventStrayProcesses();
    Queue::fake();
    $this->freezeSecond();
    config(['yak.threads.awake_cap' => 10, 'yak.threads.person_awake_cap' => 5, 'yak.threads.memory_floor_gb' => 8, 'yak.threads.pool_watermark_percent' => 80]);
    $this->repository = Repository::factory()->create(['slug' => 'app', 'sandbox_snapshot' => 'yak-tpl-app/ready-v1']);
});

/** A runner with 14 places that answers and holds a copy of the repository. */
function textsRunner(string $name = 'runner-1', array $attributes = []): SandboxServer
{
    reachableServer($name, ['memory_total' => 64 * 1024 ** 3, 'memory_available' => 48 * 1024 ** 3]);
    SandboxTemplateCopy::factory()->ready()->create([
        'server' => $name,
        'repository_id' => test()->repository->id,
        'source' => 'yak-tpl-app/ready-v1',
        'version' => '1',
        'container' => TemplateCopies::containerName('yak-tpl-app', '1', test()->repository->id),
    ]);

    return SandboxServer::factory()->create(['name' => $name, 'accepts_threads' => true, 'awake_cap' => 14, ...$attributes]);
}

function textsWaitingThread(array $attributes = []): Thread
{
    return Thread::factory()->create(['repo' => 'app', 'blocked_reason' => ThreadBlockReason::WaitingForSandbox, 'blocked_at' => now(), ...$attributes])->refresh();
}

function textsAwakeOn(?string $server, User $owner): Thread
{
    return Thread::factory()->create(['repo' => 'app', 'owner_user_id' => $owner->id, 'sandbox_state' => ThreadSandboxState::Running, 'sandbox_host' => $server, 'sandbox_container' => 'yak-thread-' . fake()->unique()->numberBetween(1, 99999)]);
}

function textsLimitsDescription(): ?string
{
    return collect(LimitsData::groups(app(EditableSettings::class)))->firstWhere('id', 'sandboxes')['description'];
}

$oneServerTakesThreads = [
    'no runner' => [fn () => null],
    'a runner for reviews only' => [fn () => textsRunner(attributes: ['accepts_threads' => false])],
    'a drained runner' => [fn () => textsRunner(attributes: ['state' => SandboxServerState::Draining])],
    'a silent runner' => [function (): void {
        textsRunner();
        app('test.reachable-servers')->offsetUnset('broker:host@runner-1');
    }],
    'a paused runner' => [function (): void {
        textsRunner();
        app(SandboxServers::class)->pause('runner-1');
    }],
    'a runner without a copy yet' => [function (): void {
        textsRunner();
        SandboxTemplateCopy::query()->delete();
    }],
];

it('words the texts as for one server when only the main server takes threads', function (Closure $arrange): void {
    $arrange();
    $thread = textsWaitingThread();

    expect(ThreadNoticeData::for($thread)['body'])->toStartWith('All 10 thread sandboxes are in use. Yak stops')
        ->and(ThreadNoticeData::for($thread)['waiting'])->toMatchArray(['awakeCap' => 10])->not->toHaveKey('servers')
        ->and(textsLimitsDescription())->toBe('Every awake sandbox holds memory on this server, even when it is paused.')
        ->and(app(CapacitySuggestion::class)->compute())->not->toHaveKey('servers')
        ->and(AwakeShareData::slots())->toMatchArray(['total' => 10, 'used' => 0])->not->toHaveKey('servers');
})->with($oneServerTakesThreads);

it('counts the places of all servers that take threads', function (): void {
    textsRunner();
    $owner = User::factory()->create();
    textsAwakeOn(null, $owner);
    textsAwakeOn('runner-1', $owner);
    $thread = textsWaitingThread();

    expect(ThreadNoticeData::for($thread)['body'])->toStartWith('All 24 sandboxes on 2 servers are in use. Yak stops')
        ->and(ThreadNoticeData::for($thread)['waiting'])->toMatchArray(['awakeCap' => 24, 'servers' => 2])
        ->and(ThreadNoticeData::for($thread)['waiting']['slots'])->toHaveCount(2)
        ->and(textsLimitsDescription())->toStartWith('Every awake sandbox holds memory on its server, even when it is paused. There are 24 places on 2 servers.')
        ->and(app(CapacitySuggestion::class)->compute()['servers'])->toBe(2);
});

it('lets automations use the places of another server, and keeps one place for people', function (): void {
    config(['yak.threads.awake_cap' => 4, 'yak.threads.awake_cap_automation' => 20]);
    expect(app(SandboxCapacity::class)->automationAwakeCap())->toBe(3);

    textsRunner(attributes: ['awake_cap' => 5]);

    expect(app(SandboxCapacity::class)->automationAwakeCap())->toBe(8);
});

it('names the one server that a waiting thread can use when others take threads', function (): void {
    textsRunner();

    expect(ThreadNoticeData::for(textsWaitingThread(['sandbox_host' => 'runner-1', 'sandbox_container' => 'yak-thread-9', 'sandbox_state' => ThreadSandboxState::Stopped]))['body'])
        ->toStartWith('All 14 sandboxes on runner-1 are in use.');

    // The runner still takes threads of another repository.
    $shop = Repository::factory()->create(['slug' => 'shop', 'sandbox_snapshot' => 'yak-tpl-shop/ready-v1']);
    SandboxTemplateCopy::factory()->ready()->create(['server' => 'runner-1', 'repository_id' => $shop->id, 'source' => 'yak-tpl-shop/ready-v1', 'version' => '1', 'container' => TemplateCopies::containerName('yak-tpl-shop', '1', $shop->id)]);
    Dataset::factory()->create(['repository_id' => $this->repository->id, 'current_version_id' => 1]);

    expect(ThreadNoticeData::for(textsWaitingThread())['body'])->toStartWith('All 10 sandboxes on the main server are in use.');
});

it('shows the places of the servers of the thread in its capacity block', function (): void {
    $owner = User::factory()->create();
    $account = ClaudeAccount::factory()->create(['owner_user_id' => $owner->id]);
    textsAwakeOn(null, $owner);
    $thread = Thread::factory()->create(['repo' => 'app', 'owner_user_id' => $owner->id, 'claude_account_id' => $account->id]);
    $capacity = fn (): array => $this->actingAs($owner)->get(route('threads.show', $thread))->assertOk()->inertiaPage()['props']['capacity']['sandboxes'];

    expect($capacity())->toBe(['used' => 1, 'limit' => 10]);

    textsRunner();
    textsAwakeOn('runner-1', $owner);

    expect($capacity())->toBe(['used' => 2, 'limit' => 24]);
});

it('groups the awake sandboxes by server, and a server that takes no threads gives no free places', function (): void {
    textsRunner();
    textsRunner('runner-2', ['state' => SandboxServerState::Draining]);
    textsRunner('runner-3', ['state' => SandboxServerState::Draining]);
    $jane = User::factory()->create(['name' => 'Jane Cooper']);
    $priya = User::factory()->create(['name' => 'Priya Shah']);
    textsAwakeOn(null, $priya);
    textsAwakeOn('runner-1', $priya);
    textsAwakeOn('runner-2', $jane);
    YakTask::factory()->running()->create(['mode' => TaskMode::Review, 'sandbox_host' => 'runner-1']);

    expect(AwakeShareData::slots())->toMatchArray(['total' => 25, 'used' => 3, 'servers' => [
        ['name' => 'local', 'places' => 10, 'used' => 1, 'takesThreads' => true, 'reviews' => 0, 'tiles' => [0]],
        ['name' => 'runner-1', 'places' => 14, 'used' => 1, 'takesThreads' => true, 'reviews' => 1, 'tiles' => [0]],
        ['name' => 'runner-2', 'places' => 1, 'used' => 1, 'takesThreads' => false, 'reviews' => 0, 'tiles' => [1]],
    ]]);
});
