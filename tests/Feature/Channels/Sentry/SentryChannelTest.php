<?php

use App\Channels\Sentry\HealthCheck;
use App\Channels\Sentry\InputDriver;
use App\Channels\Sentry\SentryChannel;
use Illuminate\Routing\Router;

require_once __DIR__ . '/helpers.php';

beforeEach(fn () => configureSentryAlerts());

it('is an input channel with a health check and a webhook route', function () {
    $channel = new SentryChannel;
    $router = new Router(app('events'), app());
    $channel->registerRoutes($router);
    $route = $router->getRoutes()->getRoutes()[0];

    expect($channel->name())->toBe('sentry')
        ->and($channel->requiredConfig())->toBe(['auth_token', 'webhook_secret', 'org_slug'])
        ->and($channel->enabled())->toBeTrue()
        ->and($channel->inputDriver())->toBeInstanceOf(InputDriver::class)
        ->and($channel->notificationDriver())->toBeNull()
        ->and($channel->ciDriver())->toBeNull()
        ->and($channel->ciBuildScanner())->toBeNull()
        ->and($channel->healthChecks())->toHaveCount(1)
        ->and($channel->healthChecks()[0])->toBeInstanceOf(HealthCheck::class)
        ->and([$route->methods()[0], $route->uri(), $route->getName()])->toBe(['POST', 'sentry', 'webhooks.sentry']);
});

// Without a webhook secret anyone could sign a payload, so the channel must stay off and get no route.
it('stays off while a credential is missing', function (string $key) {
    config()->set("yak.channels.sentry.{$key}", '');

    expect((new SentryChannel)->enabled())->toBeFalse();
})->with(['auth_token', 'webhook_secret', 'org_slug']);
