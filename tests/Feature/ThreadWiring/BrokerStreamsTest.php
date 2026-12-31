<?php

use App\DataTransferObjects\StreamEntry;
use App\Services\Threads\FakeBrokerStreams;
use App\Services\Threads\RedisBrokerStreams;

afterEach(fn () => stopStartedLocalRedis());

it('registers, reads, redelivers, trims, dead-letters and deletes the same way in the fake and in Redis', function (string $kind): void {
    $client = $kind === 'redis' ? localRedisClient() : null;
    $streams = $client === null ? new FakeBrokerStreams : new RedisBrokerStreams('streams_test');
    $push = function (string $channel, int $generation, int $sequence, array $line, bool $fromBroker = false) use ($client, $streams): void {
        $client === null
            ? $streams->pushOut($channel, $generation, $sequence, $line, $fromBroker)
            : $client->xAdd($channel . ':out', '*', ['generation' => (string) $generation, 'sequence' => (string) $sequence, 'line' => json_encode($line), 'origin' => $fromBroker ? 'broker' : '']);
    };

    $streams->register('threads:2');
    $streams->register('threads:1');
    $streams->register('runs:9');

    expect($streams->channels('threads:'))->toBe(['threads:1', 'threads:2'])
        ->and($streams->channels('runs:'))->toBe(['runs:9']);

    $streams->unregister('threads:1');
    expect($streams->channels('threads:'))->toBe(['threads:2']);

    $push('threads:1', 1, 1, ['type' => 'runner.started'], true);
    $push('threads:1', 1, 2, ['type' => 'assistant']);
    $entries = $streams->read(['threads:1'], 'driver-a', 10, 10);

    expect($entries)->toHaveCount(2)
        ->and($entries[0])->toBeInstanceOf(StreamEntry::class)
        ->and([$entries[0]->channel, $entries[0]->generation, $entries[0]->sequence, $entries[0]->line, $entries[0]->fromBroker])->toBe(['threads:1', 1, 1, ['type' => 'runner.started'], true])
        ->and($entries[1]->line['type'])->toBe('assistant')
        ->and($entries[1]->fromBroker)->toBeFalse()
        ->and($streams->read([], 'driver-a', 10, 10))->toBe([]);

    $push('threads:3', 1, 1, ['type' => 'one']);
    $first = $streams->read(['threads:3'], 'driver-a', 10, 1);
    $push('threads:3', 1, 2, ['type' => 'two']);

    expect($streams->read(['threads:3'], 'driver-a', 10, 1)[0]->id)->toBe($first[0]->id);

    $streams->ack($first[0]);
    expect($streams->read(['threads:3'], 'driver-a', 10, 1)[0]->line['type'])->toBe('two');

    foreach ([1, 2, 3] as $sequence) {
        $push('threads:4', 1, $sequence, ['n' => $sequence]);
    }
    $entries = $streams->read(['threads:4'], 'driver-a', 10, 10);
    array_map($streams->ack(...), $entries);
    $streams->trimBefore('threads:4', $entries[1]->id);
    $remaining = $streams instanceof FakeBrokerStreams
        ? array_map(fn (StreamEntry $entry): int => $entry->sequence, $streams->outbound('threads:4'))
        : array_map(fn (array $fields): int => (int) $fields['sequence'], array_values($client->xRange('threads:4:out', '-', '+')));

    expect($remaining)->toBe([2, 3]);

    $push('threads:5', 2, 7, ['type' => 'poison']);
    $entry = $streams->read(['threads:5'], 'driver-a', 10, 1)[0];

    expect($streams->recordFailure($entry))->toBe(1)
        ->and($streams->recordFailure($entry))->toBe(2);

    $streams->deadLetter($entry, 'handler exploded');

    expect($streams->read(['threads:5'], 'driver-a', 10, 10))->toBe([])
        ->and($streams->recordFailure($entry))->toBe(1);

    $push('threads:6', 1, 1, ['type' => 'one']);
    expect($streams->command('threads:6', ['type' => 'turn', 'text' => 'hi']))->not->toBe('');
    $streams->command('threads:6', ['type' => 'end']);

    if ($streams instanceof FakeBrokerStreams) {
        expect($streams->commands('threads:6'))->toBe([['type' => 'turn', 'text' => 'hi'], ['type' => 'end']]);
    } else {
        expect(array_map(fn (array $fields): mixed => json_decode($fields['command'], true), array_values($client->xRange('threads:6:in', '-', '+'))))
            ->toBe([['type' => 'turn', 'text' => 'hi'], ['type' => 'end']]);
    }

    $streams->delete('threads:6');

    expect($streams->read(['threads:6'], 'driver-a', 10, 10))->toBe([]);
    if ($client !== null) {
        expect($client->exists('threads:6:in'))->toBe(0);
    }
})->with(['fake', 'redis']);

it('dead-letters a malformed entry and keeps the keys of each runner server apart in Redis', function (): void {
    $client = localRedisClient();
    $streams = new RedisBrokerStreams('streams_test', null, fn (): array => ['local', 'runner-1']);
    $client->xAdd('threads:1:out', '*', ['generation' => 'x', 'sequence' => '1', 'line' => 'not json']);
    $client->xAdd('threads:1:out', '*', ['generation' => '1', 'sequence' => '2', 'line' => '{"type":"ok"}']);

    $entries = $streams->read(['threads:1'], 'driver-a', 10, 10);

    expect($entries)->toHaveCount(1)
        ->and($entries[0]->sequence)->toBe(2)
        ->and($client->xLen('threads:1:dead'))->toBe(1)
        ->and($client->xLen('threads:1:out'))->toBe(1);

    expect($streams->register('threads:5@runner-1'))->toBeTrue()
        ->and($streams->register('threads:5@runner-1'))->toBeFalse()
        ->and($client->sMembers('broker:channels@runner-1'))->toBe(['threads:5'])
        ->and($client->sMembers('broker:channels'))->toBe([]);

    $streams->register('threads:6');
    $streams->command('threads:5@runner-1', ['type' => 'end']);
    $client->xAdd('threads:5:out@runner-1', '*', ['generation' => '1', 'sequence' => '1', 'line' => json_encode(['type' => 'x']), 'origin' => '']);
    $entries = $streams->read(['threads:5@runner-1'], 'driver-a', 10, 10);

    expect($client->xLen('threads:5:in@runner-1'))->toBe(1)
        ->and($entries)->toHaveCount(1)
        ->and($entries[0]->channel)->toBe('threads:5@runner-1')
        ->and($streams->channels('threads:'))->toBe(['threads:5@runner-1', 'threads:6']);

    $streams->command('threads:5', ['type' => 'end']);
    $streams->delete('threads:5@runner-1');

    expect($client->exists('threads:5:in@runner-1', 'threads:5:out@runner-1'))->toBe(0)
        ->and($client->xLen('threads:5:in'))->toBe(1);

    $streams->unregister('threads:5@runner-1');
    expect($client->sMembers('broker:channels@runner-1'))->toBe([]);
});
