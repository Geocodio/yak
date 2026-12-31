<?php

use App\Jobs\Webhooks\ProcessWebhookJob;
use App\Mail\EmailNotHandledMail;
use App\Models\User;
use App\Models\UserEmailAddress;
use App\Providers\ChannelServiceProvider;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    config()->set('yak.channels.email', ['webhook_password' => 'secret', 'inbound_address' => 'yak@yak.example.test', 'require_dkim' => true]);
    (new ChannelServiceProvider(app()))->boot();
    Mail::fake();
    Queue::fake()->except(ProcessWebhookJob::class);
    Process::fake(['*' => Process::result('["cc", "from", "subject", "to"]')]);

    UserEmailAddress::factory()->confirmed()->for(User::factory()->create())->create(['email' => 'amorgan@example.com']);
});

/**
 * A forward to an address of Yak's domain that is not Yak's own.
 *
 * @param  array<string, mixed>  $overrides
 * @param  array<string, string>  $headers
 */
function emailDroppedPost(array $overrides = [], array $headers = []): void
{
    test()->withBasicAuth('yak', 'secret')
        ->postJson('/webhooks/email', postmarkPayload([
            'Subject' => 'Fwd: Budget alert',
            'OriginalRecipient' => 'team@yak.example.test',
            'ToFull' => [['Email' => 'team@yak.example.test']],
            ...$overrides,
        ], $headers))
        ->assertOk();
}

it('emails a known sender back in the same thread, once an hour, naming the address to use', function () {
    emailDroppedPost(headers: ['Message-ID' => '<forward-1@example.com>']);
    emailDroppedPost(headers: ['Message-ID' => '<two@example.com>']);

    Mail::assertQueuedCount(1);
    Mail::assertQueued(EmailNotHandledMail::class, fn (EmailNotHandledMail $mail): bool => $mail->hasTo('amorgan@example.com')
        && $mail->reason === EmailNotHandledMail::REASON_WRONG_RECIPIENT
        && $mail->envelope()->subject === 'Re: Fwd: Budget alert'
        && $mail->headers()->text['In-Reply-To'] === '<forward-1@example.com>'
        && $mail->headers()->text['Auto-Submitted'] === 'auto-replied'
        && str_contains($mail->render(), 'It went to team@yak.example.test. Yak only reads email sent to yak@yak.example.test'));

    $this->travel(61)->minutes();
    emailDroppedPost(headers: ['Message-ID' => '<three@example.com>']);

    Mail::assertQueuedCount(2);
});

it('sends a verification notice that repeats nothing from an email that is not signed', function (array $overrides) {
    Process::fake(['*' => Process::result('signature verification failed', exitCode: 1)]);

    emailDroppedPost(['Subject' => 'Reset your password at https://evil.test', ...$overrides]);

    Mail::assertQueued(EmailNotHandledMail::class, function (EmailNotHandledMail $mail): bool {
        $body = $mail->render();

        return $mail->hasTo('amorgan@example.com')
            && $mail->reason === EmailNotHandledMail::REASON_UNVERIFIED
            && $mail->envelope()->subject === 'Yak could not verify an email sent from your address'
            && str_contains($body, 'Yak is in To or Cc, not Bcc')
            && ! str_contains($body, 'evil.test')
            && ! isset($mail->headers()->text['In-Reply-To']);
    });
})->with([
    'sent to the wrong address' => [[]],
    'sent to Yak' => [['OriginalRecipient' => 'yak@yak.example.test', 'ToFull' => [['Email' => 'yak@yak.example.test']]]],
]);

it('stays silent for strangers, auto-replies and addresses off the domain of Yak', function (array $overrides, array $headers) {
    emailDroppedPost($overrides, $headers);

    Mail::assertNothingOutgoing();
})->with([
    'stranger' => [['FromFull' => ['Email' => 'stranger@example.com']], []],
    'auto-reply to no-reply' => [['OriginalRecipient' => 'no-reply@yak.example.test', 'ToFull' => [['Email' => 'no-reply@yak.example.test']]], ['Auto-Submitted' => 'auto-replied']],
    'another domain' => [['OriginalRecipient' => '', 'ToFull' => [['Email' => 'someone@example.com']]], []],
]);
