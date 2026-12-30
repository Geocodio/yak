<?php

use App\Enums\TurnMessageKind;
use App\Enums\TurnState;
use App\Models\TaskRun;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Services\Threads\Repos\ThreadGhIdentity;

require_once __DIR__ . '/../../../Support/ThreadTurnsHelpers.php';

it('acts as the person only for their own typed or Slack request with a token that can be rotated', function () {
    [$thread, $task] = threadWithTask();
    expect(ThreadGhIdentity::for($thread)->key())->toBe('bot');

    $linked = User::factory()->withGitHub(1001)->create(['github_access_token' => 'ghu_token', 'github_refresh_token' => 'ghr_token']);
    $other = User::factory()->withGitHub(1002)->create(['github_access_token' => 'ghu_other', 'github_refresh_token' => 'ghr_other']);
    $unlinked = User::factory()->create(['github_id' => null, 'github_access_token' => null]);
    $run = TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $task->id, 'turn_state' => TurnState::Running]);
    $prompt = ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'kind' => TurnMessageKind::Prompt, 'text' => 'Do it', 'source' => 'thread', 'author_user_id' => $linked->id]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'kind' => TurnMessageKind::Steer, 'text' => 'Also this', 'source' => 'thread', 'author_user_id' => $other->id]);

    $keyFor = function (string $source, ?User $author) use ($prompt, $thread): string {
        $prompt->update(['source' => $source, 'author_user_id' => $author?->id, 'author_name' => $author->name ?? 'Sam']);

        return ThreadGhIdentity::for($thread)->key();
    };

    foreach (['thread', 'slack'] as $source) {
        expect($keyFor($source, $linked))->toBe("person:{$linked->id}");
    }

    foreach (['automation', 'github', 'github_review', 'linear', 'email'] as $source) {
        expect([$source, $keyFor($source, $linked)])->toBe([$source, 'bot']);
    }

    foreach (['system', 'ci', 'slack'] as $source) {
        expect([$source, $keyFor($source, null)])->toBe([$source, 'bot']);
    }

    expect($keyFor('thread', $unlinked))->toBe('read')
        ->and(ThreadGhIdentity::for($thread)->person?->id)->toBe($unlinked->id);

    $linked->forceFill(['github_refresh_token' => null])->save();
    expect($keyFor('thread', $linked))->toBe('read')
        ->and(ThreadGhIdentity::for($thread)->person?->id)->toBe($linked->id);
});
