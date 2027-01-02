<?php

use App\Enums\StackThreadMessageKind;
use App\Enums\ThreadKind;
use App\Events\ThreadActivity;
use App\Models\StackThreadMessage;
use App\Models\Thread;
use App\Models\ThreadDiff;
use App\Services\Stacks\ChildCardPublisher;
use App\Services\Stacks\ChildSpawner;
use App\Services\Threads\ThreadSteps;
use Illuminate\Support\Facades\DB;

/** @return list<array<string, mixed>> */
function stackNewsCards(Thread $thread): array
{
    return DB::table('thread_events')->where('thread_id', $thread->id)->where('type', 'child')->orderBy('sequence')->pluck('payload')->map(fn (string $payload): array => json_decode($payload, true))->all();
}

function stackNewsScout(): Thread
{
    return Thread::factory()->child(Thread::factory()->create())->create(['name' => 'scout', 'kind' => ThreadKind::Research, 'model' => 'haiku', 'branch' => null]);
}

function stackNewsToolUse(string $tool): array
{
    return ['type' => 'assistant', 'message' => ['id' => 'm1', 'content' => [['type' => 'tool_use', 'id' => 't1', 'name' => $tool, 'input' => []]]]];
}

it('puts one card of a sub-thread on the stream of its parent only', function (): void {
    $child = stackNewsScout();

    app(ChildCardPublisher::class)->publish($child);
    app(ChildCardPublisher::class)->publish($child->parent);

    expect(stackNewsCards($child->parent))->toBe([[
        'childThreadId' => $child->public_id,
        'name' => 'scout',
        'kind' => 'research',
        'model' => 'haiku',
        'state' => 'starting',
        'step' => null,
        'stepsKey' => null,
        'resultSummary' => null,
        'branch' => null,
        'messagesPaused' => false,
        'mergedAt' => null,
        'question' => null,
        'filesChanged' => null,
        'additions' => null,
        'deletions' => null,
        'conflictResolved' => false,
        'decision' => null,
    ]])->and(stackNewsCards($child))->toBe([]);
});

it('shows the open question and the changed lines until the parent answers', function (): void {
    $child = stackNewsScout();
    ThreadDiff::factory()->create(['thread_id' => $child->id, 'files_count' => 3, 'additions' => 12, 'deletions' => 4]);
    $text = ['root_thread_id' => $child->root_thread_id, 'from_thread_id' => $child->id, 'to_thread_id' => $child->parent_thread_id];
    StackThreadMessage::factory()->create([...$text, 'kind' => StackThreadMessageKind::Question, 'text' => 'Which table?']);

    app(ChildCardPublisher::class)->publish($child);
    StackThreadMessage::factory()->create([...$text, 'from_thread_id' => $child->parent_thread_id, 'to_thread_id' => $child->id, 'kind' => StackThreadMessageKind::Answer, 'text' => 'users']);
    app(ChildCardPublisher::class)->publish($child);

    [$asked, $answered] = stackNewsCards($child->parent);
    expect($asked)->toMatchArray(['question' => 'Which table?', 'filesChanged' => 3, 'additions' => 12, 'deletions' => 4])
        ->and($answered['question'])->toBeNull();
});

it('tells the board of the parent each time the to-do list of a sub-thread changes', function (): void {
    $child = stackNewsScout();
    $save = fn (string $state) => app(ThreadSteps::class)->replace($child, [['title' => 'Read the code', 'state' => $state]]);

    $save('active');
    $save('active');
    $save('done');
    app(ThreadSteps::class)->replace($child->parent, [['title' => 'Plan', 'state' => 'active']]);

    $keys = array_column(stackNewsCards($child->parent), 'stepsKey');
    expect($keys)->toHaveCount(2)->each->not->toBeNull()
        ->and($keys[0])->not->toBe($keys[1]);
});

it('records the tool in words as the step of a sub-thread and throttles its card', function (string $tool, string $step): void {
    $child = stackNewsScout();

    event(new ThreadActivity($child, 1, 1, stackNewsToolUse($tool)));
    event(new ThreadActivity($child, 1, 2, stackNewsToolUse('Read')));

    expect($child->fresh()->current_step)->toBe('Read')
        ->and(stackNewsCards($child->parent))->toHaveCount(1)
        ->and(stackNewsCards($child->parent)[0]['step'])->toBe($step);
})->with([
    'tool of Claude' => ['Grep', 'Grep'],
    'tool of Yak' => ['mcp__yak__update_steps', 'Update steps'],
    'tool of a connection' => ['mcp__linear__save_comment', 'Linear: save comment'],
]);

it('ignores lines that are not tool calls and threads that are not sub-threads', function (): void {
    $child = stackNewsScout();

    event(new ThreadActivity($child, 1, 1, ['type' => 'assistant', 'message' => ['id' => 'm', 'content' => [['type' => 'text', 'text' => 'hi']]]]));
    event(new ThreadActivity($child->parent, 1, 1, stackNewsToolUse('Grep')));

    expect($child->fresh()->current_step)->toBeNull()
        ->and($child->parent->fresh()->current_step)->toBeNull()
        ->and(stackNewsCards($child->parent))->toBe([]);
});

it('publishes a card when a sub-thread is spawned', function (): void {
    $root = Thread::factory()->create();

    $spawned = app(ChildSpawner::class)->spawn($root, 'worker', 'Do it.', ThreadKind::Research, null);

    expect(stackNewsCards($root))->toHaveCount(1)
        ->and(stackNewsCards($root)[0])->toMatchArray(['childThreadId' => $spawned->public_id, 'state' => 'starting']);
});
