<?php

use App\DataTransferObjects\RunStats;

it('counts tool calls, errors and time per tool', function () {
    $stats = new RunStats;
    $stats->toolStarted('Bash');
    $stats->toolStarted('Bash');
    $stats->toolStarted('mcp__linear__get_issue');
    $stats->toolFinished('Bash', true, 1200);
    $stats->toolFinished('Bash', false, null);
    $stats->toolFinished('mcp__linear__get_issue', false, 400);
    $stats->toolFinished('Unstarted', false, 5);

    expect([$stats->toolCalls, $stats->toolErrors, $stats->toolMs, $stats->mcpCalls])->toBe([3, 1, 1605, 1])
        ->and($stats->tools)->toBe([
            'Bash' => ['calls' => 2, 'errors' => 1, 'ms' => 1200],
            'mcp__linear__get_issue' => ['calls' => 1, 'errors' => 0, 'ms' => 400],
            'Unstarted' => ['calls' => 0, 'errors' => 0, 'ms' => 5],
        ]);
});

it('sums the tokens of each model once for each message', function () {
    $usage = ['input_tokens' => 100, 'output_tokens' => 50, 'cache_read_input_tokens' => 1000, 'cache_creation_input_tokens' => 10];
    $stats = new RunStats;
    $stats->assistantMessage('m1', 'opus', $usage);
    $stats->assistantMessage('m1', 'opus', $usage);
    $stats->assistantMessage('m2', 'haiku', ['input_tokens' => 5, 'output_tokens' => 5]);
    $stats->assistantMessage(null, 'haiku', ['input_tokens' => 1]);
    $stats->assistantMessage(null, 'haiku', ['input_tokens' => 1]);
    $stats->assistantMessage('m3', '', $usage);
    $stats->assistantMessage('m4', null, $usage);
    $stats->assistantMessage('m5', 'sonnet', []);

    expect($stats->assistantMessages)->toBe(7)
        ->and($stats->usageByModel)->toBe([
            'opus' => ['input' => 100, 'output' => 50, 'cache_read' => 1000, 'cache_creation' => 10],
            'haiku' => ['input' => 7, 'output' => 5, 'cache_read' => 0, 'cache_creation' => 0],
        ])
        ->and($stats->usageTotals())->toBe(['input_tokens' => 107, 'output_tokens' => 55, 'cache_read_input_tokens' => 1000, 'cache_creation_input_tokens' => 10]);
});

it('has zero of each kind of token before any message', function () {
    expect((new RunStats)->usageTotals())->toBe(['input_tokens' => 0, 'output_tokens' => 0, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 0]);
});

it('counts the retries of the API by kind of error', function () {
    $stats = new RunStats;
    foreach (['rate_limit', 'overloaded', 'rate_limit'] as $error) {
        $stats->apiRetry($error);
    }

    expect($stats->apiRetries)->toBe(3)->and($stats->apiRetryBreakdown)->toBe(['rate_limit' => 2, 'overloaded' => 1]);
});
