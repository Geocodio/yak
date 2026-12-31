<?php

use App\Services\ClaudeAuthDetector;
use Illuminate\Process\FakeProcessResult;

function claudeRunResult(string $errorOutput, int $exitCode = 1, string $output = ''): FakeProcessResult
{
    return new FakeProcessResult(exitCode: $exitCode, output: $output, errorOutput: $errorOutput);
}

it('reads a failed run with auth wording as an auth error', function (string $errorOutput) {
    expect(ClaudeAuthDetector::isAuthError(claudeRunResult($errorOutput)))->toBeTrue();
})->with([
    'Error: Not authenticated. Please run `claude login` to authenticate.',
    'Authentication required',
    'authentication_error: bad key',
    'Error: token expired',
    'Your token has expired',
    'invalid_api_key',
    'Invalid API key',
    'invalid_grant',
    'Please run `claude login`',
    "Please run 'claude login'",
    'Please run the /login command',
    'Error: subscription expired, please renew',
    'Unauthorized access',
    'Missing auth token',
    'Login required',
    'You are not logged in',
    'Error: session expired',
    'Error: http 401',
    'Error: status 401 from API',
    'Error: oauth token invalid',
    'Error: oauth error during refresh',
]);

it('reads the standard output of a failed run too', function () {
    expect(ClaudeAuthDetector::isAuthError(claudeRunResult('', output: 'Not logged in')))->toBeTrue();
});

it('does not read other output as an auth error', function (string $errorOutput, int $exitCode, string $output) {
    expect(ClaudeAuthDetector::isAuthError(claudeRunResult($errorOutput, $exitCode, $output)))->toBeFalse();
})->with([
    'a successful run that talks about auth' => ['', 0, 'Not authenticated'],
    'a rate limit' => ['Error: Rate limit exceeded', 1, ''],
    'the lock file of the OAuth refresh' => ['Failed to acquire lock: /home/yak/.claude/.oauth_refresh.lock is held', 1, ''],
    '401 inside ids and numbers' => ['', 1, '{"session_id":"4014abcd-0140-4a10-9401-abcdef123456","duration_ms":214012,"total_cost_usd":0.0401,"result":"the unauthenticated-request case passed"}'],
    'please run something else' => ['Please run the tests again', 1, ''],
]);

it('says what the CLI printed and how to sign in again', function (string $errorOutput, string $output, string $printed) {
    expect(ClaudeAuthDetector::formatErrorMessage(claudeRunResult($errorOutput, output: $output)))
        ->toBe("Claude CLI authentication error: {$printed}. Please re-authenticate with `claude login`.");
})->with([
    'the error output' => ["Not authenticated\n", 'other', 'Not authenticated'],
    'the output when there is no error output' => ['', " Token expired\n", 'Token expired'],
]);
