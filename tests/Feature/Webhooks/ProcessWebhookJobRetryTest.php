<?php

use App\Channels\Email\InputDriver;
use App\Channels\Email\WebhookController as EmailWebhookController;
use App\Channels\Slack\WebhookController as SlackWebhookController;
use App\Jobs\Webhooks\ProcessWebhookJob;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    Storage::fake('local');
});

it('retries a delivery only when its handler can run twice', function (): void {
    $email = new ProcessWebhookJob(EmailWebhookController::class, 'processStored', [], ['webhooks/email/a.json'], isIdempotent: true);
    $slack = new ProcessWebhookJob(SlackWebhookController::class, 'processEvent');

    expect($email->maxExceptions)->toBe(3)->and($slack->maxExceptions)->toBe(1)
        ->and($email->backoff)->toBe([5, 30]);
});

it('keeps a stored email while a retry can still read it, and removes it when it was processed or given up', function (): void {
    Storage::disk('local')->put('webhooks/email/a.json', '{}');
    $this->mock(InputDriver::class)->shouldReceive('parsePayload')->once()->andThrow(new RuntimeException('Postgres went away'));

    expect(fn () => app(EmailWebhookController::class)->processStored(request(), 'webhooks/email/a.json'))->toThrow(RuntimeException::class);
    Storage::disk('local')->assertExists('webhooks/email/a.json');

    $this->mock(InputDriver::class)->shouldReceive('parsePayload')->once()->andReturn(null);
    app(EmailWebhookController::class)->processStored(request(), 'webhooks/email/a.json');
    Storage::disk('local')->assertMissing('webhooks/email/a.json');

    Storage::disk('local')->put('webhooks/email/b.json', '{}');
    (new ProcessWebhookJob(EmailWebhookController::class, 'processStored', [], ['webhooks/email/b.json'], isIdempotent: true))->failed(new RuntimeException('gave up'));
    Storage::disk('local')->assertMissing('webhooks/email/b.json');
});
