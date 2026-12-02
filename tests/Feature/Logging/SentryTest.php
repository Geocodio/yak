<?php

use App\Logging\SentryBeforeSend;
use Illuminate\Support\Facades\Log;
use Monolog\Handler\HandlerInterface;
use Sentry\Event;
use Sentry\ExceptionDataBag;
use Sentry\Laravel\SentryHandler;
use Sentry\State\HubInterface;

it('stays off without a dsn', function () {
    expect(config('sentry.dsn'))->toBeEmpty()
        ->and(config('sentry.send_default_pii'))->toBeFalse()
        ->and(config('sentry.traces_sample_rate'))->toBe(0.0)
        ->and(app(HubInterface::class)->getClient()->getOptions()->getDsn())->toBeNull();
});

it('redacts a github token and url credentials before an event is sent', function () {
    $event = Event::createEvent();
    $event->setMessage('push to https://x-access-token:ghp_abcdefghijklmnopqrstuvwxyz0123456789@github.com/acme/app.git failed');
    $event->setExceptions([new ExceptionDataBag(new RuntimeException('bad token github_pat_11AAAAAAA0abcdefghijklmnop_xyz'))]);
    $event->setExtra(['remote' => 'https://user:hunter2@example.com/repo.git']);

    $processed = SentryBeforeSend::handle($event);
    $dump = $processed->getMessage() . $processed->getExceptions()[0]->getValue() . json_encode($processed->getExtra());

    expect($dump)->toContain('[redacted]')
        ->not->toContain('ghp_')
        ->not->toContain('github_pat_')
        ->not->toContain('hunter2')
        ->not->toContain('x-access-token:');
});

it('sends warnings from the yak channel and errors from the default channel', function () {
    $levelsOf = fn (string $channel): array => collect(Log::channel($channel)->getLogger()->getHandlers())
        ->filter(fn (HandlerInterface $handler): bool => $handler instanceof SentryHandler)
        ->map(fn (SentryHandler $handler): string => $handler->getLevel()->getName())
        ->all();

    expect($levelsOf('yak'))->toBe(['WARNING'])
        ->and($levelsOf('single'))->toBe(['ERROR']);

    config(['sentry.yak_log_warnings' => false]);
    Log::forgetChannel('yak');

    expect($levelsOf('yak'))->toBe(['ERROR']);
});
