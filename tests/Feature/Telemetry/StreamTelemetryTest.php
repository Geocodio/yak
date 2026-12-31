<?php

use App\Agents\ClaudeCodeOutputParser;
use App\Agents\StreamEventHandler;
use App\DataTransferObjects\RunStats;
use App\Models\YakTask;

it('counts tools, tokens and retries from the lines of a stream', function () {
    $stats = new RunStats;
    $handler = new StreamEventHandler(YakTask::factory()->running()->create(), $stats);
    $usage = ['input_tokens' => 100, 'output_tokens' => 50];

    $handler->handle(['type' => 'assistant', 'message' => ['id' => 'm1', 'model' => 'claude-opus-4-6', 'usage' => $usage, 'content' => [['type' => 'tool_use', 'id' => 'tu_1', 'name' => 'Bash', 'input' => ['command' => 'ls']]]]]);
    $handler->handle(['type' => 'assistant', 'message' => ['id' => 'm1', 'model' => 'claude-opus-4-6', 'usage' => $usage, 'content' => [['type' => 'tool_use', 'id' => 'tu_2', 'name' => 'mcp__linear__get_issue', 'input' => []]]]]);
    $handler->handle(['type' => 'user', 'message' => ['content' => [
        ['type' => 'tool_result', 'tool_use_id' => 'tu_1', 'content' => 'Exit code 1', 'is_error' => true],
        ['type' => 'tool_result', 'tool_use_id' => 'tu_2', 'content' => '{}'],
    ]]]);
    $handler->handle(['type' => 'system', 'subtype' => 'api_retry', 'attempt' => 1, 'error' => 'overloaded']);
    $handler->handle(['type' => 'system', 'subtype' => 'init', 'session_id' => 's']);

    expect([$stats->toolCalls, $stats->toolErrors, $stats->mcpCalls, $stats->assistantMessages, $stats->apiRetries])->toBe([2, 1, 1, 1, 1])
        ->and($stats->tools['Bash']['errors'])->toBe(1)
        ->and($stats->usageByModel['claude-opus-4-6']['input'])->toBe(100)
        ->and($stats->apiRetryBreakdown)->toBe(['overloaded' => 1]);
});

it('keeps the tokens, API time and permission denials of a result event', function () {
    $result = ClaudeCodeOutputParser::parse((string) json_encode([
        'type' => 'result', 'subtype' => 'success', 'is_error' => false, 'result' => 'done', 'session_id' => 'sess',
        'num_turns' => 3, 'total_cost_usd' => 0.42, 'duration_ms' => 5000, 'duration_api_ms' => 3200,
        'usage' => ['input_tokens' => 12, 'output_tokens' => 34, 'cache_read_input_tokens' => 560, 'cache_creation_input_tokens' => 78],
        'modelUsage' => ['claude-opus-4-6' => ['inputTokens' => 12, 'outputTokens' => 34, 'cacheReadInputTokens' => 560, 'cacheCreationInputTokens' => 78, 'costUSD' => 0.42]],
        'permission_denials' => [['tool_name' => 'Bash'], ['tool_name' => 'Write']],
    ]));

    expect([$result->usage?->inputTokens, $result->usage?->outputTokens, $result->usage?->cacheReadTokens, $result->usage?->cacheCreationTokens, $result->usage?->apiDurationMs])->toBe([12, 34, 560, 78, 3200])
        ->and($result->usage?->modelUsage['claude-opus-4-6']['cost_usd'])->toBe(0.42)
        ->and($result->permissionDenials)->toBe(2)
        ->and($result->synthesized)->toBeFalse();
});
