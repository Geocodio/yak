<?php

use App\Enums\RepositoryPermission;
use App\Enums\TaskMode;
use App\Enums\ThreadVisibility;
use App\Jobs\RunYakJob;
use App\Models\ClaudeAccount;
use App\Models\Connection;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadConnectionUse;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Threads\ThreadStarter;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->widgets = Repository::factory()->create(['slug' => 'acme/widgets']);
    config(['yak.default_model' => 'opus']);
    Queue::fake();
});

/**
 * @param  list<string>  $extraRepositories
 */
function startThread(?int $accountId = null, ?string $model = null, array $extraRepositories = [], ?Thread $follows = null): Thread
{
    return app(ThreadStarter::class)->start(test()->user, 'acme/widgets', TaskMode::Fix, "Fix the login bug\nit crashes", $accountId, $model, extraRepositories: array_map(fn (string $slug): array => ['repo' => $slug, 'role' => 'context'], $extraRepositories), follows: $follows);
}

it('creates the thread, its task and its repository row and starts the first turn', function () {
    $account = ClaudeAccount::factory()->default()->create(['owner_user_id' => $this->user->id]);

    $thread = startThread();

    expect($thread->title)->toBe('Fix the login bug')
        ->and($thread->repo)->toBe('acme/widgets')
        ->and($thread->created_by_user_id)->toBe($this->user->id)
        ->and($thread->owner_user_id)->toBe($this->user->id)
        ->and($thread->claude_account_id)->toBe($account->id)
        ->and($thread->visibility)->toBe(ThreadVisibility::Team)
        ->and(ThreadRepository::query()->where('thread_id', $thread->id)->sole()->sandbox_path)->toBe('/workspace');
    $task = $thread->tasks()->sole();
    expect($task->source)->toBe('dashboard')->and($task->description)->toBe("Fix the login bug\nit crashes");
    Queue::assertPushed(RunYakJob::class, fn (RunYakJob $job) => $job->task->is($task));
});

it('uses the chosen account and model and remembers the sensitive data of the thread it follows', function () {
    ClaudeAccount::factory()->default()->create(['owner_user_id' => $this->user->id]);
    $chosen = ClaudeAccount::factory()->create(['owner_user_id' => $this->user->id]);
    $followed = Thread::factory()->create();
    $connection = Connection::factory()->sensitive()->create();
    ThreadConnectionUse::factory()->create(['root_thread_id' => $followed->id, 'connection_id' => $connection->id]);

    $thread = startThread($chosen->id, 'haiku', follows: $followed);

    expect($thread->claude_account_id)->toBe($chosen->id)
        ->and($thread->model)->toBe('haiku')
        ->and(ThreadConnectionUse::query()->where(['root_thread_id' => $thread->id, 'connection_id' => $connection->id])->exists())->toBeTrue();
});

it('starts nothing without a usable account of the person', function () {
    expect(fn () => startThread())->toThrow(RuntimeException::class, 'No usable Claude account');

    ClaudeAccount::factory()->default()->create(['owner_user_id' => $this->user->id]);
    $foreign = ClaudeAccount::factory()->create();

    expect(fn () => startThread($foreign->id))->toThrow(RuntimeException::class, 'not available to you')
        ->and(Thread::query()->count())->toBe(0);
});

it('starts nothing in a repository the person cannot open on GitHub', function () {
    ClaudeAccount::factory()->default()->create(['owner_user_id' => $this->user->id]);
    $secret = Repository::factory()->create(['slug' => 'acme/secret']);
    $teammate = User::factory()->create();
    letOpen($secret, RepositoryPermission::Write, $this->user);
    letOpen($this->widgets, RepositoryPermission::Write, $teammate);
    askGitHubWhoOpensRepositories();

    expect(fn () => startThread())->toThrow(ValidationException::class, 'You cannot open acme/widgets on GitHub, or it is not on Yak.');

    $secret->people()->delete();
    letOpen($secret, RepositoryPermission::Write, $teammate);
    letOpen($this->widgets, RepositoryPermission::Write, $this->user);
    askGitHubWhoOpensRepositories();

    expect(fn () => startThread(extraRepositories: ['acme/secret']))->toThrow(ValidationException::class, 'You cannot open acme/secret on GitHub, or it is not on Yak.')
        ->and(Thread::query()->count())->toBe(0);
    Queue::assertNothingPushed();
});

it('refuses an extra repository it cannot add', function (string $slug, string $message) {
    ClaudeAccount::factory()->default()->create(['owner_user_id' => $this->user->id]);
    Repository::factory()->create(['slug' => 'acme/old', 'is_active' => false]);

    expect(fn () => startThread(extraRepositories: [$slug]))->toThrow(ValidationException::class, $message)
        ->and(Thread::query()->count())->toBe(0);
})->with([
    'the main repository again' => ['acme/widgets', 'acme/widgets is already part of this thread.'],
    'an inactive repository' => ['acme/old', 'Install the Yak GitHub app on acme/old, or ask an admin.'],
]);
