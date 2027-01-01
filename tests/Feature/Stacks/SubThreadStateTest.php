<?php

use App\Enums\StackThreadMessageKind;
use App\Enums\ThreadAgentStatus;
use App\Enums\ThreadKind;
use App\Enums\ThreadSandboxState;
use App\Enums\TurnState;
use App\Http\Resources\StackData;
use App\Http\Resources\ThreadAgentsData;
use App\Jobs\StartChildThreadJob;
use App\Models\StackThreadMessage;
use App\Models\Thread;
use App\Models\ThreadAgent;
use App\Models\ThreadEvent;
use App\Models\User;
use App\Services\Stacks\ChildCardPublisher;
use App\Services\Stacks\StackListing;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../Support/ViewsStackHelpers.php';

it('shows a sub-thread without a run as starting, and as waiting for a spot only when it has its own sandbox to wait for', function () {
    $parent = Thread::factory()->create();
    $starting = Thread::factory()->child($parent)->create();
    $queued = Thread::factory()->child($parent)->create(['queued_for_slot_at' => now()]);
    $research = Thread::factory()->child($parent)->create(['kind' => ThreadKind::Research, 'queued_for_slot_at' => now()]);
    $expected = [$starting->public_id => 'starting', $queued->public_id => 'queued', $research->public_id => 'starting'];

    expect(array_column(ThreadAgentsData::for($parent)['subThreads'], 'state', 'id'))->toBe($expected)
        ->and(array_column(StackData::for($parent, User::factory()->create())['children'], 'state', 'id'))->toBe($expected);

    app(ChildCardPublisher::class)->publish($starting);

    expect(ThreadEvent::query()->where('thread_id', $parent->id)->where('type', 'child')->sole()->payload['state'])->toBe('starting');
});

it('shows a sub-thread as working while its turn runs and as waiting after it', function () {
    $child = Thread::factory()->child(Thread::factory()->create())->create();
    $run = stackViewRun($child);

    expect(StackListing::state($child))->toBe('working')
        ->and(StackListing::states(collect([$child]))[$child->id])->toBe('working');

    $run->forceFill(['turn_state' => TurnState::Completed])->save();

    expect(StackListing::state($child))->toBe('waiting')
        ->and(StackListing::states(collect([$child]))[$child->id])->toBe('waiting');
});

it('goes by the newest failure of a sub-thread that failed more than once', function () {
    $child = Thread::factory()->child(Thread::factory()->create())->create();
    $fail = fn (int $minutesAgo) => StackThreadMessage::factory()->create(['root_thread_id' => $child->root_thread_id, 'from_thread_id' => $child->id, 'to_thread_id' => $child->parent_thread_id, 'kind' => StackThreadMessageKind::Failure, 'created_at' => now()->subMinutes($minutesAgo)]);
    $fail(30);
    $fail(20);
    stackViewRun($child)->forceFill(['turn_state' => TurnState::Completed, 'started_at' => now()->subMinutes(10)])->save();

    expect(StackListing::state($child))->toBe('waiting');

    $fail(5);

    expect(StackListing::state($child))->toBe('failed');
});

it('shows a sub-thread as working while a helper goes on after the reply', function () {
    config(['yak.threads.subagents' => true]);
    $child = Thread::factory()->child(Thread::factory()->create())->create(['result_summary' => 'Done.']);
    stackViewRun($child, TurnState::Completed);
    $agent = ThreadAgent::factory()->create(['thread_id' => $child->id]);

    expect(StackListing::state($child))->toBe('working')
        ->and(StackListing::states(collect([$child]))[$child->id])->toBe('working');

    $agent->update(['status' => ThreadAgentStatus::Completed]);

    expect(StackListing::state($child))->toBe('done');
});

it('puts a result and a failure of a sub-thread into the conversation of its parent', function () {
    $parent = Thread::factory()->create();
    $child = Thread::factory()->child($parent)->create(['title' => 'Read the README']);
    $publish = function (StackThreadMessageKind $kind, string $text) use ($parent, $child): array {
        $row = StackThreadMessage::factory()->create(['root_thread_id' => $parent->id, 'from_thread_id' => $child->id, 'to_thread_id' => $parent->id, 'kind' => $kind, 'text' => $text]);
        app(ChildCardPublisher::class)->publishResult($row);

        $event = ThreadEvent::query()->where('thread_id', $parent->id)->where('type', 'child.result')->orderByDesc('sequence')->firstOrFail();
        expect($event->payload['id'])->toBe($row->id);

        return $event->payload;
    };

    $result = $publish(StackThreadMessageKind::Result, "1. The first lines of `README.md`:\n\n- one");

    expect($result)->toMatchArray(['childThreadId' => $child->public_id, 'title' => 'Read the README', 'kind' => 'implement', 'state' => 'done', 'reason' => null])
        ->and($result['html'])->toContain('<code>README.md</code>', '<li>one</li>');

    expect($publish(StackThreadMessageKind::Failure, "Sub-thread builder failed before finishing.\nSecond line."))
        ->toMatchArray(['state' => 'failed', 'reason' => 'Sub-thread builder failed before finishing.']);
});

it('starts the waiting sub-thread when a person raises the limit by one', function () {
    Queue::fake();
    config(['yak.threads.person_awake_cap' => 4, 'yak.threads.awake_cap' => 4]);
    $root = Thread::factory()->create(['child_awake_limit' => 1]);
    Thread::factory()->child($root)->create(['sandbox_state' => ThreadSandboxState::Running]);
    $waiting = Thread::factory()->child($root)->create(['queued_for_slot_at' => now()]);

    $this->actingAs(User::factory()->create())->patch(route('threads.stack.limit', $root), ['limit' => 2])->assertRedirect();

    expect($root->fresh()->child_awake_limit)->toBe(2);
    Queue::assertPushed(StartChildThreadJob::class, fn (StartChildThreadJob $job): bool => $job->childThreadId === $waiting->id);
});
