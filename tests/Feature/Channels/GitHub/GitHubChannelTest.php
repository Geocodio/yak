<?php

use App\Channels\GitHub\ActionsBuildScanner;
use App\Channels\GitHub\GitHubChannel;
use App\Channels\GitHub\HealthCheck;
use App\Channels\GitHub\NotificationDriver;
use App\Models\GitHubInstallationToken;
use App\Services\HealthCheck\HealthStatus;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Http;

it('is the github channel with notifications, a CI scanner, a health check and both webhook routes', function () {
    config()->set('yak.channels.github', ['app_id' => '123', 'private_key' => 'key', 'webhook_secret' => 'secret']);
    $channel = new GitHubChannel;
    $router = new Router(app('events'), app());

    $channel->registerRoutes($router);
    $router->getRoutes()->refreshNameLookups();

    expect($channel->name())->toBe('github')
        ->and($channel->requiredConfig())->toBe(['app_id', 'private_key', 'webhook_secret'])
        ->and($channel->enabled())->toBeTrue()
        ->and($channel->notificationDriver())->toBeInstanceOf(NotificationDriver::class)
        ->and($channel->ciBuildScanner())->toBeInstanceOf(ActionsBuildScanner::class)
        ->and($channel->inputDriver())->toBeNull()
        ->and($channel->ciDriver())->toBeNull()
        ->and(array_map(get_class(...), $channel->healthChecks()))->toBe([HealthCheck::class])
        ->and($router->getRoutes()->getByName('webhooks.github')->uri())->toBe('github')
        ->and($router->getRoutes()->getByName('webhooks.ci.github')->uri())->toBe('ci/github');
});

it('reports the health of the app installation', function (int $installationId, int $status, HealthStatus $health, string $detail) {
    config()->set('yak.channels.github.installation_id', $installationId);
    GitHubInstallationToken::factory()->create(['installation_id' => 42]);
    Http::fake(['api.github.com/installation/repositories*' => Http::response(['total_count' => 7], $status)]);

    $result = app(HealthCheck::class)->run();

    expect($result->status)->toBe($health)->and($result->detail)->toContain($detail);
})->with([
    'reachable' => [42, 200, HealthStatus::Ok, '7 repositories'],
    'bad credentials' => [42, 401, HealthStatus::Error, '401'],
    'not configured' => [0, 200, HealthStatus::Error, 'installation_id'],
]);
