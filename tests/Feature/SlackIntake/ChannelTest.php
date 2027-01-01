<?php

use App\Channels\Slack\HealthCheck;
use App\Channels\Slack\InputDriver;
use App\Channels\Slack\InteractivityHealthCheck;
use App\Channels\Slack\NotificationDriver;
use App\Channels\Slack\SlackChannel;
use App\Channels\Slack\SlackMarkup;
use App\Channels\Slack\UserNameResolver;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Http;

require_once __DIR__ . '/helpers.php';

beforeEach(function (): void {
    config()->set('yak.channels.slack', ['bot_token' => 'xoxb-x', 'signing_secret' => 'secret']);
});

it('describes the Slack channel', function (): void {
    $channel = new SlackChannel;
    $router = new Router(app('events'));
    $channel->registerRoutes($router);
    $router->getRoutes()->refreshNameLookups();

    expect($channel->name())->toBe('slack')
        ->and($channel->requiredConfig())->toBe(['bot_token', 'signing_secret'])
        ->and($channel->inputDriver())->toBeInstanceOf(InputDriver::class)
        ->and($channel->notificationDriver())->toBeInstanceOf(NotificationDriver::class)
        ->and($channel->ciDriver())->toBeNull()
        ->and($channel->ciBuildScanner())->toBeNull()
        ->and(array_map(get_class(...), $channel->healthChecks()))->toBe([HealthCheck::class, InteractivityHealthCheck::class])
        ->and($router->getRoutes()->getByName('webhooks.slack'))->not->toBeNull()
        ->and($router->getRoutes()->getByName('webhooks.slack.interactive'))->not->toBeNull();
});

it('is enabled only with both credentials', function (): void {
    expect((new SlackChannel)->enabled())->toBeTrue();

    foreach (['bot_token', 'signing_secret'] as $key) {
        config()->set('yak.channels.slack', ['bot_token' => 'xoxb-x', 'signing_secret' => 'secret', $key => '']);

        expect((new SlackChannel)->enabled())->toBeFalse();
    }
});

it('names a Slack user by display name or real name and looks them up once', function (string $displayName, string $expected): void {
    slackIntakeHttp(['slack.com/api/users.info*' => Http::response(['ok' => true, 'user' => ['real_name' => 'Alex Morgan', 'profile' => ['display_name' => $displayName]]])]);

    expect(UserNameResolver::resolve('U123'))->toBe($expected)
        ->and(UserNameResolver::resolve('U123'))->toBe($expected);
    Http::assertSentCount(1);
})->with([
    'display name' => ['alex', 'alex'],
    'no display name' => ['', 'Alex Morgan'],
]);

it('has no name for a missing id or a failed lookup, which it tries again', function (): void {
    slackIntakeHttp(['slack.com/api/users.info*' => Http::response(['ok' => false, 'error' => 'user_not_found'])]);

    expect(UserNameResolver::resolve(null))->toBeNull()
        ->and(UserNameResolver::resolve(''))->toBeNull()
        ->and(UserNameResolver::resolve('U404'))->toBeNull()
        ->and(UserNameResolver::resolve('U404'))->toBeNull();
    Http::assertSentCount(2);
});

it('names an unknown user "someone" and lists the names a message mentions', function (): void {
    slackIntakeHttp(['slack.com/api/users.info*' => Http::response(['ok' => false, 'error' => 'user_not_found'])]);

    expect(SlackMarkup::toMarkdown('<@U9> and <@U8|ann>'))->toBe(['text' => '@someone and @ann', 'mentions' => ['someone', 'ann']]);
});
