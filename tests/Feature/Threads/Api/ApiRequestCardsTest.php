<?php

use App\Enums\ApiRequestSender;
use App\Enums\ApiResponseState;
use App\Enums\TurnState;
use App\Models\TaskRun;
use App\Models\ThreadApiRequest;
use App\Models\ThreadApiResponse;
use App\Services\Threads\Api\ApiRequestCards;
use App\Services\Threads\Api\ApiRequests;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/../../../Support/ThreadPreviewHelpers.php';
require_once __DIR__ . '/../../../Support/ApiRequestHelpers.php';

beforeEach(function (): void {
    $this->thread = apiThread();
    $this->run = TaskRun::factory()->create(['thread_id' => $this->thread->id, 'turn_state' => TurnState::Running, 'started_at' => now(), 'finished_at' => null]);
});

/** A finished send of Claude in the turn, on its request of that name. */
function yakSend(object $test, string $name, array $attributes = []): ThreadApiResponse
{
    $request = ThreadApiRequest::query()->where('thread_id', $test->thread->id)->where('name', $name)->first()
        ?? ThreadApiRequest::factory()->byYak()->create(['thread_id' => $test->thread->id, 'name' => $name]);

    return ThreadApiResponse::factory()->create([
        'thread_api_request_id' => $request->id,
        'sent_by' => ApiRequestSender::Yak,
        'task_run_id' => $test->run->id,
        'path' => '/v1/orders',
        'expected_status' => 200,
        'code_fingerprint' => 'before',
        ...$attributes,
    ]);
}

/** @return list<array<string, mixed>> The cards stored in the conversation, newest first. */
function storedCards(object $test): array
{
    return DB::table('thread_events')->where('thread_id', $test->thread->id)->where('type', 'api_requests.card')->orderByDesc('sequence')->pluck('payload')
        ->map(fn (string $payload): array => json_decode($payload, true))->all();
}

function cardOf(object $test): ?array
{
    return app(ApiRequestCards::class)->cardFor($test->thread->fresh(), $test->run->id);
}

it('gives one line per kept request of the turn, in the order of the first send', function (): void {
    ThreadApiRequest::factory()->byYak()->create(['thread_id' => $this->thread->id, 'name' => 'Lists orders', 'app' => 'storefront']);
    $rejects = yakSend($this, 'Rejects a bad id', ['expected_status' => 422, 'status' => 500]);
    yakSend($this, 'Lists orders', ['status' => 500]);
    $again = yakSend($this, 'Lists orders');
    yakSend($this, 'Explores')->request->update(['is_kept' => false]);
    yakSend($this, 'Sent by a person', ['sent_by' => ApiRequestSender::Person]);
    yakSend($this, 'Still going', ['state' => ApiResponseState::Sending]);
    yakSend($this, 'Another turn', ['task_run_id' => null]);

    $card = cardOf($this);

    expect($card['turnId'])->toBe($this->run->id)
        ->and(array_column($card['lines'], 'name'))->toBe(['Rejects a bad id', 'Lists orders'])
        ->and($card['lines'][0])->toMatchArray(['requestId' => $rejects->request->public_id, 'responseId' => $rejects->public_id, 'method' => 'GET', 'path' => '/v1/orders', 'expectedStatus' => 422, 'status' => 500, 'state' => 'answered', 'comparison' => null, 'earlierResponseId' => null])
        ->and($card['lines'][1])->toMatchArray(['app' => 'storefront', 'responseId' => $again->public_id, 'status' => 200]);
});

it('publishes nothing when there is no kept response in the turn', function (): void {
    app(ApiRequestCards::class)->publish($this->thread, $this->run->id);

    expect(cardOf($this))->toBeNull()->and(storedCards($this))->toBe([]);
});

it('compares with the last response that has another code fingerprint', function (array $earlier, string $comparison): void {
    yakSend($this, 'Lists orders', ['response_body' => '{"a":0}']);
    $before = yakSend($this, 'Lists orders', ['response_body' => '{"a":1,"b":2}', ...$earlier]);
    $after = yakSend($this, 'Lists orders', ['response_body' => '{"b":2,"a":1}', 'code_fingerprint' => 'after']);

    $line = cardOf($this)['lines'][0];

    expect($line['responseId'])->toBe($after->public_id)
        ->and($line['earlierResponseId'])->toBe($before->public_id)
        ->and($line['comparison'])->toBe($comparison);
})->with([
    'the same answer' => [[], 'same'],
    'another status' => [['status' => 500], 'changed'],
    'another body' => [['response_body' => '{"a":2}'], 'changed'],
]);

it('makes no statement without a response of other code', function (): void {
    yakSend($this, 'Lists orders');
    yakSend($this, 'Lists orders');

    expect(cardOf($this)['lines'][0]['comparison'])->toBeNull()->and(cardOf($this)['lines'][0]['earlierResponseId'])->toBeNull();
});

it('shows the stored values of the named paths, cut at 120 characters', function (): void {
    yakSend($this, 'Lists orders', [
        'response_body' => json_encode(['data' => [['status' => 'shipped', 'note' => str_repeat('x', 300), 'count' => 3, 'ok' => false, 'gone' => null, 'tags' => ['a/b']]]]),
        'shown_paths' => ['data.0.status', 'data.0.note', 'data.0.missing', 'data.0.count', 'data.0.ok', 'data.0.gone', 'data.0.tags'],
    ]);

    $shows = cardOf($this)['lines'][0]['shows'];

    expect($shows[0])->toBe(['path' => 'data.0.status', 'value' => 'shipped', 'isUnknown' => false])
        ->and($shows[1]['value'])->toBe(str_repeat('x', 120))
        ->and($shows[2])->toBe(['path' => 'data.0.missing', 'value' => null, 'isUnknown' => false])
        ->and(array_column(array_slice($shows, 3), 'value'))->toBe(['3', 'false', 'null', '["a/b"]']);
});

it('says a value is unknown when the body was cut or is not JSON', function (array $body): void {
    yakSend($this, 'Lists orders', [...$body, 'shown_paths' => ['data']]);

    expect(cardOf($this)['lines'][0]['shows'])->toBe([['path' => 'data', 'value' => null, 'isUnknown' => true]]);
})->with([
    'not JSON' => [['response_body' => 'plain', 'content_type' => 'text/plain']],
    'cut' => [['response_body' => '{"data":1}', 'is_body_cut' => true]],
]);

it('says when a line was sent before the last code change', function (?string $threadFingerprint, bool $isStale): void {
    yakSend($this, 'Lists orders');
    $this->thread->update(['code_fingerprint' => $threadFingerprint]);

    expect(cardOf($this))->toMatchArray(['fingerprint' => $threadFingerprint, 'isStale' => $isStale]);
})->with([
    'the code changed' => ['after', true],
    'the code is the same' => ['before', false],
    'the code is unknown' => [null, false],
]);

it('publishes the card when a kept send of Claude ends, and not for a send of a person', function (): void {
    $person = apiRow($this->thread, ApiResponseState::Sending);
    app(ApiRequests::class)->conclude($person, ApiResponseState::Sending, ApiResponseState::Answered, ['status' => 200]);

    expect(storedCards($this))->toBe([]);

    $yak = yakSend($this, 'Lists orders', ['state' => ApiResponseState::Sending, 'status' => null]);
    app(ApiRequests::class)->conclude($yak, ApiResponseState::Sending, ApiResponseState::Answered, ['status' => 200]);

    expect(storedCards($this))->toHaveCount(1);
});

it('publishes the card when waiting sends fail, and marks a later redraw', function (): void {
    yakSend($this, 'Lists orders', ['state' => ApiResponseState::Waiting, 'status' => null]);

    app(ApiRequests::class)->failWaiting($this->thread, 'The app did not start, so the request was not sent.');
    app(ApiRequestCards::class)->republishLatest($this->thread->fresh());
    [$redraw, $first] = storedCards($this);

    expect($first['lines'][0]['state'])->toBe('failed')
        ->and($first)->not->toHaveKey('isRedraw')
        ->and($redraw['isRedraw'])->toBeTrue();
});
