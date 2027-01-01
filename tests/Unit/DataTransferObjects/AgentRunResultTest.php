<?php

use App\DataTransferObjects\AgentRunResult;

it('keeps the fields it is built with and asks for clarification only with questions', function () {
    $result = new AgentRunResult(
        sessionId: 'sess_1',
        resultSummary: 'Fixed the bug',
        costUsd: 2.5,
        numTurns: 15,
        durationMs: 120000,
        isError: false,
        rawOutput: '{"result":"Fixed the bug"}',
    );
    $asking = new AgentRunResult('sess_2', 'Need more info', 0.3, 2, 15000, false, '{}', clarificationQuestions: [sampleQuestion()]);

    expect([$result->sessionId, $result->resultSummary, $result->costUsd, $result->numTurns, $result->durationMs, $result->isError])
        ->toBe(['sess_1', 'Fixed the bug', 2.5, 15, 120000, false])
        ->and($result->needsClarification())->toBeFalse()
        ->and($asking->needsClarification())->toBeTrue()
        ->and($asking->clarificationQuestions[0]->labels())->toBe(['Option A', 'Option B']);
});

it('builds an error result with no run numbers from failure()', function () {
    $result = AgentRunResult::failure('malformed output', 'not json');

    expect([$result->isError, $result->resultSummary, $result->rawOutput, $result->sessionId, $result->costUsd, $result->numTurns, $result->durationMs])
        ->toBe([true, 'malformed output', 'not json', '', 0.0, 0, 0])
        ->and($result->needsClarification())->toBeFalse();
});

it('adds stderr to a copy and leaves it out of a failure message that has result text', function () {
    $result = AgentRunResult::failure('boom', 'raw');
    $withStderr = $result->withStderr('some warning noise');

    expect($withStderr)->not->toBe($result)
        ->and([$withStderr->stderr, $withStderr->resultSummary, $withStderr->rawOutput, $withStderr->isError])->toBe(['some warning noise', 'boom', 'raw', true])
        ->and($result->stderr)->toBe('')
        ->and($withStderr->failureMessage())->toBe('boom');
});

it('reads a stale session resume from the error text of a failed run only', function (bool $isError, string $summary, string $stderr, bool $expected) {
    $result = new AgentRunResult('', $summary, 0.0, 0, 0, $isError, '{}', errorSubtype: 'error_during_execution', stderr: $stderr);

    expect($result->isStaleSessionResume())->toBe($expected);
})->with([
    'in stderr' => [true, '', 'No conversation found with session ID: 98894ba5-8938-4237-b532-ca72c4fa97c7', true],
    'in the result text' => [true, 'No conversation found with session ID: abc', '', true],
    'another error' => [true, 'some other error', '', false],
    'a success' => [false, 'done', '', false],
    'a success that quotes the message' => [false, 'No conversation found with session ID: abc', '', false],
]);
