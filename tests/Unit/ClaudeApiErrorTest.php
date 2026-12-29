<?php

use App\Services\ClaudeAccounts\ClaudeApiError;

it('reads why the API did not answer', function (array $line, ?ClaudeApiError $error) {
    expect(ClaudeApiError::fromLine($line))->toBe($error);
})->with([
    'overloaded' => [['type' => 'result', 'is_error' => true, 'api_error_status' => 529], ClaudeApiError::Overloaded],
    'no response' => [['type' => 'result', 'is_error' => true, 'api_error_status' => null, 'terminal_reason' => 'api_error'], ClaudeApiError::Unreachable],
    'a new try after a broken connection' => [['type' => 'system', 'subtype' => 'api_retry', 'error_status' => null, 'error' => 'unknown'], ClaudeApiError::Unreachable],
    "Yak's own proxy" => [['type' => 'result', 'is_error' => true, 'api_error_status' => 503, 'result' => 'API Error: 503 credential service unavailable'], ClaudeApiError::YakConnection],
    'a usage limit' => [['type' => 'result', 'is_error' => true, 'api_error_status' => 429, 'api_error' => 'usage_limit_reached', 'terminal_reason' => 'api_error'], null],
    'a rejected account' => [['type' => 'result', 'is_error' => true, 'api_error_status' => 401, 'terminal_reason' => 'api_error'], null],
    'a refused request' => [['type' => 'result', 'is_error' => true, 'api_error_status' => 400, 'terminal_reason' => 'api_error'], null],
    'another kind of error' => [['type' => 'result', 'is_error' => true, 'terminal_reason' => 'max_turns'], null],
    'a normal answer' => [['type' => 'result', 'is_error' => false, 'result' => 'credential service unavailable'], null],
]);

it('keeps the raw words only of an error that nothing else in the thread explains', function (array $line, bool $isTold) {
    expect(ClaudeApiError::isToldByYak($line))->toBe($isTold);
})->with([
    'refused placeholder' => [['type' => 'assistant', 'is_api_error_message' => true, 'api_error_status' => 403], true],
    'overloaded' => [['type' => 'assistant', 'is_api_error_message' => true, 'api_error_status' => 529], true],
    'usage limit' => [['type' => 'assistant', 'is_api_error_message' => true, 'api_error_status' => 429, 'api_error' => 'usage_limit_reached'], false],
    'refused request' => [['type' => 'assistant', 'is_api_error_message' => true, 'api_error_status' => 400, 'error' => 'invalid_request'], false],
    'a reply about errors' => [['type' => 'assistant', 'message' => ['content' => [['type' => 'text', 'text' => 'API Error: 529']]]], false],
]);

it('names Claude as the reason a run stopped', function () {
    $stop = ClaudeApiError::stopFor(['type' => 'result', 'is_error' => true, 'api_error_status' => 529], 'API Error: 529 Overloaded');

    expect($stop?->summary)->toBe("Claude's API was overloaded and did not answer, so Yak stopped before finishing. The problem is at Anthropic, not in your repository.")
        ->and($stop?->detail)->toBe('API Error: 529 Overloaded')
        ->and(ClaudeApiError::stopFor(['type' => 'result', 'is_error' => true, 'api_error_status' => 400], '')?->summary)->toBe("Claude's API refused the request (error 400), so Yak stopped before finishing.")
        ->and(ClaudeApiError::stopFor(['type' => 'result', 'is_error' => true, 'api_error_status' => 401], ''))->toBeNull()
        ->and(ClaudeApiError::stopFor(['type' => 'result', 'is_error' => false], ''))->toBeNull();
});
