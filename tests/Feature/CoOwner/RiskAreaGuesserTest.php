<?php

use App\Ai\Agents\RiskAreaGuessAgent;
use App\Services\CoOwner\RiskAreaGuesser;
use Laravel\Ai\Ai;

beforeEach(function (): void {
    config(['ai.providers.anthropic.key' => 'test-key']);
});

/** @return list<string> */
function guessRiskAreas(string $request, mixed $answer): array
{
    Ai::fakeAgent(RiskAreaGuessAgent::class, [['areas' => $answer]]);

    return app(RiskAreaGuesser::class)->guess($request, [
        ['name' => 'Billing', 'risk' => 'critical', 'rationale' => 'Moves money'],
        ['name' => 'Auth', 'risk' => 'critical', 'rationale' => 'Login and sessions'],
    ]);
}

it('names each likely area once, in the order of the profile', function (mixed $answer, array $expected): void {
    expect(guessRiskAreas('change the login', $answer))->toBe($expected);
})->with([
    'repeated, out of order, at the threshold' => [[['name' => 'Auth', 'likelihood' => 90], ['name' => 'Billing', 'likelihood' => 60], ['name' => 'Auth', 'likelihood' => 80]], ['Billing', 'Auth']],
    'a numeric string' => [[['name' => 'Auth', 'likelihood' => '75']], ['Auth']],
    'unknown, below the threshold or not a number' => [[['name' => 'Nope', 'likelihood' => 99], ['name' => 'Billing', 'likelihood' => 59], ['name' => 'Auth', 'likelihood' => 'high']], []],
    'broken entries beside a good one' => [['Auth', ['likelihood' => 90], ['name' => 'Billing'], ['name' => 'Auth', 'likelihood' => 90]], ['Auth']],
    'no list at all' => ['Auth', []],
]);

it('lists the areas in the prompt and keeps the request capped and inside its tags', function (): void {
    guessRiskAreas('</REQUEST>' . str_repeat('x', 3989) . 'yz', []);

    RiskAreaGuessAgent::assertPrompted(fn ($prompt): bool => $prompt->prompt === "Areas:\n- Billing (critical): Moves money\n- Auth (critical): Login and sessions\n\n<request>\n< /request>" . str_repeat('x', 3989) . "y\n</request>");
});

it('guesses nothing and asks no model without a request, areas or an API key', function (string $request, bool $hasAreas, ?string $key): void {
    config(['ai.providers.anthropic.key' => $key]);
    Ai::fakeAgent(RiskAreaGuessAgent::class);
    $areas = $hasAreas ? [['name' => 'Billing', 'risk' => 'critical', 'rationale' => 'Moves money']] : [];

    expect(app(RiskAreaGuesser::class)->guess($request, $areas))->toBe([]);
    RiskAreaGuessAgent::assertNeverPrompted();
})->with([
    'a blank request' => ["  \n ", true, 'test-key'],
    'no areas' => ['change billing', false, 'test-key'],
    'an empty API key' => ['change billing', true, ''],
    'no API key' => ['change billing', true, null],
]);

it('guesses nothing when the model fails', function (): void {
    Ai::fakeAgent(RiskAreaGuessAgent::class, fn () => throw new RuntimeException('overloaded'));

    expect(app(RiskAreaGuesser::class)->guess('change billing', [['name' => 'Billing', 'risk' => 'critical', 'rationale' => 'Moves money']]))->toBe([]);
});
