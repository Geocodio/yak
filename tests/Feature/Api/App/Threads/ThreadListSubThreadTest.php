<?php

use App\Enums\StackThreadMessageKind;
use App\Enums\ThreadKind;
use App\Enums\ThreadShareMode;
use App\Enums\TurnState;
use App\Http\Resources\StackData;
use App\Jobs\Threads\CloseThreadJob;
use App\Models\StackThreadMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\ThreadSharing;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ContractFixture;

function appStackTurn(Thread $thread, TurnState $state): void
{
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $task->id, 'turn_state' => $state]);
}

/** Every sub-thread row of a list answer, keyed by public id. */
function appSubThreadRows(User $viewer, string $filter): Collection
{
    return collect(test()->getJson("/api/app/v1/threads?filter={$filter}", phoneHeadersFor($viewer))->assertOk()->json('threads'))
        ->flatMap(fn (array $row) => $row['children'])->keyBy('id');
}

it('gives each sub-thread the state the stack answer gives it, and no main row has one', function () {
    $user = User::factory()->create(['name' => 'Test person']);
    $root = Thread::factory()->create(['title' => 'Move search', 'created_by_user_id' => $user->id]);
    $make = fn (string $title, array $attributes = []) => Thread::factory()->child($root)->create($attributes + ['title' => $title, 'created_by_user_id' => $user->id]);

    $starting = $make('starting');
    $queued = $make('queued', ['queued_for_slot_at' => now()]);
    $done = $make('done', ['result_summary' => 'All done']);
    $failed = $make('failed');
    StackThreadMessage::factory()->create(['root_thread_id' => $root->id, 'from_thread_id' => $failed->id, 'to_thread_id' => $root->id, 'kind' => StackThreadMessageKind::Failure]);
    $takenOver = $make('takenOver', ['taken_over_at' => now()]);
    $working = $make('working');
    appStackTurn($working, TurnState::Running);
    $waiting = $make('waiting');
    appStackTurn($waiting, TurnState::Completed);

    $response = $this->getJson('/api/app/v1/threads?filter=everyone', phoneHeadersFor($user))->assertOk();
    $row = collect($response->json('threads'))->firstWhere('id', $root->public_id);
    $children = collect($row['children'])->keyBy('id');
    $stack = collect(StackData::for($root, $user)['children'])->keyBy('id');

    expect($row)->not->toHaveKey('stackState')
        ->and($children[$starting->public_id]['stackState'])->toBe('starting')
        ->and($children[$queued->public_id]['stackState'])->toBe('queued')
        ->and($children[$done->public_id]['stackState'])->toBe('done')
        ->and($children[$failed->public_id]['stackState'])->toBe('failed')
        ->and($children[$working->public_id]['stackState'])->toBe('working')
        ->and($children[$waiting->public_id]['stackState'])->toBe('waiting')
        ->and($children[$takenOver->public_id]['takenOver'])->toBeTrue()
        ->and($children[$starting->public_id]['takenOver'])->toBeFalse();

    foreach ($children as $id => $child) {
        expect($child['stackState'])->toBe($stack[$id]['state'])->and($child['takenOver'])->toBe($stack[$id]['takenOver']);
    }

    $closedRoot = Thread::factory()->closed()->create(['created_by_user_id' => $user->id]);
    $closed = Thread::factory()->child($closedRoot)->closed()->create(['created_by_user_id' => $user->id]);
    expect(appSubThreadRows($user, 'closed')[$closed->public_id]['stackState'])->toBe('closed');

    ContractFixture::assertMatches('app', 'threads-children', $response->json(), [
        'needsYou.*.id', 'starred.*.id', 'threads.*.id', 'threads.*.children.*.id', 'threads.*.starter.key', 'threads.*.children.*.starter.key', 'threads.*.lastActivityAt', 'threads.*.children.*.lastActivityAt',
    ]);
});

it('keeps the sub-threads of a hidden thread out, and reads a queued research sub-thread as starting', function () {
    $viewer = User::factory()->create();
    $visibleRoot = Thread::factory()->create(['created_by_user_id' => $viewer->id]);
    $research = Thread::factory()->child($visibleRoot)->create(['kind' => ThreadKind::Research, 'queued_for_slot_at' => now(), 'created_by_user_id' => $viewer->id]);
    $hiddenRoot = Thread::factory()->private(User::factory()->create())->create();
    $underHiddenRoot = Thread::factory()->child($hiddenRoot)->create();

    $response = $this->getJson('/api/app/v1/threads?filter=everyone', phoneHeadersFor($viewer))->assertOk();
    $rows = collect($response->json('threads'));
    $ids = $rows->flatMap(fn (array $row) => [$row['id'], ...array_column($row['children'], 'id')])->all();

    expect($ids)->toContain($research->public_id)
        ->and($ids)->not->toContain($hiddenRoot->public_id)
        ->and($ids)->not->toContain($underHiddenRoot->public_id)
        ->and($rows->flatMap(fn (array $row) => $row['children'])->firstWhere('id', $research->public_id)['stackState'])->toBe('starting');
});

it('reads the sub-thread states with three queries however many there are, and with none when they are closed', function () {
    $user = User::factory()->create();
    $headers = phoneHeadersFor($user);
    $queries = function (string $query = '') use (&$headers): array {
        $this->getJson('/api/app/v1/threads' . $query, $headers)->assertOk();
        DB::flushQueryLog();
        $response = $this->getJson('/api/app/v1/threads' . $query, $headers)->assertOk();
        $log = collect(DB::getQueryLog())->pluck('query')->map(fn (string $sql): string => str_replace('`', '"', $sql));

        return [
            'total' => $log->count(),
            'state' => $log->filter(fn (string $sql): bool => str_contains($sql, 'from "stack_thread_messages"') || str_contains($sql, 'distinct "thread_id" from "task_runs"'))->count(),
            'response' => $response,
        ];
    };
    DB::enableQueryLog();
    $root = Thread::factory()->create(['created_by_user_id' => $user->id]);
    $without = $queries();
    Thread::factory()->child($root)->count(2)->create(['created_by_user_id' => $user->id])->each(fn (Thread $child) => appStackTurn($child, TurnState::Running));
    $two = $queries();
    Thread::factory()->child($root)->count(4)->create(['created_by_user_id' => $user->id])->each(fn (Thread $child) => appStackTurn($child, TurnState::Running));
    $six = $queries();
    // Another person, so that the open sub-threads above are not part of this answer.
    $other = User::factory()->create();
    $headers = phoneHeadersFor($other);
    $closedRoot = Thread::factory()->closed()->create(['created_by_user_id' => $other->id]);
    Thread::factory()->child($closedRoot)->closed()->count(3)->create(['created_by_user_id' => $other->id]);
    $closed = $queries('?filter=closed');

    expect($without['state'])->toBe(0)
        ->and($two['state'])->toBe(3)
        ->and($six['state'])->toBe(3)
        ->and($six['total'])->toBe($two['total'])
        ->and($closed['state'])->toBe(0)
        ->and($closed['response']->json('threads.0.children'))->toHaveCount(3)
        ->and($closed['response']->json('threads.0.children.0.stackState'))->toBe('closed');
});

it('gives a sub-thread the same keys in the star and close answers as in the list', function () {
    $user = User::factory()->create();
    $headers = phoneHeadersFor($user);
    $root = Thread::factory()->create(['created_by_user_id' => $user->id]);
    $child = Thread::factory()->child($root)->create(['taken_over_at' => now(), 'created_by_user_id' => $user->id]);
    $inList = collect($this->getJson('/api/app/v1/threads', $headers)->json('threads.0.children'))->firstWhere('id', $child->public_id);

    $starred = $this->postJson(appThreadPath($child, '/star'), ['starred' => true], $headers)->assertOk()->assertJsonPath('canDelete', false);

    expect($inList['stackState'])->toBe('starting')
        ->and($starred->json('stackState'))->toBe('starting')
        ->and($starred->json('takenOver'))->toBeTrue();

    Queue::fake();
    $this->postJson(appThreadPath($child, '/close'), [], $headers)->assertStatus(202)
        ->assertJsonPath('stackState', 'starting')
        ->assertJsonPath('takenOver', true)
        ->assertJsonPath('run.status', 'pending');
    runPushedJobs(CloseThreadJob::class);

    $this->postJson(appThreadPath($child, '/star'), ['starred' => true], $headers)->assertOk()
        ->assertJsonPath('stackState', 'closed')
        ->assertJsonPath('takenOver', true)
        ->assertJsonPath('canClose', false);
    $this->postJson(appThreadPath($root, '/star'), ['starred' => true], $headers)->assertOk()
        ->assertJsonMissingPath('stackState')
        ->assertJsonMissingPath('canClose');
});

it('lets everyone who can see a sub-thread close it, and nobody else', function () {
    $owner = User::factory()->create();
    $reader = User::factory()->create();
    $privateRoot = privateThreadOf($owner);
    $privateChild = Thread::factory()->child($privateRoot)->create();
    app(ThreadSharing::class)->apply($privateRoot, $owner, ThreadShareMode::People, [$reader->id]);
    $teamRoot = Thread::factory()->create(['created_by_user_id' => $owner->id]);
    $teamChild = Thread::factory()->child($teamRoot)->create();

    foreach ([$owner, $reader] as $viewer) {
        $rows = appSubThreadRows($viewer, 'everyone');

        expect($rows[$privateChild->public_id]['canClose'])->toBeTrue()->and($rows[$teamChild->public_id]['canClose'])->toBeTrue();
    }

    $this->postJson(appThreadPath($teamChild, '/star'), ['starred' => true], phoneHeadersFor($reader))->assertOk()->assertJsonPath('canClose', true);
    Queue::fake();
    $this->postJson(appThreadPath($privateChild, '/close'), [], phoneHeadersFor($reader))->assertStatus(202)->assertJsonPath('run.kind', 'thread.close');
    runPushedJobs(CloseThreadJob::class);

    $outsider = User::factory()->create();
    expect(appSubThreadRows($outsider, 'everyone')->has($privateChild->public_id))->toBeFalse();
    $this->postJson(appThreadPath($privateChild, '/close'), [], phoneHeadersFor($outsider))->assertNotFound();

    $closedRoot = Thread::factory()->closed()->create(['created_by_user_id' => $owner->id]);
    $closedChild = Thread::factory()->child($closedRoot)->closed()->create();
    expect(appSubThreadRows($owner, 'closed')[$closedChild->public_id]['canClose'])->toBeFalse();
});
