<?php

use App\DataTransferObjects\YakToolCall;

it('reads a tool call line and rejects lines that are not one', function (): void {
    $call = YakToolCall::fromLine(['type' => 'yak.tool_call', 'call_id' => 'c1', 'tool' => 'list_threads', 'input' => ['a' => 1]]);

    expect([$call?->callId, $call?->tool, $call?->input])->toBe(['c1', 'list_threads', ['a' => 1]])
        ->and(YakToolCall::fromLine(['type' => 'yak.tool_call', 'tool' => 'list_threads']))->toBeNull('no call id')
        ->and(YakToolCall::fromLine(['type' => 'yak.tool_call', 'call_id' => 'c1']))->toBeNull('no tool')
        ->and(YakToolCall::fromLine(['type' => 'assistant', 'call_id' => 'c1', 'tool' => 'x']))->toBeNull('other type');
});
