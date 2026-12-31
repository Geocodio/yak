<?php

use App\Enums\RepositoryPermission;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\CoOwner\PushHold;

it('leaves the push to Yak unless every person who asked can write', function (?RepositoryPermission $permission, bool $isKnown, bool $isHeld): void {
    fakeYakFiles(['config.yml' => "version: 1\nco_owner_gate:\n  mode: enforce\n"]);
    askGitHubWhoOpensRepositories();
    $repository = Repository::factory()->create();
    $writer = User::factory()->create();
    $other = User::factory()->create();
    letOpen($repository, RepositoryPermission::Write, $writer);
    if ($permission !== null) {
        letOpen($repository, $permission, $other);
    }
    $thread = Thread::factory()->create(['repo' => $repository->slug]);
    $task = YakTask::factory()->create(['repo' => $repository->slug, 'thread_id' => $thread->id, 'started_by_user_id' => $writer->id, 'source' => 'dashboard']);
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id]);
    ThreadTurnMessage::factory()->steer()->create(['task_run_id' => $run->id, 'author_user_id' => $isKnown ? $other->id : null, 'source' => $isKnown ? 'thread' : 'slack']);

    expect(app(PushHold::class)->applies($thread))->toBe($isHeld);
})->with([
    'a second writer' => [RepositoryPermission::Write, true, false],
    'a reader' => [RepositoryPermission::Read, true, true],
    'a person whom GitHub does not let in' => [null, true, true],
    'somebody whom Yak does not know' => [null, false, true],
]);
