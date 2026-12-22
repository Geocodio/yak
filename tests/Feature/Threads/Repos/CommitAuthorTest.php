<?php

use App\Enums\ThreadKind;
use App\Enums\ThreadSource;
use App\Enums\TurnMessageKind;
use App\Enums\TurnState;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Services\IncusSandboxManager;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\IncusThreadSandboxManager;
use App\Services\Threads\Repos\CommitAuthor;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../../Support/ThreadTurnsHelpers.php';

function commitAuthorPerson(string $login): User
{
    return User::factory()->withGitHub(crc32($login))->create(['name' => ucfirst($login), 'github_login' => $login]);
}

/** @param  array<string, mixed>  $prompt */
function commitAuthorTurn(Thread $thread, array $prompt, TurnState $state = TurnState::Running): void
{
    $run = TaskRun::factory()->create(['thread_id' => $thread->id, 'turn_state' => $state]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'kind' => TurnMessageKind::Prompt, 'text' => 'Do it', 'source' => 'thread', 'author_user_id' => null, 'author_name' => null, ...$prompt]);
}

it('is the person the turn works for, also after the turn ended', function (TurnState $state) {
    $thread = Thread::factory()->create(['created_by_user_id' => commitAuthorPerson('jane')->id]);
    commitAuthorTurn($thread, ['author_user_id' => commitAuthorPerson('alex')->id], $state);

    expect(CommitAuthor::for($thread))->toBe(['Alex', crc32('alex') . '+alex@users.noreply.github.com']);
})->with([TurnState::Running, TurnState::Completed]);

it('is the person who started the thread in a turn Yak started by itself', function (string $source) {
    $thread = Thread::factory()->create(['created_by_user_id' => commitAuthorPerson('jane')->id]);
    commitAuthorTurn($thread, ['source' => $source]);

    expect(CommitAuthor::for($thread)[0])->toBe('Jane');
})->with(['system', 'ci']);

it('is Yak when somebody else wrote into a turn Yak started by itself', function (Closure $writer) {
    $thread = Thread::factory()->create(['created_by_user_id' => commitAuthorPerson('jane')->id]);
    commitAuthorTurn($thread, ['source' => 'system']);
    ThreadTurnMessage::factory()->create(['task_run_id' => TaskRun::query()->sole()->id, 'kind' => TurnMessageKind::Steer, 'text' => 'And this', 'author_user_id' => null, ...$writer()]);

    expect(CommitAuthor::for($thread))->toBeNull();
})->with([
    'without a Yak account' => [fn (): array => ['source' => 'slack', 'author_name' => 'Somebody']],
    'a teammate' => [fn (): array => ['source' => 'thread', 'author_user_id' => commitAuthorPerson('alex')->id]],
]);

it('is the person who wrote the brief of a sub-thread, never the starter of the main thread', function (?string $login, ?string $name) {
    $parent = Thread::factory()->create(['created_by_user_id' => commitAuthorPerson('jane')->id]);
    $child = Thread::factory()->child($parent)->create(['created_by_user_id' => $parent->created_by_user_id, 'brief_by_user_id' => $login === null ? null : commitAuthorPerson($login)->id]);
    commitAuthorTurn($child, ['source' => 'system']);

    expect(CommitAuthor::for($child)[0] ?? null)->toBe($name);
})->with([['alex', 'Alex'], [null, null]]);

it('is Yak when a sender without a Yak account asked, not the person who started the thread', function (string $source, ?string $name) {
    $thread = Thread::factory()->create(['created_by_user_id' => commitAuthorPerson('jane')->id, 'git_author_name' => 'Jane C', 'git_author_email' => 'jane@example.com']);
    commitAuthorTurn($thread, ['source' => $source, 'author_name' => $name]);

    expect(CommitAuthor::for($thread))->toBeNull();
})->with([['slack', 'Somebody'], ['github', 'Somebody'], ['linear', null], ['thread', 'Somebody']]);

it('keeps the local git email of a teleported thread out of a public repo', function () {
    Repository::factory()->public()->create(['slug' => 'acme/open']);
    $thread = Thread::factory()->create(['repo' => 'acme/open', 'created_by_user_id' => commitAuthorPerson('jane')->id, 'git_author_name' => 'Jane C', 'git_author_email' => 'jane@example.com']);

    expect(CommitAuthor::for($thread))->toBe(['Jane', crc32('jane') . '+jane@users.noreply.github.com']);
});

it('leaves the author of the parent alone when a research sub-thread shares its sandbox', function () {
    $child = Thread::factory()->child(Thread::factory()->create(['sandbox_container' => 'box']))->create(['kind' => ThreadKind::Research, 'sandbox_container' => 'box']);
    app()->instance(SandboxManager::class, Mockery::mock(IncusThreadSandboxManager::class)->shouldIgnoreMissing());
    $this->mock(IncusSandboxManager::class)->shouldNotReceive('configureGitIdentity');

    expect($child->sharesParentSandbox())->toBeTrue();
    app(CommitAuthor::class)->install($child);
});

it('logs when the author could not be set', function () {
    Process::fake(['*' => Process::result(errorOutput: 'could not lock config file', exitCode: 255)]);
    Log::shouldReceive('channel')->with('yak')->once()->andReturnSelf();
    Log::shouldReceive('warning')->once()->withArgs(fn (string $message, array $context): bool => $context['error'] === 'could not lock config file');

    app(IncusSandboxManager::class)->configureGitIdentity('yak-task-1');
});

it('is Yak when no person is behind the work', function (Closure $thread) {
    expect(CommitAuthor::for($thread()))->toBeNull();
})->with([
    'a Sentry alert' => [function () {
        $thread = Thread::factory()->create(['created_by_user_id' => null]);
        commitAuthorTurn($thread, ['source' => 'sentry']);

        return $thread;
    }],
    'an automation, though its turn names the owner' => [function () {
        $owner = commitAuthorPerson('jane');
        $thread = Thread::factory()->create(['created_by_user_id' => $owner->id, 'source' => ThreadSource::Automation]);
        commitAuthorTurn($thread, ['source' => 'automation', 'author_user_id' => $owner->id]);

        return $thread;
    }],
]);

it('keeps the email address of a person without a linked GitHub account out of commits', function () {
    $thread = Thread::factory()->create(['created_by_user_id' => User::factory()->create()->id]);

    expect(CommitAuthor::for($thread))->toBeNull();
});

it('uses the git identity of a teleported thread for its creator only', function () {
    $thread = Thread::factory()->create(['created_by_user_id' => commitAuthorPerson('jane')->id, 'git_author_name' => 'Jane C', 'git_author_email' => 'jane@example.com']);
    commitAuthorTurn($thread, ['author_user_id' => $thread->created_by_user_id]);
    expect(CommitAuthor::for($thread))->toBe(['Jane C', 'jane@example.com']);

    commitAuthorTurn($thread, ['author_user_id' => commitAuthorPerson('alex')->id]);
    expect(CommitAuthor::for($thread)[0])->toBe('Alex');
});

it('sets the person as the author and Yak as the committer in a sandbox', function () {
    config()->set('yak.git_user_name', 'Yak');
    config()->set('yak.git_user_email', 'yak@example.com');
    Process::fake();

    app(IncusSandboxManager::class)->configureGitIdentity('yak-task-1', ['Jane', 'jane@example.com']);

    Process::assertRan(function ($process): bool {
        $command = is_array($process->command) ? implode(' ', $process->command) : $process->command;

        return preg_match('/user\.email \S*jane@example\.com.*committer\.email \S*yak@example\.com/s', $command) === 1;
    });
});

it('sets the person of each new turn as the author when two people take turns in one thread', function () {
    Queue::fake();
    fakeTurnCollaborators()['commands']->shouldIgnoreMissing();
    [$thread, $task] = threadWithTask();
    $sandboxes = Mockery::mock(IncusThreadSandboxManager::class)->shouldIgnoreMissing();
    $sandboxes->shouldReceive('exec')->andReturn(Process::result());
    $sandboxes->shouldReceive('containerName')->andReturn('box');
    app()->instance(SandboxManager::class, $sandboxes);
    $authors = [];
    $this->mock(IncusSandboxManager::class)->shouldReceive('configureGitIdentity')->andReturnUsing(function (string $container, ?array $author) use (&$authors): void {
        $authors[] = $author[0] ?? null;
    });

    foreach (['jane', 'alex'] as $login) {
        $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'claude_account_id' => $thread->claude_account_id, 'turn_state' => TurnState::Pending, 'prompt_uuid' => fake()->uuid(), 'prompt' => 'go']);
        ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'kind' => TurnMessageKind::Prompt, 'text' => 'Do it', 'source' => 'thread', 'author_user_id' => commitAuthorPerson($login)->id]);
        app(ThreadTurns::class)->dispatchTurn($thread->refresh(), $run);
        $run->forceFill(['turn_state' => TurnState::Completed])->save();
    }

    expect($authors)->toBe(['Jane', 'Alex']);
});
