<?php

use App\Enums\ApiRequestSender;
use App\Enums\ApiResponseState;
use App\Enums\TurnState;
use App\Models\TaskRun;
use App\Models\ThreadApiRequest;
use App\Models\ThreadApiResponse;
use App\Services\Threads\Api\ApiRequestCards;
use App\Services\Threads\Api\ApiRequests;
use App\Services\Threads\Api\ApiResponseComparison;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/../../../Support/ThreadPreviewHelpers.php';
require_once __DIR__ . '/../../../Support/ApiRequestHelpers.php';

beforeEach(function (): void {
    $this->thread = apiThread();
    $this->run = TaskRun::factory()->create(['thread_id' => $this->thread->id, 'turn_state' => TurnState::Running, 'started_at' => now(), 'finished_at' => null]);
});

function yakSend(object $test, string $name, int $expected, int $status, array $attributes = []): ThreadApiResponse
{
    $request = ThreadApiRequest::query()->where('thread_id', $test->thread->id)->where('name', $name)->first()
        ?? ThreadApiRequest::factory()->byYak()->create(['thread_id' => $test->thread->id, 'name' => $name]);

    return ThreadApiResponse::factory()->create([
        'thread_api_request_id' => $request->id,
        'sent_by' => ApiRequestSender::Yak,
        'task_run_id' => $test->run->id,
        'path' => '/v1/orders',
        'expected_status' => $expected,
        'status' => $status,
        'code_fingerprint' => 'before',
        ...$attributes,
    ]);
}

function cardOf(object $test): ?array
{
    app(ApiRequestCards::class)->publish($test->thread->fresh(), $test->run->id);
    $payload = DB::table('thread_events')->where('thread_id', $test->thread->id)->where('type', 'api_requests.card')->orderByDesc('sequence')->value('payload');

    return $payload === null ? null : json_decode($payload, true);
}

it('gives one card with a line per kept request of the turn', function (): void {
    yakSend($this, 'Lists orders', 200, 200);
    yakSend($this, 'Finds one order', 200, 200);
    yakSend($this, 'Rejects a bad id', 422, 422);

    $card = cardOf($this);

    expect($card['turnId'])->toBe($this->run->id)
        ->and($card['lines'])->toHaveCount(3)
        ->and(array_column($card['lines'], 'name'))->toBe(['Lists orders', 'Finds one order', 'Rejects a bad id'])
        ->and($card['lines'][2])->toMatchArray(['method' => 'GET', 'path' => '/v1/orders', 'expectedStatus' => 422, 'status' => 422, 'state' => 'answered', 'comparison' => null, 'earlierResponseId' => null]);
});

it('carries the app of each request on its line', function (): void {
    $send = yakSend($this, 'Lists orders', 200, 200);
    $send->request->update(['app' => 'storefront']);

    expect(cardOf($this)['lines'][0]['app'])->toBe('storefront');
});

it('leaves hidden requests off the card', function (): void {
    yakSend($this, 'Lists orders', 200, 200);
    $hidden = yakSend($this, 'Explores', 200, 200);
    $hidden->request->update(['is_kept' => false]);

    expect(cardOf($this)['lines'])->toHaveCount(1);
});

it('replaces a line when the same name is sent again in the turn', function (): void {
    yakSend($this, 'Lists orders', 200, 500);
    $second = yakSend($this, 'Lists orders', 200, 200);

    $lines = cardOf($this)['lines'];

    expect($lines)->toHaveCount(1)
        ->and($lines[0]['status'])->toBe(200)
        ->and($lines[0]['responseId'])->toBe($second->public_id);
});

it('says nothing when there is no kept response in the turn', function (): void {
    expect(cardOf($this))->toBeNull();
});

it('compares with the last response that has another code fingerprint', function (): void {
    yakSend($this, 'Lists orders', 200, 200, ['response_body' => '{"a":1,"b":2}']);
    $before = yakSend($this, 'Lists orders', 200, 200, ['response_body' => '{"a":1,"b":2}', 'code_fingerprint' => 'before']);
    $after = yakSend($this, 'Lists orders', 200, 200, ['response_body' => '{"b":2,"a":1}', 'code_fingerprint' => 'after']);
    $this->thread->update(['code_fingerprint' => 'after']);

    $line = cardOf($this)['lines'][0];

    expect($line['responseId'])->toBe($after->public_id)
        ->and($line['earlierResponseId'])->toBe($before->public_id)
        ->and($line['comparison'])->toBe('same');
});

it('says the response changed when the status or the body differs', function (): void {
    yakSend($this, 'Lists orders', 200, 500, ['response_body' => '{"a":1}', 'code_fingerprint' => 'before']);
    yakSend($this, 'Lists orders', 200, 200, ['response_body' => '{"a":1}', 'code_fingerprint' => 'after']);

    expect(cardOf($this)['lines'][0]['comparison'])->toBe('changed');
});

it('makes no statement without another fingerprint, with a null one, or with a cut or binary body', function (array $earlier, array $later): void {
    yakSend($this, 'Lists orders', 200, 200, $earlier);
    yakSend($this, 'Lists orders', 200, 200, $later);

    $line = cardOf($this)['lines'][0];

    expect($line['comparison'])->toBeNull()->and($line['earlierResponseId'])->toBeNull();
})->with([
    'same fingerprint' => [['code_fingerprint' => 'one'], ['code_fingerprint' => 'one']],
    'null fingerprint earlier' => [['code_fingerprint' => null], ['code_fingerprint' => 'two']],
    'null fingerprint later' => [['code_fingerprint' => 'one'], ['code_fingerprint' => null]],
    'cut body' => [['code_fingerprint' => 'one', 'is_body_cut' => true], ['code_fingerprint' => 'two']],
    'binary body' => [['code_fingerprint' => 'one', 'response_body' => null], ['code_fingerprint' => 'two']],
]);

it('makes no statement for a response that is the only one', function (): void {
    yakSend($this, 'Lists orders', 200, 200);

    expect(cardOf($this)['lines'][0]['comparison'])->toBeNull();
});

it('decides sameness as the page does', function (array $case): void {
    $response = fn (array $side): ThreadApiResponse => new ThreadApiResponse(['response_body' => $side['body'], 'content_type' => $side['type'], 'status' => $side['status'], 'body_bytes' => strlen($side['body'])]);

    expect(app(ApiResponseComparison::class)->isSame($response($case['first']), $response($case['second'])))->toBe($case['isSame']);
})->with(fn (): array => array_column(array_map(fn (array $case): array => ['name' => $case['name'], 'case' => [$case]], json_decode(file_get_contents(__DIR__ . '/../../../Fixtures/api-response-comparisons.json'), true)), 'case', 'name'));

it('shows the stored values of the named paths, cut at 120 characters, and says when a path is missing', function (): void {
    yakSend($this, 'Lists orders', 200, 200, [
        'response_body' => json_encode(['data' => [['status' => 'shipped', 'note' => str_repeat('x', 300), 'count' => 3, 'ok' => true]]]),
        'shown_paths' => ['data.0.status', 'data.0.note', 'data.0.missing', 'data.0.count'],
    ]);

    $shows = cardOf($this)['lines'][0]['shows'];

    expect($shows[0])->toBe(['path' => 'data.0.status', 'value' => 'shipped', 'isUnknown' => false])
        ->and(mb_strlen($shows[1]['value']))->toBe(120)
        ->and($shows[2])->toBe(['path' => 'data.0.missing', 'value' => null, 'isUnknown' => false])
        ->and($shows[3]['value'])->toBe('3');
});

it('shows no values when the body is cut or not JSON', function (): void {
    yakSend($this, 'Lists orders', 200, 200, ['response_body' => 'plain', 'content_type' => 'text/plain', 'shown_paths' => ['data.0.status']]);

    $show = cardOf($this)['lines'][0]['shows'][0];

    expect($show['value'])->toBeNull()->and($show['isUnknown'])->toBeTrue();
});

it('carries the thread fingerprint and says when a line was sent before the last code change', function (): void {
    yakSend($this, 'Lists orders', 200, 200, ['code_fingerprint' => 'before']);
    $this->thread->update(['code_fingerprint' => 'after']);

    $card = cardOf($this);

    expect($card['fingerprint'])->toBe('after')->and($card['isStale'])->toBeTrue();

    $this->thread->update(['code_fingerprint' => null]);

    expect(cardOf($this)['isStale'])->toBeFalse();
});

it('publishes the card when a kept send of Yak ends', function (): void {
    $response = ThreadApiResponse::factory()->inState(ApiResponseState::Sending)->create([
        'thread_api_request_id' => ThreadApiRequest::factory()->byYak()->create(['thread_id' => $this->thread->id])->id,
        'sent_by' => ApiRequestSender::Yak,
        'task_run_id' => $this->run->id,
        'expected_status' => 200,
    ]);

    app(ApiRequests::class)->conclude($response, ApiResponseState::Sending, ApiResponseState::Answered, ['status' => 200]);

    expect(DB::table('thread_events')->where('thread_id', $this->thread->id)->where('type', 'api_requests.card')->count())->toBe(1);
});

it('does not publish a card for a send of a person', function (): void {
    $response = apiRow($this->thread, ApiResponseState::Sending);

    app(ApiRequests::class)->conclude($response, ApiResponseState::Sending, ApiResponseState::Answered, ['status' => 200]);

    expect(DB::table('thread_events')->where('thread_id', $this->thread->id)->where('type', 'api_requests.card')->count())->toBe(0);
});

it('orders the lines by the first send of each request in the turn', function (): void {
    ThreadApiRequest::factory()->byYak()->create(['thread_id' => $this->thread->id, 'name' => 'Created first']);
    ThreadApiRequest::factory()->byYak()->create(['thread_id' => $this->thread->id, 'name' => 'Created second']);

    yakSend($this, 'Created second', 200, 200);
    yakSend($this, 'Created first', 200, 200);
    yakSend($this, 'Created second', 200, 200);

    expect(array_column(cardOf($this)['lines'], 'name'))->toBe(['Created second', 'Created first']);
});

it('publishes the card of each turn when waiting sends end, and marks a redraw', function (): void {
    $row = yakSend($this, 'Lists orders', 200, 0, ['state' => ApiResponseState::Waiting, 'status' => null]);

    app(ApiRequests::class)->failWaiting($this->thread, 'The app did not start, so the request was not sent.');

    $card = DB::table('thread_events')->where('thread_id', $this->thread->id)->where('type', 'api_requests.card')->orderByDesc('sequence')->first();
    expect($card)->not->toBeNull()
        ->and(json_decode($card->payload, true)['lines'][0]['state'])->toBe('failed')
        ->and(json_decode($card->payload, true))->not->toHaveKey('isRedraw');

    app(ApiRequestCards::class)->republishLatest($this->thread->fresh());

    $redraw = DB::table('thread_events')->where('thread_id', $this->thread->id)->where('type', 'api_requests.card')->orderByDesc('sequence')->first();
    expect(json_decode($redraw->payload, true)['isRedraw'])->toBeTrue();
});
