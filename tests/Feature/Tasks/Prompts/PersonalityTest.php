<?php

use App\Ai\Agents\PersonalityAgent;
use App\Enums\NotificationType;
use App\Services\YakPersonality;
use Laravel\Ai\Ai;

beforeEach(fn () => config()->set('ai.providers.anthropic.key', 'test-api-key'));

it('writes the message with the personality agent, with the context in the prompt', function () {
    Ai::fakeAgent(PersonalityAgent::class, ["  Looking into the login timeout. 🐃\n", 'Second message']);

    expect(YakPersonality::generate(NotificationType::Progress, 'Working in acme/api now.'))->toBe('Looking into the login timeout. 🐃')
        ->and(YakPersonality::generateWithTimeout(NotificationType::Acknowledgment, 'Quick ack', timeoutSeconds: 2))->toBe('Second message');

    PersonalityAgent::assertPrompted(fn ($prompt) => str_contains((string) $prompt->prompt, 'Working in acme/api now.'));
});

it('falls back to the template when the agent cannot answer', function (Closure $arrange) {
    $arrange();

    expect(YakPersonality::generate(NotificationType::Retry, 'CI failed'))->toBe('Retrying, CI failed 🔄')
        ->and(YakPersonality::generateWithTimeout(NotificationType::Acknowledgment, 'Quick ack', timeoutSeconds: 2))->toBe('On it — Quick ack 🐃');
})->with([
    'no API key' => [fn () => config()->set('ai.providers.anthropic.key', '')],
    'the agent throws' => [fn () => Ai::fakeAgent(PersonalityAgent::class, fn () => throw new RuntimeException('Connection timeout'))],
    'empty text' => [fn () => Ai::fakeAgent(PersonalityAgent::class, ['', ''])],
]);
