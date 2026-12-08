<?php

use App\Enums\SteeringMode;
use App\Enums\TaskRunKind;
use App\Enums\ThreadLockHolder;
use App\Enums\TurnState;
use App\Jobs\Threads\StartRepositoryTurnJob;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Teleport\HeldEvents;
use App\Services\Threads\QueuedMessageRunner;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../../Support/ThreadTurnsHelpers.php';
require_once __DIR__ . '/../../../Support/ThreadTurnHelpers.php';
require_once __DIR__ . '/../../../Support/FinishTurnHelpers.php';

beforeEach(function () {
    Queue::fake();
    Repository::factory()->create(['slug' => 'acme-web', 'github_full_name' => 'acme/web']);
});

/**
 * Runs the sibling comment job for `$login` on the context's thread and returns the stored prompt row and the text
 * the fake runner received.
 *
 * @param  array<string, mixed>  $context
 * @return array{message: ThreadTurnMessage, text: string}
 */
function startSiblingCommentTurn(array $context, ?string $login): array
{
    $row = ThreadRepository::factory()->for($context['thread'])->changes()->withPullRequest(12)->create(['repo' => 'acme-web', 'branch' => 'yak/x']);

    (new StartRepositoryTurnJob($row->id, 'Repository: acme/web. Rename the field.', 5, $login))->handle(app(ThreadTurns::class), app(HeldEvents::class));

    $turns = array_values(array_filter($context['sent'], fn (array $sent): bool => $sent['command'] === 'turn'));
    $run = TaskRun::query()->where('thread_id', $context['thread']->id)->latest('id')->firstOrFail();

    return ['message' => ThreadTurnMessage::query()->where('task_run_id', $run->id)->firstOrFail(), 'text' => (string) end($turns)['text']];
}

it('names a sibling repository\'s commenter as an unverified speaker', function () {
    $context = pendingRunYak(['source' => 'dashboard']);

    $turn = startSiblingCommentTurn($context, 'outside-dev');

    expect($turn['message']->only(['author_user_id', 'author_name', 'source']))->toBe(['author_user_id' => null, 'author_name' => 'outside-dev', 'source' => 'github'])
        ->and($turn['text'])->toContain('outside-dev');
});

it('names a linked sibling repository commenter as their Yak user', function () {
    $context = pendingRunYak(['source' => 'dashboard']);
    $sam = User::factory()->create(['name' => 'Sam Example', 'github_login' => 'sam']);

    $turn = startSiblingCommentTurn($context, 'sam');

    expect($turn['message']->only(['author_user_id', 'author_name', 'source']))->toBe(['author_user_id' => $sam->id, 'author_name' => 'Sam Example', 'source' => 'thread']);
});

it('stores a sibling commenter\'s steer into a running turn under their name', function (bool $isLinked) {
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('steer')->byDefault();
    [$thread] = runningTurnFor();
    $thread->tasks()->create(YakTask::factory()->make(['repo' => 'acme-web'])->getAttributes());
    $sam = $isLinked ? User::factory()->create(['name' => 'Sam Example', 'github_login' => 'sam']) : null;
    $row = ThreadRepository::factory()->for($thread)->changes()->withPullRequest(12)->create(['repo' => 'acme-web', 'branch' => 'yak/x']);

    (new StartRepositoryTurnJob($row->id, 'Repository: acme/web. Rename the field.', 5, 'sam'))->handle(app(ThreadTurns::class), app(HeldEvents::class));

    $stored = ThreadTurnMessage::query()->where('text', 'Repository: acme/web. Rename the field.')->first()
        ?? PendingSteeringMessage::query()->where('text', 'Repository: acme/web. Rename the field.')->sole();
    expect($stored->only(['author_user_id', 'author_name', 'source']))->toBe(['author_user_id' => $sam?->id, 'author_name' => $isLinked ? 'Sam Example' : 'sam', 'source' => 'github_review']);
})->with(['linked' => true, 'unlinked' => false]);

it('a pull request comment during a turn waits as its own request and runs as a repository event turn', function () {
    $context = pendingRunYak(['source' => 'dashboard']);
    $priya = User::factory()->create(['name' => 'Priya Nair']);
    $run = app(ThreadTurns::class)->start($context['task'], 'Add the export', $priya, null);
    $row = ThreadRepository::factory()->for($context['thread'])->changes()->withPullRequest(12)->create(['repo' => 'acme-web', 'branch' => 'yak/x']);

    (new StartRepositoryTurnJob($row->id, 'Repository: acme/web. Rename the field.', 5, 'outside-dev'))->handle(app(ThreadTurns::class), app(HeldEvents::class));

    $waiting = PendingSteeringMessage::query()->sole();

    expect($waiting->mode)->toBe(SteeringMode::Queue)
        ->and($waiting->starts_as)->toBe(PendingSteeringMessage::STARTS_AS_REPOSITORY_EVENT)
        ->and(array_column($context['sent'], 'command'))->not->toContain('steer');

    $run->forceFill(['turn_state' => TurnState::Completed, 'finished_at' => now()])->save();
    Thread::query()->whereKey($context['thread']->id)->update(['lock_holder' => ThreadLockHolder::None->value, 'lock_turn_id' => null]);
    $started = app(QueuedMessageRunner::class)->afterTurn($run);

    expect($started->kind)->toBe(TaskRunKind::RepositoryEvent)
        ->and($started->prompt)->toContain('[Yak: request from outside-dev, a name from GitHub that Yak has not verified]')
        ->toContain('Rename the field.')
        ->and(PendingSteeringMessage::query()->count())->toBe(0);
});
