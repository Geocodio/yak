<?php

use App\Services\AiPricing;
use Illuminate\Support\Facades\Log;
use Laravel\Ai\Responses\Data\TextUsage;

// claude-haiku-4-5 per million: input $1, output $5, cache write $1.25, cache read $0.10.
test('prices each kind of token at its own rate', function (string $model, TextUsage $usage, float $cost) {
    expect(AiPricing::cost('anthropic', $model, $usage))->toBe($cost);
})->with([
    'cached input is charged at the cache rates only' => ['claude-haiku-4-5-20251001', new TextUsage(inputTokens: 1_000_000, outputTokens: 500_000, cacheWriteInputTokens: 100_000, cacheReadInputTokens: 200_000), 3.345],
    'reasoning tokens count once, at the output rate' => ['claude-haiku-4-5-20251001', new TextUsage(inputTokens: 0, outputTokens: 1_000_000, reasoningTokens: 1_000_000), 5.0],
    'no usage' => ['claude-haiku-4-5-20251001', new TextUsage, 0.0],
    'unknown model' => ['claude-unknown-model', new TextUsage(inputTokens: 1000, outputTokens: 500), 0.0],
]);

test('warns about a model without rates', function () {
    Log::shouldReceive('channel')->with('yak')->once()->andReturnSelf();
    Log::shouldReceive('warning')->once()->with('AiPricing: unknown model, cost recorded as 0', ['provider' => 'anthropic', 'model' => 'claude-unknown-model']);

    AiPricing::costForTokens('anthropic', 'claude-unknown-model', 1000, 500);
});
