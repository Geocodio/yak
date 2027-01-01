<?php

use App\DataTransferObjects\YakToolCall;
use App\Enums\RepositoryPermission;
use App\Enums\ThreadKind;
use App\Enums\ThreadVisibility;
use App\Exceptions\StackRuleViolation;
use App\Exceptions\ThreadActionRefused;
use App\Jobs\StartChildThreadJob;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Stacks\ChildSpawner;
use App\Services\Stacks\StackActions;
use App\Services\Stacks\StackToolRouter;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\BusyRow;

const STACK_LIFE_SEND_KEY = '3f6d2c1a-5b7e-4d89-a1c2-9e8f7a6b5c4d';
const STACK_LIFE_OTHER_SEND_KEY = '4f6d2c1a-5b7e-4d89-a1c2-9e8f7a6b5c4d';

function stackLifeRoot(): Thread
{
    return Thread::factory()->create(['repo' => 'example/api']);
}

function stackLifeAdd(Thread $root, User $actor, string $key = STACK_LIFE_SEND_KEY, string $brief = 'Look around.', ?string $model = null): Thread
{
    return app(StackActions::class)->addChild($root, $actor, 'scout', $brief, ThreadKind::Research, $model, $key);
}

it('creates one sub-thread and one start for a repeated send key', function () {
    Queue::fake();
    $root = stackLifeRoot();
    $actor = User::factory()->create();

    $first = stackLifeAdd($root, $actor);
    // A claimed start is never queued again, however long it takes.
    Cache::flush();
    $this->travel(3)->hours();
    $second = stackLifeAdd($root, $actor);

    expect($second->id)->toBe($first->id)
        ->and($first->spawn_key)->toBe(STACK_LIFE_SEND_KEY)
        ->and(Thread::query()->where('parent_thread_id', $root->id)->count())->toBe(1)
        ->and(DB::table('thread_events')->where('thread_id', $root->id)->where('type', 'child')->count())->toBe(1);
    Queue::assertPushed(StartChildThreadJob::class, 1);
    Queue::assertPushed(StartChildThreadJob::class, fn (StartChildThreadJob $job): bool => $job->afterCommit === true);

    // The start ran without giving a turn, so a repeat starts it again. After a turn there is nothing to start.
    app(ChildSpawner::class)->finishStartRequest($first->id);
    stackLifeAdd($root, $actor);
    Queue::assertPushed(StartChildThreadJob::class, 2);

    TaskRun::factory()->create(['thread_id' => $first->id, 'yak_task_id' => YakTask::query()->where('thread_id', $first->id)->value('id')]);
    app(ChildSpawner::class)->finishStartRequest($first->id);
    stackLifeAdd($root, $actor);
    Queue::assertPushed(StartChildThreadJob::class, 2);
});

it('starts on a repeat when the first push of the start failed', function () {
    $root = stackLifeRoot();
    $actor = User::factory()->create();
    config()->set('queue.connections.broken', ['driver' => 'database', 'table' => 'missing_jobs_table', 'queue' => 'default', 'retry_after' => 90]);
    config()->set('queue.default', 'broken');

    expect(fn () => stackLifeAdd($root, $actor))->toThrow(QueryException::class);

    Queue::fake();
    stackLifeAdd($root, $actor);

    Queue::assertPushed(StartChildThreadJob::class, 1);
});

it('refuses a send key that another person used', function () {
    Queue::fake();
    $root = stackLifeRoot();
    stackLifeAdd($root, User::factory()->create());

    expect(fn () => stackLifeAdd($root, User::factory()->create()))
        ->toThrow(fn (ValidationException $exception) => expect($exception->errors())->toBe(['send_key' => ['This key was already used for another request. Try again with a new one.']]));
    expect(Thread::query()->where('parent_thread_id', $root->id)->count())->toBe(1);
});

it('turns a refused input into a validation error', function () {
    $root = stackLifeRoot();
    $actor = User::factory()->create();

    expect(fn () => stackLifeAdd($root, $actor, model: 'not-a-model'))
        ->toThrow(fn (ValidationException $exception) => expect($exception->errors())->toBe(['model' => ['Choose one of the listed models.']]));
    expect(fn () => stackLifeAdd($root, $actor, brief: '   '))
        ->toThrow(fn (ValidationException $exception) => expect($exception->errors())->toBe(['brief' => ['Write what the sub-thread should do.']]));

    $this->mock(ChildSpawner::class)->shouldReceive('spawn')->andThrow(new StackRuleViolation('x'));
    Log::spy();

    expect(fn () => stackLifeAdd($root, $actor))
        ->toThrow(fn (ValidationException $exception) => expect($exception->errors())->toBe(['stack' => ['Yak could not add this sub-thread. Try again.']]));
    Log::shouldHaveReceived('warning')->once();
});

it('counts the sub-threads under the lock of the main thread row', function () {
    Queue::fake();
    config(['yak.threads.max_children' => 2]);
    $root = stackLifeRoot();
    $actor = User::factory()->create();
    stackLifeAdd($root, $actor);

    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = ['sql' => str_replace('`', '"', $query->sql), 'level' => DB::transactionLevel()];
    });
    stackLifeAdd($root, $actor, STACK_LIFE_OTHER_SEND_KEY);

    $lockedSelect = collect($queries)->search(fn (array $query): bool => str_starts_with($query['sql'], 'select * from "threads" where "threads"."id" = ?'));
    $count = collect($queries)->search(fn (array $query): bool => str_contains($query['sql'], 'count(*)') && str_contains($query['sql'], 'parent_thread_id'));

    expect($lockedSelect)->not->toBeFalse()
        ->and($count)->toBeGreaterThan($lockedSelect)
        ->and($queries[$count]['level'])->toBeGreaterThan(1)
        ->and(fn () => stackLifeAdd($root, $actor, '5f6d2c1a-5b7e-4d89-a1c2-9e8f7a6b5c4d'))->toThrow(ThreadActionRefused::class)
        ->and(Thread::query()->where('parent_thread_id', $root->id)->count())->toBe(2);
});

it('answers busy when the lock wait for the main thread runs out, to a person and to Claude', function () {
    Queue::fake();
    $root = stackLifeRoot();
    BusyRow::on(Thread::class, $root);

    expect(fn () => stackLifeAdd($root, User::factory()->create()))
        ->toThrow(fn (HttpException $exception) => expect($exception->getStatusCode())->toBe(503)->and($exception->getMessage())->toBe('Yak is still handling another request for this thread. Try again in a moment.'));

    $result = app(StackToolRouter::class)->handle($root, new YakToolCall('call-1', 'spawn_thread', ['name' => 'scout', 'brief' => 'Look.', 'kind' => 'research']));

    expect($result->isError)->toBeTrue()
        ->and($result->content)->toBe('Yak is busy with another change to this stack. Try again in a moment.')
        ->and(Thread::query()->where('parent_thread_id', $root->id)->exists())->toBeFalse();
    Queue::assertNothingPushed();
});

it('waits on a real row lock and repeats safely', function () {
    Queue::fake();
    $root = stackLifeRoot();
    $actor = User::factory()->create();
    DB::commit();

    $code = 'require "vendor/autoload.php"; $app = require "bootstrap/app.php"; $app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap(); '
        . "DB::beginTransaction(); DB::table(\"threads\")->where(\"id\", {$root->id})->lockForUpdate()->first(); "
        . 'fwrite(STDERR, "locked\\n"); Illuminate\\Support\\Sleep::for(7)->seconds(); DB::commit();';

    try {
        $holder = Process::path(base_path())->env(['DB_DATABASE' => DB::connection()->getDatabaseName()])->start([PHP_BINARY, '-r', $code]);
        $holder->waitUntil(fn (string $type, string $output): bool => str_contains($output, 'locked'));

        expect(fn () => stackLifeAdd($root, $actor))->toThrow(HttpException::class);
        expect(Thread::query()->where('spawn_key', STACK_LIFE_SEND_KEY)->exists())->toBeFalse();
        $holder->wait();

        $child = stackLifeAdd($root, $actor);
        expect(stackLifeAdd($root, $actor)->id)->toBe($child->id);
    } finally {
        Thread::query()->where('root_thread_id', $root->id)->delete();
        YakTask::query()->whereNotNull('thread_id')->whereDoesntHave('thread')->delete();
        $root->delete();
        $actor->delete();
    }
})->skip(fn (): bool => DB::connection()->getDriverName() !== 'mariadb', 'needs the MariaDB row lock');

it('adds a sub-thread from the web and answers its public id and name', function () {
    Queue::fake();
    $root = stackLifeRoot();
    $this->actingAs(User::factory()->create());
    $body = ['name' => 'Scout', 'brief' => 'Look around.', 'kind' => 'research'];

    $response = $this->postJson(route('threads.stack.children.store', $root), $body)->assertCreated();
    expect($response->json())->toBe(['id' => Thread::query()->where('parent_thread_id', $root->id)->sole()->public_id, 'name' => 'scout']);
    Queue::assertPushed(StartChildThreadJob::class, 1);

    $root->forceFill(['stack_stopped_at' => now()])->save();
    $this->postJson(route('threads.stack.children.store', $root), $body)
        ->assertUnprocessable()
        ->assertJsonPath('message', 'This stack was stopped, so it cannot start sub-threads.')
        ->assertJsonPath('errors.stack.0', 'This stack was stopped, so it cannot start sub-threads.');
});

it('adds a sub-thread from the app with a send key', function () {
    Queue::fake();
    $root = stackLifeRoot();
    $headers = phoneHeadersFor(User::factory()->create());
    $body = ['name' => 'Scout', 'brief' => 'Look around.', 'kind' => 'research'];

    $this->postJson(route('app.threads.stack.children.store', $root->public_id), $body, $headers)->assertUnprocessable();
    $this->postJson(route('app.threads.stack.children.store', $root->public_id), [...$body, 'send_key' => STACK_LIFE_SEND_KEY], $headers)->assertCreated();

    expect(Thread::query()->where('parent_thread_id', $root->id)->sole()->spawn_key)->toBe(STACK_LIFE_SEND_KEY);
});

/** A main thread that the signed-in person may not see: a private one, or one in a repository they cannot open. */
function stackLifeHiddenRoot(string $why): Thread
{
    if ($why === 'private') {
        return stackLifeRoot()->forceFill(['visibility' => ThreadVisibility::Private, 'owner_user_id' => User::factory()->create()->id]);
    }

    askGitHubWhoOpensRepositories();
    letOpen(Repository::factory()->create(['slug' => 'example/api']), RepositoryPermission::Write);

    return stackLifeRoot();
}

it('answers a stranger on the web like a missing thread', function (string $why) {
    $root = stackLifeHiddenRoot($why);
    $root->save();

    $this->actingAs(User::factory()->create())
        ->postJson(route('threads.stack.children.store', $root), ['name' => 'Scout', 'brief' => 'Look around.', 'kind' => 'research'])
        ->assertNotFound();

    expect(Thread::query()->where('parent_thread_id', $root->id)->exists())->toBeFalse();
})->with(['private', 'repository']);

it('answers a stranger in the app like a missing thread', function (string $why) {
    $root = stackLifeHiddenRoot($why);
    $root->save();
    $headers = phoneHeadersFor(User::factory()->create());

    $this->postJson(route('app.threads.stack.children.store', $root->public_id), ['name' => 'Scout', 'brief' => 'Look around.', 'kind' => 'research', 'send_key' => STACK_LIFE_SEND_KEY], $headers)->assertNotFound();

    expect(Thread::query()->where('parent_thread_id', $root->id)->exists())->toBeFalse();
})->with(['private', 'repository']);
