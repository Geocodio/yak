<?php

use App\Channels\ChannelRegistry;
use App\Channels\Email\EmailChannel;
use App\Channels\Email\HealthCheck;
use App\Channels\Email\InputDriver;
use App\Services\HealthCheck\HealthStatus;
use Illuminate\Http\Request;

beforeEach(function (): void {
    config()->set('yak.channels.email', ['webhook_password' => 'secret', 'inbound_address' => 'yak@example.test', 'require_dkim' => true]);
});

it('is a registered input-only channel that needs a webhook password and an inbound address', function (): void {
    $channel = app(ChannelRegistry::class)->for('email');

    expect($channel)->toBeInstanceOf(EmailChannel::class)
        ->and($channel->name())->toBe('email')
        ->and($channel->requiredConfig())->toBe(['webhook_password', 'inbound_address'])
        ->and($channel->enabled())->toBeTrue()
        ->and($channel->inputDriver())->toBeInstanceOf(InputDriver::class)
        ->and($channel->notificationDriver())->toBeNull()
        ->and($channel->ciDriver())->toBeNull()
        ->and($channel->ciBuildScanner())->toBeNull()
        ->and($channel->healthChecks()[0])->toBeInstanceOf(HealthCheck::class);

    config()->set('yak.channels.email.webhook_password', '');

    expect($channel->enabled())->toBeFalse();
});

it('is healthy only with a real mailer', function (): void {
    foreach (['log', 'array'] as $mailer) {
        config()->set('mail.default', $mailer);

        expect((new HealthCheck)->run()->status)->toBe(HealthStatus::Error);
    }

    config()->set('mail.default', 'postmark');
    $result = (new HealthCheck)->run();

    expect($result->status)->toBe(HealthStatus::Ok)->and($result->detail)->toContain('yak@example.test');
});

it('builds a task description whose repository comes from the note only', function (): void {
    $body = "in acme: why so many errors?\n\n---------- Forwarded message ---------\nFrom: Someone <a@b.c>\n\nPlease check in locate: the import.";

    $description = app(InputDriver::class)->parse(Request::create('/webhooks/email', 'POST', postmarkPayload(['TextBody' => $body])));

    expect($description->channel)->toBe('email')
        ->and($description->repository)->toBe('acme')
        ->and($description->externalId)->toBe('EMAIL-' . now()->format('Ymd') . '-1')
        ->and($description->body)->toStartWith('in acme: why so many errors?')
        ->and($description->body)->toContain('Please check in locate: the import.')
        ->and($description->withoutRepository()->body)->toStartWith('why so many errors?');
});
