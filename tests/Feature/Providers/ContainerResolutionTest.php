<?php

use App\Agents\BrokerAgentRunner;
use App\Contracts\AgentRunner;
use App\Services\IncusSandboxManager;
use App\Services\VideoRenderer;
use Cbox\Telemetry\Instrumentation\LaravelAiInstrumentation;
use Laravel\Ai\Ai;

/**
 * Guard against BindingResolutionException at runtime for services with
 * primitive constructor params that Laravel's container cannot auto-resolve.
 *
 * If AppServiceProvider forgets to bind one, every other test that mocks
 * it via `$this->mock(...)` still passes — the mock short-circuits the
 * container. Only a direct `app(...)` call exercises the real binding.
 */
it('can resolve VideoRenderer through the container', function () {
    expect(app(VideoRenderer::class))->toBeInstanceOf(VideoRenderer::class);
});

it('can resolve AgentRunner through the container', function () {
    expect(app(AgentRunner::class))->toBeInstanceOf(BrokerAgentRunner::class);
});

it('can resolve IncusSandboxManager through the container', function () {
    expect(app(IncusSandboxManager::class))->toBeInstanceOf(IncusSandboxManager::class);
});

it('names the laravel/ai provider in the telemetry AI instrumentation without a TypeError', function () {
    $provider = Ai::textProvider('anthropic');
    $instrumentation = new LaravelAiInstrumentation(app());

    $providerName = new ReflectionMethod($instrumentation, 'providerName');

    expect($providerName->invoke($instrumentation, $provider))->toBe('anthropic');
});
