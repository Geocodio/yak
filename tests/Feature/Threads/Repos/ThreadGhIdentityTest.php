<?php

use App\Enums\TurnMessageKind;
use App\Enums\TurnState;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Services\Threads\Repos\ThreadGhIdentity;

require_once __DIR__ . '/../../../Support/ThreadTurnsHelpers.php';

/**
 * A thread with a running turn whose first prompt has the given attributes.
 *
 * @param  array<string, mixed>  $prompt
 * @return array{0: Thread, 1: TaskRun}
 */
function ghIdentityThreadRunningWithPrompt(array $prompt): array
{
    [$thread, $task] = threadWithTask();
    $run = TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $task->id, 'turn_state' => TurnState::Running]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'kind' => TurnMessageKind::Prompt, 'text' => 'Do it', 'source' => 'thread', ...$prompt]);

    return [$thread, $run];
}

function ghIdentityLinkedUser(): User
{
    $user = User::factory()->withGitHub(random_int(1000, 999999))->create();
    $user->forceFill(['github_access_token' => 'ghu_token', 'github_refresh_token' => 'ghr_token'])->save();

    return $user;
}

it('is the bot when no turn is running', function () {
    [$thread] = threadWithTask();

    expect(ThreadGhIdentity::for($thread)->key())->toBe('bot');
});

it('is the bot when a system-sourced turn has no person', function () {
    [$thread] = ghIdentityThreadRunningWithPrompt(['source' => 'system', 'author_user_id' => null, 'author_name' => null]);

    expect(ThreadGhIdentity::for($thread)->key())->toBe('bot');
});

it('a scheduled automation turn is the bot', function () {
    $user = ghIdentityLinkedUser();
    [$thread] = ghIdentityThreadRunningWithPrompt(['source' => 'automation', 'author_user_id' => $user->id, 'author_name' => $user->name]);

    expect(ThreadGhIdentity::for($thread)->key())->toBe('bot');
});

it('is the person when they have a linked GitHub token', function () {
    $user = ghIdentityLinkedUser();
    [$thread] = ghIdentityThreadRunningWithPrompt(['author_user_id' => $user->id, 'author_name' => $user->name]);

    $identity = ThreadGhIdentity::for($thread);

    expect($identity->key())->toBe("person:{$user->id}")
        ->and($identity->person->id)->toBe($user->id);
});

it('is read, keeping the person, when they have no GitHub token', function () {
    $user = User::factory()->create();
    $user->forceFill(['github_id' => null, 'github_access_token' => null])->save();
    [$thread] = ghIdentityThreadRunningWithPrompt(['author_user_id' => $user->id, 'author_name' => $user->name]);

    $identity = ThreadGhIdentity::for($thread);

    expect($identity->key())->toBe('read')
        ->and($identity->person->id)->toBe($user->id);
});

it('is read for a speaker outside Yak', function () {
    [$thread] = ghIdentityThreadRunningWithPrompt(['source' => 'slack', 'author_user_id' => null, 'author_name' => 'Sam']);

    $identity = ThreadGhIdentity::for($thread);

    expect($identity->key())->toBe('read')
        ->and($identity->person)->toBeNull();
});

it("the identity follows the turn's first prompt, not a later message", function () {
    $first = ghIdentityLinkedUser();
    $second = ghIdentityLinkedUser();
    [$thread, $run] = ghIdentityThreadRunningWithPrompt(['author_user_id' => $first->id, 'author_name' => $first->name]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'kind' => TurnMessageKind::Steer, 'text' => 'Also this', 'source' => 'thread', 'author_user_id' => $second->id, 'author_name' => $second->name]);

    expect(ThreadGhIdentity::for($thread)->key())->toBe("person:{$first->id}");
});

it('is the bot when a CI-sourced turn has no person', function () {
    [$thread] = ghIdentityThreadRunningWithPrompt(['source' => 'ci', 'author_user_id' => null, 'author_name' => null]);

    expect(ThreadGhIdentity::for($thread)->key())->toBe('bot');
});

it('a GitHub comment matched by login is read-only', function () {
    $user = ghIdentityLinkedUser();
    [$thread] = ghIdentityThreadRunningWithPrompt(['source' => 'github', 'author_user_id' => $user->id, 'author_name' => $user->name]);

    $identity = ThreadGhIdentity::for($thread);

    expect($identity->kind)->toBe('read')
        ->and($identity->person)->toBeNull();
});

it('an email turn is read-only', function () {
    $user = ghIdentityLinkedUser();
    [$thread] = ghIdentityThreadRunningWithPrompt(['source' => 'email', 'author_user_id' => $user->id, 'author_name' => $user->name]);

    $identity = ThreadGhIdentity::for($thread);

    expect($identity->kind)->toBe('read')
        ->and($identity->person)->toBeNull();
});

it('a Slack turn of a linked person acts as the person', function () {
    $user = ghIdentityLinkedUser();
    [$thread] = ghIdentityThreadRunningWithPrompt(['source' => 'slack', 'author_user_id' => $user->id, 'author_name' => $user->name]);

    expect(ThreadGhIdentity::for($thread)->key())->toBe("person:{$user->id}");
});

it('a token without a refresh token is read-only and never the person', function () {
    $user = ghIdentityLinkedUser();
    $user->forceFill(['github_refresh_token' => null])->save();
    [$thread] = ghIdentityThreadRunningWithPrompt(['author_user_id' => $user->id, 'author_name' => $user->name]);

    $identity = ThreadGhIdentity::for($thread);

    expect($identity->kind)->toBe('read')
        ->and($identity->person)->toBeNull();
});
