<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;
use Laravel\Ai\Responses\Data\TextUsage;

class AiPricing
{
    /**
     * Compute USD cost for the given usage against the configured rates.
     * Returns 0.0 (and logs) when the model is unknown.
     */
    public static function cost(string $provider, string $model, TextUsage $usage): float
    {
        // Cache and reasoning tokens are subsets of the input and output totals
        // (null when the provider does not report them). Subtract them so the
        // plain rates do not double-charge.
        $cacheReadTokens = $usage->cacheReadInputTokens ?? 0;
        $cacheWriteTokens = $usage->cacheWriteInputTokens ?? 0;
        $reasoningTokens = $usage->reasoningTokens ?? 0;
        $plainInputTokens = max(0, $usage->inputTokens - $cacheReadTokens - $cacheWriteTokens);

        return self::costForTokens(
            $provider,
            $model,
            inputTokens: $plainInputTokens,
            outputTokens: max(0, $usage->outputTokens - $reasoningTokens),
            cacheWriteTokens: $cacheWriteTokens,
            cacheReadTokens: $cacheReadTokens,
            reasoningTokens: $reasoningTokens,
        );
    }

    /**
     * Cost for raw token counts, where `inputTokens` already excludes
     * cached input (the shape the Claude Code stream reports). Used to
     * price a run whose `result` event never arrived.
     */
    public static function costForTokens(
        string $provider,
        string $model,
        int $inputTokens,
        int $outputTokens,
        int $cacheWriteTokens = 0,
        int $cacheReadTokens = 0,
        int $reasoningTokens = 0,
    ): float {
        /** @var array<string, float>|null $rates */
        $rates = config("ai-pricing.providers.{$provider}.{$model}");

        if (! is_array($rates)) {
            Log::channel('yak')->warning('AiPricing: unknown model, cost recorded as 0', [
                'provider' => $provider,
                'model' => $model,
            ]);

            return 0.0;
        }

        $million = 1_000_000;

        $cost = ($inputTokens / $million) * (float) ($rates['input'] ?? 0)
            + ($outputTokens / $million) * (float) ($rates['output'] ?? 0)
            + ($cacheWriteTokens / $million) * (float) ($rates['cache_write'] ?? 0)
            + ($cacheReadTokens / $million) * (float) ($rates['cache_read'] ?? 0)
            + ($reasoningTokens / $million) * (float) ($rates['output'] ?? 0);

        return round($cost, 6);
    }
}
