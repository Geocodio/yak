<?php

use App\Enums\ThreadSource;
use App\Enums\TurnMessageKind;
use App\Enums\TurnState;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Services\IncusSandboxManager;
use App\Services\Threads\Repos\CommitAuthor;
use Illuminate\Support\Facades\Process;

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

it('is the person who started the thread in a turn Yak started by itself', function () {
    $thread = Thread::factory()->create(['created_by_user_id' => commitAuthorPerson('jane')->id]);
    commitAuthorTurn($thread, ['source' => 'system']);

    expect(CommitAuthor::for($thread)[0])->toBe('Jane');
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
