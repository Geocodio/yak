<?php

use App\Jobs\Webhooks\ProcessWebhookJob;
use App\Mail\EmailNotHandledMail;
use App\Models\User;
use App\Models\UserEmailAddress;
use App\Providers\ChannelServiceProvider;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    config()->set('yak.channels.email', ['webhook_password' => 'secret', 'inbound_address' => 'yak@yak.example.test', 'require_dkim' => true]);
    (new ChannelServiceProvider(app()))->boot();
    Mail::fake();
    Queue::fake()->except(ProcessWebhookJob::class);
    Http::fake();
    Process::fake(['*' => Process::result('["cc", "from", "subject", "to"]')]);

    $this->user = User::factory()->create();
    UserEmailAddress::factory()->confirmed()->for($this->user)->create(['email' => 'amorgan@example.com']);
});

/**
 * @param  array<string, mixed>  $overrides
 * @param  array<string, string>  $headers
 */
function postToTeamAddress(array $overrides = [], array $headers = []): void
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

it('emails a known sender back, in the same thread, naming the address to use', function () {
    postToTeamAddress();

    Mail::assertQueued(EmailNotHandledMail::class, function (EmailNotHandledMail $mail): bool {
        return $mail->hasTo('amorgan@example.com')
            && $mail->reason === EmailNotHandledMail::REASON_WRONG_RECIPIENT
            && $mail->envelope()->subject === 'Re: Fwd: Budget alert'
            && $mail->headers()->text['In-Reply-To'] === '<forward-1@example.com>'
            && $mail->headers()->text['Auto-Submitted'] === 'auto-replied'
            && str_contains($mail->render(), 'It went to team@yak.example.test. Yak only reads email sent to yak@yak.example.test');
    });
    Http::assertNothingSent();
});

it('sends a verification notice that repeats nothing from the email when the wrong-address email is not signed for that address', function () {
    Process::fake(['*' => Process::result('signature verification failed', exitCode: 1)]);

    postToTeamAddress(['Subject' => 'Reset your password at https://evil.test']);

    Mail::assertQueued(EmailNotHandledMail::class, function (EmailNotHandledMail $mail): bool {
        return $mail->reason === EmailNotHandledMail::REASON_UNVERIFIED
            && $mail->envelope()->subject === 'Yak could not verify an email sent from your address'
            && ! str_contains($mail->render(), 'evil.test')
            && ! isset($mail->headers()->text['In-Reply-To']);
    });
});

it('emails the verification notice when an email to Yak fails DKIM', function () {
    Process::fake(['*' => Process::result('signature verification failed', exitCode: 1)]);

    test()->withBasicAuth('yak', 'secret')->postJson('/webhooks/email', postmarkPayload())->assertOk()->assertWebhookJson(['skipped' => 'dkim_failed']);

    Mail::assertQueued(EmailNotHandledMail::class, fn (EmailNotHandledMail $mail): bool => $mail->hasTo('amorgan@example.com')
        && $mail->reason === EmailNotHandledMail::REASON_UNVERIFIED
        && str_contains($mail->render(), 'Yak is in To or Cc, not Bcc'));
});

it('replies at most once per address and reason per hour', function () {
    postToTeamAddress(headers: ['Message-ID' => '<one@example.com>']);
    postToTeamAddress(headers: ['Message-ID' => '<two@example.com>']);

    Mail::assertQueuedCount(1);

    $this->travel(61)->minutes();
    postToTeamAddress(headers: ['Message-ID' => '<three@example.com>']);

    Mail::assertQueuedCount(2);
});

it('stays silent for strangers, auto-replies, and addresses off Yak\'s domain', function (array $overrides, array $headers) {
    postToTeamAddress($overrides, $headers);

    Mail::assertNothingOutgoing();
})->with([
    'stranger' => [['FromFull' => ['Email' => 'stranger@example.com']], []],
    'auto-reply to no-reply' => [['OriginalRecipient' => 'no-reply@yak.example.test', 'ToFull' => [['Email' => 'no-reply@yak.example.test']]], ['Auto-Submitted' => 'auto-replied']],
    'not on Yak\'s domain' => [['OriginalRecipient' => '', 'ToFull' => [['Email' => 'someone@example.com']]], []],
]);
