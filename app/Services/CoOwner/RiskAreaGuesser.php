<?php

namespace App\Services\CoOwner;

use App\Ai\Agents\RiskAreaGuessAgent;
use Illuminate\Support\Facades\Log;
use Laravel\Ai\Responses\StructuredAgentResponse;

/**
 * Uses Haiku (via Laravel AI) to guess which concerns a request
 * will touch, so a co-owner can be warned before any code is written.
 */
class RiskAreaGuesser
{
    public const LIKELIHOOD_THRESHOLD = 60;

    private const MAX_REQUEST_LENGTH = 4000;

    /**
     * Return the names of the concerns the request probably touches, in
     * file order. Empty on any failure or when no API key is configured.
     *
     * @param  list<array{name: string, risk: string, rationale: string}>  $areas
     * @return list<string>
     */
    public function guess(string $request, array $areas): array
    {
        if (trim($request) === '' || (string) config('ai.providers.anthropic.key') === '' || $areas === []) {
            return [];
        }

        $areaList = implode("\n", array_map(
            fn (array $area): string => "- {$area['name']} ({$area['risk']}): {$area['rationale']}",
            $areas,
        ));
        $safeRequest = str_ireplace('</request>', '< /request>', mb_substr($request, 0, self::MAX_REQUEST_LENGTH));

        $prompt = "Areas:\n{$areaList}\n\n<request>\n{$safeRequest}\n</request>";

        try {
            /** @var StructuredAgentResponse $response */
            $response = RiskAreaGuessAgent::make()->prompt($prompt);

            $guessed = collect(is_array($response->structured['areas'] ?? null) ? $response->structured['areas'] : [])
                ->filter(fn (mixed $entry): bool => is_array($entry)
                    && is_string($entry['name'] ?? null)
                    && is_numeric($entry['likelihood'] ?? null)
                    && (int) $entry['likelihood'] >= self::LIKELIHOOD_THRESHOLD)
                ->pluck('name')
                ->all();

            return array_values(array_unique(array_filter(
                array_column($areas, 'name'),
                fn (string $name): bool => in_array($name, $guessed, true),
            )));
        } catch (\Throwable $exception) {
            Log::warning('RiskAreaGuesser: guess failed', ['error' => $exception->getMessage()]);

            return [];
        }
    }
}
