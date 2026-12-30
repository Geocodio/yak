<?php

use App\Enums\ThreadVisibility;
use App\Models\Device;
use App\Models\TaskRun;
use App\Models\Teleport;
use App\Models\Thread;
use App\Models\ThreadFileEdit;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\ThreadRequesters;
use Illuminate\Support\Facades\DB;

/**
 * @param  array<string, mixed>  $attributes
 */
function threadRuntimeRequest(Thread $thread, array $attributes): ThreadTurnMessage
{
    $task = $thread->tasks()->first() ?? YakTask::factory()->create(['thread_id' => $thread->id, 'source' => 'dashboard']);
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'started_at' => $attributes['created_at'] ?? now()]);

    return ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, ...$attributes]);
}

it('lists the people who asked, in order, once each, with few queries', function (): void {
    $thread = Thread::factory()->create();
    $priya = User::factory()->create(['name' => 'Priya Nair']);
    $sam = User::factory()->create(['name' => 'Sam Example']);
    threadRuntimeRequest($thread, ['author_user_id' => $priya->id, 'author_name' => 'Priya Nair', 'created_at' => now()->subHours(2)]);
    threadRuntimeRequest($thread, ['author_user_id' => $sam->id, 'author_name' => 'Sam Example', 'created_at' => now()->subHours(2)]);
    threadRuntimeRequest($thread, ['author_user_id' => $priya->id, 'author_name' => 'Priya Nair']);
    // The same name without an account is another person for each source.
    threadRuntimeRequest($thread, ['author_name' => 'Sam Example', 'source' => 'linear', 'kind' => 'steer']);
    threadRuntimeRequest($thread, ['author_name' => 'Sam Example', 'source' => 'slack', 'kind' => 'steer']);
    threadRuntimeRequest($thread, ['author_name' => null, 'author_user_id' => null]);

    DB::enableQueryLog();
    $requesters = app(ThreadRequesters::class)->since($thread);
    expect(count(DB::getQueryLog()))->toBeLessThanOrEqual(2);
    DB::disableQueryLog();

    expect($requesters->pluck('name')->all())->toBe(['Priya Nair', 'Sam Example', 'Sam Example', 'Sam Example'])
        ->and($requesters[0]['user']->is($priya))->toBeTrue()
        ->and($requesters[1]['user']->is($sam))->toBeTrue()
        ->and($requesters[2]['user'])->toBeNull()
        ->and($requesters[3]['user'])->toBeNull()
        ->and(app(ThreadRequesters::class)->since($thread, now()->subHour())->pluck('name')->all())->toBe(['Priya Nair', 'Sam Example', 'Sam Example']);
});

it('reads a family of one root, two sub-threads, an earlier and a later thread in a fixed number of queries', function (): void {
    $earlier = Thread::factory()->create();
    $root = Thread::factory()->create(['continued_from_thread_id' => $earlier->id]);
    $children = Thread::factory()->count(2)->create(['parent_thread_id' => $root->id, 'root_thread_id' => $root->id]);
    $users = User::factory()->count(3)->create();
    foreach ([$root, ...$children] as $thread) {
        foreach ($users as $user) {
            threadRuntimeRequest($thread, ['author_user_id' => $user->id]);
        }
    }
    ThreadFileEdit::factory()->create(['thread_id' => $children[1]->id, 'user_id' => $users[0]->id]);
    Teleport::factory()->create(['thread_id' => $earlier->id, 'device_id' => Device::factory()->create(['user_id' => $users[1]->id])->id]);
    Thread::factory()->create(['continued_from_thread_id' => $root->id]);

    DB::enableQueryLog();
    $requesters = app(ThreadRequesters::class)->everyoneWhoAskedIn($children[0]);

    expect(count(DB::getQueryLog()))->toBe(8)
        ->and($requesters)->toHaveCount(3);
});

it('counts the requesters of a thread that the signed-in person cannot see', function (): void {
    $owner = User::factory()->create();
    $thread = Thread::factory()->create(['visibility' => ThreadVisibility::Private, 'owner_user_id' => $owner->id]);
    YakTask::factory()->create(['thread_id' => $thread->id, 'source' => 'slack', 'author_user_id' => null, 'author_name' => 'Sam Example', 'started_by_user_id' => $owner->id]);
    threadRuntimeRequest($thread, ['author_user_id' => $owner->id, 'author_name' => 'Priya Nair']);
    $this->actingAs(User::factory()->create());

    expect(app(ThreadRequesters::class)->everyoneWhoAskedIn($thread)->pluck('name')->all())->toContain('Priya Nair', 'Sam Example');
});

it('counts a task without an author by its source', function (): void {
    foreach ([
        'dashboard' => false, 'app' => false, 'manual' => false, 'teleport' => false, 'stack' => false, 'system' => false,
        'ci' => false, 'cli' => false, 'ci-failure' => false, 'flaky-test' => false, 'preview-repair' => false,
        'steering with its senders recorded' => false, 'steering' => true,
        'sentry' => true, 'slack' => true, 'linear' => true, 'github' => true, 'github_review' => true, 'email' => true,
    ] as $case => $isCounted) {
        $thread = Thread::factory()->create();
        YakTask::factory()->create([
            'thread_id' => $thread->id,
            'source' => str($case)->before(' ')->toString(),
            'author_user_id' => null,
            'author_name' => null,
            'started_by_user_id' => null,
            'slack_user_id' => null,
            'slack_follow_up_user_id' => null,
            'senders_recorded_at' => $case === 'steering with its senders recorded' ? now() : null,
        ]);

        $requesters = app(ThreadRequesters::class)->everyoneWhoAskedIn($thread);

        expect($requesters)->toHaveCount($isCounted ? 1 : 0, $case)
            ->and($requesters->pluck('user')->filter()->all())->toBe([], $case);
    }
});

it('follows continuations in every direction and ends on a cycle', function (): void {
    $names = fn (Thread $thread): array => app(ThreadRequesters::class)->everyoneWhoAskedIn($thread)->pluck('name')->sort()->values()->all();
    $first = Thread::factory()->create();
    $second = Thread::factory()->create(['continued_from_thread_id' => $first->id]);
    $first->forceFill(['continued_from_thread_id' => $second->id])->save();
    threadRuntimeRequest($first, ['author_name' => 'Priya Nair', 'source' => 'slack']);
    threadRuntimeRequest($second, ['author_name' => 'Jonas Lund', 'source' => 'slack']);

    expect($names($second))->toBe(['Jonas Lund', 'Priya Nair']);

    $earlier = Thread::factory()->create();
    $one = Thread::factory()->create(['continued_from_thread_id' => $earlier->id]);
    $sibling = Thread::factory()->create(['continued_from_thread_id' => $earlier->id]);
    threadRuntimeRequest($one, ['author_name' => 'Priya Nair', 'source' => 'slack']);
    threadRuntimeRequest($sibling, ['author_name' => 'Sam Example', 'source' => 'slack']);

    expect($names($one))->toBe(['Priya Nair', 'Sam Example']);
});
