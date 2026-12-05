<?php

use App\DataTransferObjects\TurnSpeaker;
use App\Enums\ThreadVisibility;
use App\Models\Device;
use App\Models\PendingSteeringMessage;
use App\Models\TaskRun;
use App\Models\Teleport;
use App\Models\Thread;
use App\Models\ThreadFileEdit;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\ThreadRequesters;

function requesterMessage(Thread $thread, array $attributes, $startedAt = null): ThreadTurnMessage
{
    $task = $thread->tasks()->first() ?? YakTask::factory()->create(['thread_id' => $thread->id, 'source' => 'dashboard']);
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'started_at' => $startedAt ?? now()]);

    return ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, ...$attributes]);
}

it('lists the people who asked, in order, once each', function () {
    $thread = Thread::factory()->create();
    $priya = User::factory()->create(['name' => 'Priya Nair']);
    $jonas = User::factory()->create(['name' => 'Jonas Lund']);
    $sam = User::factory()->create(['name' => 'Sam Example']);
    requesterMessage($thread, ['author_user_id' => $priya->id, 'author_name' => 'Priya Nair']);
    requesterMessage($thread, ['author_user_id' => $jonas->id, 'author_name' => 'Jonas Lund']);
    requesterMessage($thread, ['author_user_id' => $priya->id, 'author_name' => 'Priya Nair']);
    requesterMessage($thread, ['author_user_id' => $sam->id, 'author_name' => 'Sam Example', 'kind' => 'steer']);

    $requesters = app(ThreadRequesters::class)->since($thread);

    expect($requesters->pluck('name')->all())->toBe(['Priya Nair', 'Jonas Lund', 'Sam Example'])
        ->and($requesters->first()['user']->is($priya))->toBeTrue();
});

it('counts only requests after the last pull request', function () {
    $thread = Thread::factory()->create();
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'pr_opened_at' => now()->subHour()]);
    requesterMessage($thread, ['author_name' => 'Priya Nair', 'source' => 'linear', 'created_at' => now()->subHours(2)], now()->subHours(2));
    requesterMessage($thread, ['author_name' => 'Jonas Lund', 'source' => 'linear', 'created_at' => now()->subMinutes(10)], now()->subMinutes(10));

    expect(app(ThreadRequesters::class)->since($thread, $task->pr_opened_at)->pluck('name')->all())->toBe(['Jonas Lund'])
        ->and(app(ThreadRequesters::class)->since($thread)->count())->toBe(2);
});

it('keeps a requester who has only a name', function () {
    $thread = Thread::factory()->create();
    requesterMessage($thread, ['author_name' => 'Sam Example', 'source' => 'linear', 'kind' => 'steer']);
    requesterMessage($thread, ['author_name' => null, 'author_user_id' => null]);

    $requesters = app(ThreadRequesters::class)->since($thread);

    expect($requesters)->toHaveCount(1)
        ->and($requesters->first()['user'])->toBeNull()
        ->and($requesters->first()['name'])->toBe('Sam Example');
});

it('treats a person with an account and a person with only the same name as different people', function () {
    $thread = Thread::factory()->create();
    $sam = User::factory()->create(['name' => 'Sam Example']);
    requesterMessage($thread, ['author_user_id' => $sam->id, 'author_name' => 'Sam Example']);
    requesterMessage($thread, ['author_name' => 'Sam Example', 'source' => 'linear']);
    requesterMessage($thread, ['author_name' => 'Sam Example', 'source' => 'slack']);

    expect(app(ThreadRequesters::class)->since($thread))->toHaveCount(3);
});

it('reads the messages with one query', function () {
    $thread = Thread::factory()->create();
    foreach (User::factory()->count(3)->create() as $user) {
        requesterMessage($thread, ['author_user_id' => $user->id, 'author_name' => $user->name]);
    }

    DB::enableQueryLog();
    app(ThreadRequesters::class)->since($thread);

    expect(count(DB::getQueryLog()))->toBeLessThanOrEqual(2);
});

it('reads a family of one root, two sub-threads, an earlier and a later thread and 300 messages in a fixed number of queries', function () {
    $earlier = Thread::factory()->create();
    $root = Thread::factory()->create(['continued_from_thread_id' => $earlier->id]);
    $children = Thread::factory()->count(2)->create(['parent_thread_id' => $root->id, 'root_thread_id' => $root->id]);
    $users = User::factory()->count(3)->create();
    foreach ([$root, ...$children] as $thread) {
        for ($index = 0; $index < 100; $index++) {
            requesterMessage($thread, ['author_user_id' => $users[$index % 3]->id]);
        }
    }

    ThreadFileEdit::factory()->create(['thread_id' => $children[1]->id, 'user_id' => $users[0]->id]);
    Teleport::factory()->create(['thread_id' => $earlier->id, 'device_id' => Device::factory()->create(['user_id' => $users[1]->id])->id]);
    Thread::factory()->create(['continued_from_thread_id' => $root->id]);
    DB::enableQueryLog();
    $requesters = app(ThreadRequesters::class)->everyoneWhoAskedIn($children[0]);
    $queries = count(DB::getQueryLog());

    expect($requesters)->toHaveCount(3)->and($queries)->toBe(8);
});

it('keeps the lists of sources Yak writes in agreement', function () {
    $taskSources = (new ReflectionClassConstant(TurnSpeaker::class, 'YAK_SOURCES'))->getValue();
    $nobodySources = (new ReflectionClassConstant(TurnSpeaker::class, 'NOBODY_SOURCES'))->getValue();
    $gateSources = ThreadRequesters::SOURCES_ADDING_NOBODY;

    expect($nobodySources)->toBe(PendingSteeringMessage::YAK_SOURCES)
        ->and(array_diff(PendingSteeringMessage::YAK_SOURCES, $gateSources))->toBe([])
        ->and(array_values(array_diff($taskSources, $gateSources)))->toBe(ThreadRequesters::YAK_SOURCES_JUDGED_BY_THE_GATE)
        ->and(array_intersect($gateSources, ['slack', 'linear', 'github', 'github_review', 'email', 'thread']))->toBe([]);
});

it('counts the requesters of a thread the signed-in user cannot see', function () {
    $owner = User::factory()->create();
    $thread = Thread::factory()->create(['visibility' => ThreadVisibility::Private, 'owner_user_id' => $owner->id]);
    YakTask::factory()->create(['thread_id' => $thread->id, 'source' => 'slack', 'author_user_id' => null, 'author_name' => 'Sam Example', 'started_by_user_id' => $owner->id]);
    requesterMessage($thread, ['author_user_id' => $owner->id, 'author_name' => 'Priya Nair']);
    $this->actingAs(User::factory()->create());

    expect(app(ThreadRequesters::class)->everyoneWhoAskedIn($thread)->pluck('name')->all())->toContain('Priya Nair', 'Sam Example');
});

it('counts an authorless task by its source', function (string $source, ?bool $isSendersRecorded, bool $addsRequesterWithoutAccess) {
    $thread = Thread::factory()->create();
    YakTask::factory()->create([
        'thread_id' => $thread->id,
        'source' => $source,
        'author_user_id' => null,
        'author_name' => null,
        'started_by_user_id' => null,
        'slack_user_id' => null,
        'slack_follow_up_user_id' => null,
        'senders_recorded_at' => $isSendersRecorded ? now() : null,
    ]);

    $requesters = app(ThreadRequesters::class)->everyoneWhoAskedIn($thread);

    expect($requesters->count())->toBe($addsRequesterWithoutAccess ? 1 : 0)
        ->and($requesters->every(fn (array $requester): bool => $requester['user'] === null))->toBeTrue();
})->with([
    'dashboard' => ['dashboard', null, false],
    'app' => ['app', null, false],
    'manual' => ['manual', null, false],
    'teleport' => ['teleport', null, false],
    'stack' => ['stack', null, false],
    'system' => ['system', null, false],
    'ci' => ['ci', null, false],
    'cli' => ['cli', null, false],
    'ci-failure' => ['ci-failure', null, false],
    'flaky-test' => ['flaky-test', null, false],
    'preview-repair' => ['preview-repair', null, false],
    'steering with its senders recorded' => ['steering', true, false],
    'steering written before senders were recorded' => ['steering', false, true],
    'sentry' => ['sentry', null, true],
    'slack' => ['slack', null, true],
    'linear' => ['linear', null, true],
    'github' => ['github', null, true],
    'github_review' => ['github_review', null, true],
    'email' => ['email', null, true],
]);

it('ends the family walk on a cycle of continuations', function () {
    $first = Thread::factory()->create();
    $second = Thread::factory()->create(['continued_from_thread_id' => $first->id]);
    $first->forceFill(['continued_from_thread_id' => $second->id])->save();
    requesterMessage($first, ['author_name' => 'Priya Nair', 'source' => 'slack']);
    requesterMessage($second, ['author_name' => 'Jonas Lund', 'source' => 'slack']);

    expect(app(ThreadRequesters::class)->everyoneWhoAskedIn($second)->pluck('name')->sort()->values()->all())->toBe(['Jonas Lund', 'Priya Nair']);
});

it('counts a sibling continuation of the same earlier thread', function () {
    $earlier = Thread::factory()->create();
    $one = Thread::factory()->create(['continued_from_thread_id' => $earlier->id]);
    $sibling = Thread::factory()->create(['continued_from_thread_id' => $earlier->id]);
    Thread::factory()->create();
    requesterMessage($one, ['author_name' => 'Priya Nair', 'source' => 'slack']);
    requesterMessage($sibling, ['author_name' => 'Sam Example', 'source' => 'slack']);

    expect(app(ThreadRequesters::class)->everyoneWhoAskedIn($one)->pluck('name')->sort()->values()->all())->toBe(['Priya Nair', 'Sam Example']);
});
