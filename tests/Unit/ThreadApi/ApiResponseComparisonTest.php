<?php

use App\Enums\ApiResponseState;
use App\Models\ThreadApiResponse;
use App\Services\Threads\Api\ApiResponseComparison;

it('decides sameness as the page does', function (array $first, array $second, bool $isSame): void {
    $response = fn (array $side): ThreadApiResponse => new ThreadApiResponse(['response_body' => $side['body'], 'content_type' => $side['type'], 'status' => $side['status']]);

    expect((new ApiResponseComparison)->isSame($response($first), $response($second)))->toBe($isSame);
})->with(function (): Generator {
    foreach (json_decode(file_get_contents(__DIR__ . '/../../Fixtures/api-response-comparisons.json'), true) as $case) {
        yield $case['name'] => [$case['first'], $case['second'], $case['isSame']];
    }
});

it('compares two answered responses with whole bodies and different code fingerprints only', function (array $later, array $earlier, bool $canCompare): void {
    $response = fn (array $data): ThreadApiResponse => new ThreadApiResponse(['state' => ApiResponseState::Answered, 'response_body' => '{}', 'body_bytes' => 2, 'is_body_cut' => false, ...$data]);
    $comparison = new ApiResponseComparison;

    expect($comparison->canCompare($response(['code_fingerprint' => 'two', ...$later]), $response(['code_fingerprint' => 'one', ...$earlier])))->toBe($canCompare);
})->with([
    'two fingerprints' => [[], [], true],
    'an empty body' => [[], ['response_body' => null, 'body_bytes' => 0], true],
    'the same fingerprint' => [['code_fingerprint' => 'one'], [], false],
    'no earlier fingerprint' => [[], ['code_fingerprint' => null], false],
    'no later fingerprint' => [['code_fingerprint' => null], [], false],
    'a failed response' => [[], ['state' => ApiResponseState::Failed], false],
    'a cut body' => [[], ['is_body_cut' => true], false],
    'a binary body' => [['response_body' => null], [], false],
]);
