<?php

use App\DataTransferObjects\RepositoryAccessResult;
use App\DataTransferObjects\ResolvedAccount;
use App\Enums\TaskMode;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\TaskAttachment;
use App\Models\Thread;
use App\Models\User;
use App\Services\AgentJobDispatcher;
use App\Services\ClaudeAccounts\ClaudeAccountResolver;
use App\Services\ClaudeAccounts\ClaudeModelCatalog;
use App\Services\Threads\Repos\RepositoryAccess;
use App\Services\Threads\SendKeys;
use App\Services\Threads\ThreadStarter;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ContractFixture;

const APP_START_KEY = '5f0c2d1e-3b4a-4c5d-8e6f-7a8b9c0d1e2f';

beforeEach(function () {
    Queue::fake();
    Storage::fake('artifacts');
    $this->user = User::factory()->create(['name' => 'Test person']);
    $this->headers = phoneHeadersFor($this->user) + ['Accept' => 'application/json'];
    Repository::factory()->create(['slug' => 'example/api', 'name' => 'API']);
});

/** @return array<string, mixed> */
function appStartPayload(array $overrides = []): array
{
    return $overrides + ['repo' => 'example/api', 'mode' => 'fix', 'description' => 'Retry failed uploads with backoff', 'send_key' => APP_START_KEY];
}

function accountForEveryStarter(): void
{
    $resolver = Mockery::mock(ClaudeAccountResolver::class);
    $resolver->shouldReceive('forNewThread')->andReturnUsing(
        fn (User $starter) => new ResolvedAccount(ClaudeAccount::factory()->create(['owner_user_id' => $starter->id]), 'sonnet'),
    );
    app()->instance(ClaudeAccountResolver::class, $resolver);
}

function allowEveryExtraRepository(): void
{
    $access = Mockery::mock(RepositoryAccess::class);
    $access->shouldReceive('lookup')->andReturn(['result' => new RepositoryAccessResult(true, null), 'state' => 'ready']);
    app()->instance(RepositoryAccess::class, $access);
}

function sentFileCount(): array
{
    return [TaskAttachment::count(), count(Storage::disk('artifacts')->allFiles())];
}

it('offers repositories, accounts and models on the new thread form', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-15 12:00:00'));
    Repository::factory()->inactive()->create(['slug' => 'example/old']);
    ClaudeAccount::factory()->create(['owner_user_id' => $this->user->id, 'name' => 'Test account', 'is_default' => true, 'validated_at' => now()]);

    $response = $this->getJson('/api/app/v1/threads/new', $this->headers)->assertOk();

    expect($response->json('repos.0.slug'))->toBe('example/api')
        ->and($response->json('picker'))->not->toBeNull()
        ->and($response->json('defaultRepo'))->toBe('example/api')
        ->and($response->json('models'))->toBe(app(ClaudeModelCatalog::class)->families())
        ->and($response->json('models'))->toBe($response->json('picker.models'));
    ContractFixture::assertMatches('app', 'thread-new', $response->json(), ['picker.accounts.*.id', 'picker.defaultsByRepo.example/api.accountId', 'picker.defaultsByRepo.workspace.accountId']);
});

it('answers the form with empty tables, and gives the name on GitHub beside a slug that differs from it', function () {
    Repository::query()->delete();

    $empty = $this->getJson('/api/app/v1/threads/new', $this->headers)->assertOk();

    expect($empty->json('repos'))->toBe([])
        ->and($empty->json('defaultRepo'))->toBeNull()
        ->and($empty->json('picker.accounts'))->toBe([])
        ->and($empty->json('models'))->toBe($empty->json('picker.models'));

    Repository::factory()->create(['slug' => 'example-site', 'github_full_name' => 'example/site']);
    Repository::factory()->create(['slug' => 'example/api', 'github_full_name' => 'example/api']);
    $repositories = $this->getJson('/api/app/v1/threads/new', $this->headers)->assertOk()->json('repos');

    expect(array_column($repositories, 'fullName', 'slug'))->toBe(['example-site' => 'example/site', 'example/api' => 'example/api']);
});

it('answers the repository access check and stops a burst of them after 30 a minute', function () {
    $access = Mockery::mock(RepositoryAccess::class);
    $access->shouldReceive('lookup')->with('example/web', Mockery::any())->andReturn(['result' => new RepositoryAccessResult(true, null), 'state' => 'ready']);
    app()->instance(RepositoryAccess::class, $access);
    $path = '/api/app/v1/threads/new/repository-access?repo=example/web';

    $response = $this->getJson($path, $this->headers)->assertOk()->assertJson(['allowed' => true, 'reason' => null, 'state' => 'ready']);
    ContractFixture::assertMatches('app', 'thread-repository-access', $response->json());
    $this->getJson('/api/app/v1/threads/new/repository-access?repo=not a repo', $this->headers)->assertStatus(422);

    foreach (range(1, 27) as $ignored) {
        RateLimiter::hit(sha1((string) $this->user->id));
    }

    $this->getJson($path, $this->headers)->assertOk();
    $this->getJson($path, $this->headers)->assertStatus(429)->assertJsonStructure(['error', 'message']);
});

it('starts a thread with its file and returns its public id', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-15 12:00:00'));
    accountForEveryStarter();

    $response = $this->post('/api/app/v1/threads', appStartPayload(['attachments' => [UploadedFile::fake()->image('shot.png')], 'attachment_refs' => ['Image #1']]), $this->headers)->assertCreated();

    $thread = Thread::where('public_id', $response->json('id'))->firstOrFail();
    expect($response->json('id'))->toHaveLength(8)
        ->and($thread->headTask()->attachments)->toHaveCount(1);
    ContractFixture::assertMatches('app', 'thread-store', $response->json(), ['id']);
});

it('starts a thread with an extra repository', function () {
    accountForEveryStarter();
    allowEveryExtraRepository();
    Repository::factory()->create(['slug' => 'example/web']);

    $response = $this->postJson('/api/app/v1/threads', appStartPayload(['repositories' => [['repo' => 'example/web', 'role' => 'context']]]), $this->headers)->assertCreated();

    expect(Thread::where('public_id', $response->json('id'))->firstOrFail()->repositories)->toHaveCount(2);
});

it('refuses an extra repository while GitHub cannot be reached', function () {
    accountForEveryStarter();
    Repository::factory()->create(['slug' => 'example/web']);
    config()->set('yak.channels.github.installation_id', 42);
    Http::fake(['*api.github.com*' => fn () => throw new ConnectionException('timed out')]);
    warmRepositoryAccess($this->user, 'example/web');

    $this->postJson('/api/app/v1/threads', appStartPayload(['repositories' => [['repo' => 'example/web', 'role' => 'context']]]), $this->headers)
        ->assertStatus(422)->assertJsonStructure(['details' => ['errors' => ['repositories.0.repo']]]);

    expect(Thread::count())->toBe(0);
});

it('returns the same thread for a repeated send key a day later, and a separate one to another person', function () {
    accountForEveryStarter();
    $first = $this->postJson('/api/app/v1/threads', appStartPayload(), $this->headers)->assertCreated();

    $this->travel(24)->hours();
    Cache::flush();
    $repeat = $this->postJson('/api/app/v1/threads', appStartPayload(), $this->headers)->assertCreated();

    expect($repeat->json('id'))->toBe($first->json('id'))->and(Thread::query()->withoutGlobalScopes()->count())->toBe(1);
    ContractFixture::assertMatches('app', 'thread-store', $repeat->json(), ['id']);

    $other = $this->postJson('/api/app/v1/threads', appStartPayload(), phoneHeadersFor(User::factory()->create()) + ['Accept' => 'application/json'])->assertCreated();

    expect($other->json('id'))->not->toBe($first->json('id'))
        ->and(Thread::query()->withoutGlobalScopes()->where('send_key', APP_START_KEY)->count())->toBe(2);
});

it('starts one thread for two requests at once and drops the files of the loser', function () {
    accountForEveryStarter();
    $user = $this->user;
    $winner = null;
    app()->instance(ThreadStarter::class, new class(app(ClaudeAccountResolver::class), app(AgentJobDispatcher::class), app(RepositoryAccess::class), function () use ($user, &$winner) {
        $winner = Thread::factory()->create(['created_by_user_id' => $user->id, 'send_key' => APP_START_KEY]);
    }) extends ThreadStarter {
        public function __construct(ClaudeAccountResolver $resolver, AgentJobDispatcher $dispatcher, RepositoryAccess $access, private readonly Closure $beforeStart)
        {
            parent::__construct($resolver, $dispatcher, $access);
        }

        public function start(?User $starter, string $repo, TaskMode $mode, string $description, ?int $accountId, ?string $model, mixed ...$rest): Thread
        {
            ($this->beforeStart)();

            return parent::start($starter, $repo, $mode, $description, $accountId, $model, ...$rest);
        }
    });

    $response = $this->post('/api/app/v1/threads', appStartPayload(['attachments' => [UploadedFile::fake()->image('shot.png')]]), $this->headers)->assertCreated();

    expect($response->json('id'))->toBe($winner->public_id)
        ->and(Thread::query()->withoutGlobalScopes()->where('send_key', APP_START_KEY)->count())->toBe(1)
        ->and(sentFileCount())->toBe([0, 0]);
});

it('keeps the thread and its files when the queue push fails, and a repeat starts no second one', function () {
    accountForEveryStarter();
    $dispatcher = Mockery::mock(AgentJobDispatcher::class);
    $dispatcher->shouldReceive('dispatch')->once()->andThrow(new RuntimeException('queue down'));
    app()->instance(AgentJobDispatcher::class, $dispatcher);
    $payload = appStartPayload(['attachments' => [UploadedFile::fake()->image('shot.png')]]);

    $first = $this->post('/api/app/v1/threads', $payload, $this->headers)->assertCreated();
    $second = $this->post('/api/app/v1/threads', $payload, $this->headers)->assertCreated();

    expect($second->json('id'))->toBe($first->json('id'))
        ->and(Thread::count())->toBe(1)
        ->and(Thread::query()->firstOrFail()->headTask()->dispatched_at)->not->toBeNull()
        ->and(sentFileCount())->toBe([1, 1]);
});

it('removes the stored files and hides the detail when the start fails', function () {
    $starter = Mockery::mock(ThreadStarter::class);
    $starter->shouldReceive('start')->andThrow(new RuntimeException('internal detail'));
    app()->instance(ThreadStarter::class, $starter);

    $response = $this->post('/api/app/v1/threads', appStartPayload(['attachments' => [UploadedFile::fake()->image('shot.png')]]), $this->headers)
        ->assertStatus(500)->assertJsonPath('error', 'server_error');

    expect($response->getContent())->not->toContain('internal detail')
        ->and(sentFileCount())->toBe([0, 0]);
});

it('turns an account failure into a field error', function () {
    $resolver = Mockery::mock(ClaudeAccountResolver::class);
    $resolver->shouldReceive('forNewThread')->andReturn(new ResolvedAccount(null, 'sonnet'));
    app()->instance(ClaudeAccountResolver::class, $resolver);

    $this->postJson('/api/app/v1/threads', appStartPayload(), $this->headers)
        ->assertStatus(422)->assertJsonStructure(['details' => ['errors' => ['claude_account_id']]]);

    expect(Thread::count())->toBe(0);
});

it('refuses a start that is not valid and names the field', function () {
    Repository::factory()->inactive()->create(['slug' => 'example/old']);
    $access = Mockery::mock(RepositoryAccess::class);
    $access->shouldNotReceive('lookup');
    app()->instance(RepositoryAccess::class, $access);
    $withoutKey = appStartPayload();
    unset($withoutKey['send_key']);
    $withTicketOnly = appStartPayload(['linear_issue' => 'ENG-1']);
    unset($withTicketOnly['description']);

    $cases = [
        [$withoutKey, 'send_key'],
        [appStartPayload(['send_key' => str_repeat('a', 37)]), 'send_key'],
        [appStartPayload(['mode' => 'deploy']), 'mode'],
        [appStartPayload(['mode' => 'idea']), 'mode'],
        [appStartPayload(['description' => 'ab']), 'description'],
        [$withTicketOnly, 'description'],
        [appStartPayload(['repositories' => array_map(fn (int $i): array => ['repo' => "example/extra-{$i}", 'role' => 'context'], range(1, 11))]), 'repositories'],
        [appStartPayload(['repo' => 'example/missing']), 'repo'],
        [appStartPayload(['repo' => 'example/old']), 'repo'],
    ];

    foreach ($cases as [$payload, $field]) {
        $this->postJson('/api/app/v1/threads', $payload, $this->headers)
            ->assertStatus(422)->assertJsonPath('error', 'validation_failed')->assertJsonStructure(['details' => ['errors' => [$field]]]);
    }

    $long = $this->postJson('/api/app/v1/threads', appStartPayload(['repositories' => [['repo' => 'example/' . str_repeat('a', 300), 'role' => 'context']]]), $this->headers)->assertStatus(422);

    expect($long->json('details.errors')['repositories.0.repo'][0])->toContain('255')
        ->and(Thread::count())->toBe(0);
});

it('asks a repeat that arrives while the first start still runs to try again', function () {
    $this->app->bind(SendKeys::class, fn () => new SendKeys(lockWaitSeconds: 0));
    $lock = Cache::lock('thread-create:' . $this->user->id . ':' . APP_START_KEY . ':lock', 30);
    expect($lock->get())->toBeTrue();

    $this->postJson('/api/app/v1/threads', appStartPayload(), $this->headers)->assertStatus(503)
        ->assertJsonPath('error', 'unavailable')
        ->assertJsonPath('message', 'Yak is still handling this request. Try again in a moment.');

    $lock->release();
});
