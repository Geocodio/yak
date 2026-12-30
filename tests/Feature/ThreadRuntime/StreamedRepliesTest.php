<?php

use App\Events\ThreadActivity;
use App\Events\ThreadEventBroadcast;
use App\Listeners\PublishThreadActivity;
use App\Models\Thread;
use App\Services\Threads\DeltaBatcher;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Event;

/**
 * @param  list<array<string, mixed>>  $lines
 * @return Collection<int, ThreadEventBroadcast> the events of a new thread
 */
function threadRuntimePublish(array $lines): Collection
{
    $thread = Thread::factory()->create();
    $listener = app(PublishThreadActivity::class);

    foreach ($lines as $sequence => $line) {
        $listener->handle(new ThreadActivity($thread, 1, $sequence, $line));
    }

    return Event::dispatched(ThreadEventBroadcast::class)
        ->map(fn (array $arguments): ThreadEventBroadcast => $arguments[0])
        ->filter(fn (ThreadEventBroadcast $event): bool => $event->threadId === $thread->id)
        ->values();
}

/**
 * @return list<array<string, mixed>>
 */
function threadRuntimeFixtureLines(string $name): array
{
    $lines = array_slice(file(base_path("tests/Fixtures/runner-streams/{$name}.jsonl"), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES), 1);

    return array_map(function (string $json): array {
        $line = json_decode($json, true);
        unset($line['_ms']);

        return $line;
    }, $lines);
}

/**
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function threadRuntimeStreamLine(string $type, array $extra = [], int $index = 0, string $messageId = 'msg_1'): array
{
    return ['type' => 'stream_event', 'api_message_id' => $messageId, 'event' => ['type' => $type, 'index' => $index] + $extra];
}

/**
 * @return array<string, mixed>
 */
function threadRuntimeDelta(string $text, int $index = 0, string $messageId = 'msg_1'): array
{
    return threadRuntimeStreamLine('content_block_delta', ['delta' => ['type' => 'text_delta', 'text' => $text]], $index, $messageId);
}

/**
 * @return array<string, mixed>
 */
function threadRuntimeReply(string $text): array
{
    return ['type' => 'assistant', 'message' => ['id' => 'msg_1', 'content' => [['type' => 'text', 'text' => $text]]]];
}

/**
 * @param  Collection<int, ThreadEventBroadcast>  $events
 * @return Collection<int, ThreadEventBroadcast>
 */
function threadRuntimeCutOff(Collection $events): Collection
{
    return $events->filter(fn (ThreadEventBroadcast $event): bool => ($event->data['cutOff'] ?? false) === true)->values();
}

/**
 * @param  Collection<int, ThreadEventBroadcast>  $events
 * @return Collection<int, ThreadEventBroadcast>
 */
function threadRuntimeOfType(Collection $events, string $type): Collection
{
    return $events->where('type', $type)->values();
}

beforeEach(function (): void {
    Event::fake([ThreadEventBroadcast::class]);
});

it('publishes deltas whose text, offsets and keys match the final entry blocks', function (): void {
    $events = threadRuntimePublish(threadRuntimeFixtureLines('streamed-reply'));
    $deltas = threadRuntimeOfType($events, 'delta');
    $entries = threadRuntimeOfType($events, 'entry')->filter(fn ($event) => ($event->data['role'] ?? null) === 'assistant' && isset($event->data['blockIndex']));

    expect($deltas)->not->toBeEmpty()->and($entries)->not->toBeEmpty();

    $textByKey = [];
    $nextOffset = [];

    foreach ($deltas as $delta) {
        $key = $delta->data['blockKey'];
        expect($delta->data['offset'])->toBe($nextOffset[$key] ?? 0);
        $nextOffset[$key] = $delta->data['offset'] + intdiv(strlen(mb_convert_encoding($delta->data['text'], 'UTF-16LE', 'UTF-8')), 2);
        $textByKey[$key] = ($textByKey[$key] ?? '') . $delta->data['text'];
    }

    foreach ($entries as $entry) {
        $key = $entry->data['messageId'] . ':' . $entry->data['blockIndex'];
        $block = $entry->data['blocks'][0];
        $opening = $deltas->first(fn ($delta) => $delta->data['blockKey'] === $key && $delta->data['offset'] === 0);

        expect($textByKey)->toHaveKey($key)
            ->and($entry->data['startedAt'])->toBeString()
            ->and($opening->data['startedAt'])->toBe($entry->data['startedAt']);

        if ($block['type'] === 'text') {
            expect($textByKey[$key])->toBe($block['text']);
        }
    }
});

it('publishes deltas only for the main reply while sub-agents write', function (): void {
    $events = threadRuntimePublish(threadRuntimeFixtureLines('streamed-subagent'));
    $entryKeys = threadRuntimeOfType($events, 'entry')
        ->filter(fn ($event) => ($event->data['role'] ?? null) === 'assistant' && isset($event->data['blockIndex']) && ! isset($event->data['agentId']))
        ->map(fn ($event) => $event->data['messageId'] . ':' . $event->data['blockIndex']);
    $deltaKeys = threadRuntimeOfType($events, 'delta')->map(fn ($event) => $event->data['blockKey'])->unique();

    expect($deltaKeys)->not->toBeEmpty()
        ->and($deltaKeys->diff($entryKeys)->all())->toBe([]);

    $ignored = threadRuntimePublish([
        ['type' => 'stream_event', 'parent_tool_use_id' => 'toolu_1', 'api_message_id' => 'msg_1', 'event' => ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'x']]],
        ['type' => 'result', 'result' => 'done'],
    ]);
    expect(threadRuntimeOfType($ignored, 'delta'))->toHaveCount(0);

    $agentLine = ['parent_tool_use_id' => 'toolu_1', 'agent_id' => 'agent-1'];
    $interleaved = threadRuntimePublish([
        threadRuntimeStreamLine('content_block_start'), threadRuntimeDelta('Three agents are running. '),
        ['type' => 'assistant', 'message' => ['id' => 'agent_msg', 'content' => [['type' => 'text', 'text' => 'agent says hi']]]] + $agentLine,
        ['type' => 'user', 'isSynthetic' => true, 'message' => ['content' => 'agent context']] + $agentLine,
        threadRuntimeDelta('Meanwhile I will check the routes.'),
        threadRuntimeReply('Three agents are running. Meanwhile I will check the routes.'),
        threadRuntimeStreamLine('content_block_stop'),
        ['type' => 'result', 'result' => 'done'],
    ]);
    expect(threadRuntimeOfType($interleaved, 'stream.reset'))->toHaveCount(0)
        ->and(threadRuntimeCutOff($interleaved))->toHaveCount(0)
        ->and(threadRuntimeOfType($interleaved, 'delta')->map(fn ($delta) => $delta->data['offset'])->all())->toBe([0, 26]);
});

it('stores the streamed text of a block that never got its assistant line above the result, and keeps no stream state', function (): void {
    foreach (['runner exit' => ['type' => 'broker', 'event' => 'runner_exited'], 'result' => ['type' => 'result', 'result' => 'done']] as $case => $endLine) {
        $events = threadRuntimePublish([threadRuntimeStreamLine('content_block_start'), threadRuntimeDelta('Hello '), threadRuntimeDelta('wor'), $endLine]);
        $cutOff = threadRuntimeCutOff($events);

        expect($cutOff)->toHaveCount(1, $case)
            ->and($cutOff[0]->type)->toBe('entry', $case)
            ->and($cutOff[0]->data['role'])->toBe('assistant', $case)
            ->and($cutOff[0]->data['messageId'])->toBe('msg_1', $case)
            ->and($cutOff[0]->data['blockIndex'])->toBe(0, $case)
            ->and($cutOff[0]->data['cutReason'])->toBe('restarted', $case)
            ->and($cutOff[0]->data['startedAt'])->toBeString($case)
            ->and($cutOff[0]->data['blocks'][0]['text'])->toBe('Hello wor', $case)
            ->and($cutOff[0]->data['blocks'][0]['html'])->toContain('Hello wor')
            ->and(app(DeltaBatcher::class)->hasStateFor($cutOff[0]->threadId))->toBeFalse($case);
    }

    $events = threadRuntimePublish([
        threadRuntimeStreamLine('content_block_start'), threadRuntimeDelta('Partial answer that'),
        ['type' => 'result', 'subtype' => 'error_during_execution', 'is_error' => true],
    ]);
    $types = $events->map(fn ($event) => $event->type === 'entry' ? (($event->data['cutOff'] ?? false) ? 'cutOff' : $event->data['role']) : $event->type);
    expect($types->filter(fn ($type) => in_array($type, ['cutOff', 'result'], true))->values()->all())->toBe(['cutOff', 'result']);
});

it('stores a finished block once and ignores a tail that arrives after it', function (): void {
    foreach (['result' => ['type' => 'result', 'result' => 'done'], 'runner exit' => ['type' => 'broker', 'event' => 'runner_exited']] as $case => $endLine) {
        $events = threadRuntimePublish([threadRuntimeStreamLine('content_block_start'), threadRuntimeDelta('hi'), threadRuntimeReply('hi'), $endLine]);

        expect(threadRuntimeOfType($events, 'entry')->filter(fn ($event) => ($event->data['role'] ?? null) === 'assistant'))->toHaveCount(1, $case)
            ->and(threadRuntimeCutOff($events))->toHaveCount(0, $case)
            ->and(threadRuntimeOfType($events, 'delta'))->toHaveCount(1, $case)
            ->and(app(DeltaBatcher::class)->hasStateFor($events[0]->threadId))->toBeFalse($case);
    }

    $events = threadRuntimePublish([
        threadRuntimeStreamLine('content_block_start'), threadRuntimeDelta('- Fixed the loggin'),
        threadRuntimeReply('- Fixed the logging'),
        threadRuntimeDelta('g'), threadRuntimeStreamLine('content_block_stop'), threadRuntimeStreamLine('message_stop'),
        ['type' => 'result', 'result' => '- Fixed the logging'],
    ]);
    $entry = $events->first(fn ($event) => $event->type === 'entry' && ($event->data['role'] ?? null) === 'assistant');
    expect(threadRuntimeOfType($events, 'delta')->filter(fn ($event) => $event->sequence > $entry->sequence))->toHaveCount(0)
        ->and(threadRuntimeCutOff($events))->toHaveCount(0);

    $unstreamed = threadRuntimePublish([threadRuntimeStreamLine('content_block_start'), threadRuntimeReply('hi')]);
    expect(threadRuntimeOfType($unstreamed, 'entry')->sole()->data)->not->toHaveKey('blockIndex')->not->toHaveKey('startedAt');
});

it('stores a later block of a message and drops the partial that a stream reset abandoned', function (): void {
    $later = threadRuntimePublish([
        threadRuntimeStreamLine('content_block_start'), threadRuntimeDelta('one'), threadRuntimeReply('one'),
        threadRuntimeStreamLine('content_block_stop'), threadRuntimeStreamLine('content_block_start', index: 1), threadRuntimeDelta('two', 1),
        ['type' => 'broker', 'event' => 'runner_exited'],
    ]);
    $cutOff = threadRuntimeCutOff($later);
    expect($cutOff)->toHaveCount(1)
        ->and($cutOff[0]->data['messageId'] . ':' . $cutOff[0]->data['blockIndex'])->toBe('msg_1:1');

    $reset = threadRuntimePublish([
        threadRuntimeStreamLine('content_block_start'), threadRuntimeDelta('Hello '),
        ['type' => 'user', 'isSynthetic' => true, 'message' => ['content' => 'x']],
        threadRuntimeStreamLine('content_block_start', messageId: 'msg_2'), threadRuntimeDelta('Hello again', messageId: 'msg_2'),
        ['type' => 'result', 'result' => 'done'],
    ]);
    expect(threadRuntimeOfType($reset, 'stream.reset'))->toHaveCount(1)
        ->and(threadRuntimeCutOff($reset))->toHaveCount(1)
        ->and(threadRuntimeCutOff($reset)[0]->data['messageId'])->toBe('msg_2');
});

it('names the last streamed block when an interrupt arrives', function (): void {
    $events = threadRuntimePublish(threadRuntimeFixtureLines('streamed-interrupt'));
    $cuts = threadRuntimeOfType($events, 'block.cut');
    $entry = $events->last(fn ($event) => $event->type === 'entry' && isset($event->data['blockIndex']));

    expect($cuts)->toHaveCount(1)
        ->and($cuts[0]->data['blockKey'])->toBe($entry->data['messageId'] . ':' . $entry->data['blockIndex'])
        ->and($cuts[0]->data['cutReason'])->toBe('stopped')
        ->and(threadRuntimeCutOff($events))->toHaveCount(0);
});

it('redacts a secret split across two deltas in the cut-off entry', function (): void {
    $events = threadRuntimePublish([
        threadRuntimeStreamLine('content_block_start'), threadRuntimeDelta('key sk-ant-abc12'), threadRuntimeDelta('3456789xyz done'),
        ['type' => 'broker', 'event' => 'runner_exited'],
    ]);
    $cutOff = threadRuntimeCutOff($events);

    expect($cutOff)->toHaveCount(1)
        ->and($cutOff[0]->data['blocks'][0]['text'])->toContain('[redacted]')->not->toContain('sk-ant');
});
