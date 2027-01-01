<?php

use App\Agents\BrokerAgentRunner;
use App\Channels\Linear\LinearIssueClient;
use App\Contracts\AgentRunner;
use App\Providers\AppServiceProvider;
use App\Services\IncusSandboxManager;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\VideoRenderer;
use Cbox\Telemetry\Instrumentation\LaravelAiInstrumentation;
use Database\Seeders\Redesign\DemoLinearIssueClient;
use Illuminate\Support\Facades\Redis;
use Laravel\Ai\Ai;

/**
 * Guard against BindingResolutionException at runtime for services with
 * primitive constructor params that Laravel's container cannot auto-resolve.
 *
 * If AppServiceProvider forgets to bind one, every other test that mocks
 * it via `$this->mock(...)` still passes — the mock short-circuits the
 * container. Only a direct `app(...)` call exercises the real binding.
 */
it('resolves a service through the container', function (string $abstract, string $concrete) {
    expect(app($abstract))->toBeInstanceOf($concrete);
})->with([
    'video renderer' => [VideoRenderer::class, VideoRenderer::class],
    'agent runner' => [AgentRunner::class, BrokerAgentRunner::class],
    'sandbox manager' => [IncusSandboxManager::class, IncusSandboxManager::class],
]);

it('reads the broker channels of every configured sandbox server', function () {
    config(['yak.sandbox.servers' => 'runner-1']);
    $client = Mockery::mock();
    $client->shouldReceive('sMembers')->with('broker:channels')->andReturn(['threads:1']);
    $client->shouldReceive('sMembers')->with('broker:channels@runner-1')->andReturn(['threads:2']);
    Redis::shouldReceive('connection')->with('threads-commands')->andReturn(Mockery::mock(['client' => $client]));
    // The test suite puts a fake in place of the binding.
    (new AppServiceProvider(app()))->register();

    expect(app(BrokerStreams::class)->channels('threads:'))->toBe(['threads:1', 'threads:2@runner-1']);
});

it('names the laravel/ai provider in the telemetry AI instrumentation without a TypeError', function () {
    $provider = Ai::textProvider('anthropic');
    $instrumentation = new LaravelAiInstrumentation(app());

    $providerName = new ReflectionMethod($instrumentation, 'providerName');

    expect($providerName->invoke($instrumentation, $provider))->toBe('anthropic');
});

it('uses the sample Linear tickets only in a local app that asks for them', function (string $environment, bool $isDemo, string $client) {
    $this->app->detectEnvironment(fn (): string => $environment);
    config(['yak.channels.linear.demo' => $isDemo]);

    (new AppServiceProvider(app()))->register();

    expect(get_class(app(LinearIssueClient::class)))->toBe($client);
})->with([
    'a preview' => ['local', true, DemoLinearIssueClient::class],
    'a local app' => ['local', false, LinearIssueClient::class],
    'production with the setting' => ['production', true, LinearIssueClient::class],
]);
