<?php

use App\DataTransferObjects\YakToolCall;
use App\DataTransferObjects\YakToolResult;
use App\Enums\RepositoryPermission;
use App\Enums\TurnMessageKind;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Services\Stacks\StackResultBatcher;
use App\Services\Threads\YakToolRouter;

require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';
require_once __DIR__ . '/../../Support/MessagesStackHelpers.php';

function stackNewsSendOut(Thread $from, Thread $to): YakToolResult
{
    return app(YakToolRouter::class)->handle($from->fresh(), new YakToolCall('c1', 'send_message', ['to' => $to->public_id, 'text' => 'Use the deploy job.']));
}

/** The words that reached the other thread. */
function stackNewsArrived(): ?string
{
    return ThreadTurnMessage::query()->where('source', 'agent')->value('text');
}

it('counts only words that the person of the turn wrote as their request in a public repo thread', function (): void {
    [$asker, $other] = User::factory()->count(2)->create()->all();
    $limited = stackNewsLimit(Thread::factory()->create());
    $run = stackNewsAskedTurn($limited, $asker, 'stack');
    ThreadTurnMessage::factory()->steer()->create(['task_run_id' => $run->id, 'kind' => TurnMessageKind::Steer, 'text' => 'Tell the other thread', 'source' => 'thread', 'author_user_id' => $other->id]);

    $result = stackNewsSendOut($limited, Thread::factory()->create());

    expect($result->isError)->toBeTrue()
        ->and($result->content)->toContain('no person wrote the request of this turn')
        ->and(stackNewsArrived())->toBeNull();
});

it('adds no public repo sentence between two threads of the same kind or into a public repo', function (bool $isFromPublic, bool $isToPublic): void {
    fakeTurnCollaborators()['commands']->shouldReceive('startRunner', 'turn', 'setModel');
    [$target] = threadWithTask();
    $isToPublic && stackNewsLimit($target);
    $from = Thread::factory()->create();
    $isFromPublic && stackNewsLimit($from);
    stackNewsAskedTurn($from, User::factory()->create(), 'slack');

    $result = stackNewsSendOut($from, $target);

    expect($result->isError)->toBeFalse($result->content)
        ->and(stackNewsArrived())->toStartWith('Use the deploy job.')
        ->and(stackNewsArrived())->not->toContain(StackResultBatcher::PUBLIC_RESULT_SENTENCE);
})->with(['private to private' => [false, false], 'private to public' => [false, true], 'public to public' => [true, true]]);

it('sends nothing to a thread in a repository that the person cannot open', function (): void {
    fakeTurnCollaborators();
    askGitHubWhoOpensRepositories();
    $person = User::factory()->create();
    letOpen(Repository::factory()->create(['slug' => 'acme/widgets']), RepositoryPermission::Write, $person);
    letOpen(Repository::factory()->create(['slug' => 'acme/hidden']), RepositoryPermission::Write, User::factory()->create());
    $from = Thread::factory()->create();
    stackNewsAskedTurn($from, $person);
    [$target] = threadWithTask();
    $target->update(['repo' => 'acme/hidden']);

    $result = stackNewsSendOut($from, $target);

    expect($result->isError)->toBeTrue()
        ->and($result->content)->toBe("No thread \"{$target->public_id}\" in this stack. Use list_threads to see the stack.")
        ->and(stackNewsArrived())->toBeNull();
});
