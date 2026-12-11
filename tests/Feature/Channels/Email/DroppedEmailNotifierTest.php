<?php

use App\Channels\Email\InputDriver;
use App\Channels\Email\DroppedEmailNotifier;
use App\Models\User;
use App\Models\UserEmailAddress;
use App\Providers\ChannelServiceProvider;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    config()->set('yak.channels.slack.bot_token', 'xoxb-test');
    Http::fake(['slack.com/api/chat.postMessage' => Http::response(['ok' => true])]);
    Process::fake(['*' => Process::result('signature verification failed', exitCode: 1)]);

    $this->user = User::factory()->create(['slack_user_id' => 'U123', 'direct_messages_enabled' => true]);
    $this->email = app(InputDriver::class)->parsePayload(postmarkPayload(['Subject' => 'Fwd: Budget alert']));
});

it('tells the owner in Slack that a forward from their address was ignored', function () {
    app(DroppedEmailNotifier::class)->verificationFailed($this->user, $this->email);

    Http::assertSent(fn (Request $request) => $request->url() === 'https://slack.com/api/chat.postMessage'
        && $request['channel'] === 'U123'
        && $request['text'] === 'An email claiming to be from mhansen@hey.com failed sender verification, so Yak ignored it. Subject: Fwd: Budget alert');
});

it('escapes Slack control characters in the attacker-controlled subject', function () {
    $email = app(InputDriver::class)->parsePayload(postmarkPayload(['Subject' => 'Urgent <https://evil.test|reset your password> & <!channel>'], ['X-Spam-Tests' => '']));

    app(DroppedEmailNotifier::class)->verificationFailed($this->user, $email);

    Http::assertSent(fn (Request $request) => str_ends_with($request['text'], 'Subject: Urgent &lt;https://evil.test|reset your password&gt; &amp; &lt;!channel&gt;'));
});

it('sends at most one message per address per hour', function () {
    app(DroppedEmailNotifier::class)->verificationFailed($this->user, $this->email);
    app(DroppedEmailNotifier::class)->verificationFailed($this->user, $this->email);

    Http::assertSentCount(1);

    $this->travel(61)->minutes();
    app(DroppedEmailNotifier::class)->verificationFailed($this->user, $this->email);

    Http::assertSentCount(2);
});

it('sends nothing when the owner turned direct messages off or Slack is not set up', function (array $userAttributes, string $token) {
    config()->set('yak.channels.slack.bot_token', $token);
    $this->user->update($userAttributes);

    app(DroppedEmailNotifier::class)->verificationFailed($this->user, $this->email);

    Http::assertNothingSent();
})->with([
    'direct messages off' => [['direct_messages_enabled' => false], 'xoxb-test'],
    'no bot token' => [[], ''],
]);

it('never throws when Slack fails', function () {
    Http::fake(['slack.com/*' => fn () => throw new RuntimeException('network down')]);

    app(DroppedEmailNotifier::class)->verificationFailed($this->user, $this->email);
})->throwsNoExceptions();

it('DMs the owner from the webhook when a known address fails DKIM, and sends no email', function () {
    config()->set('yak.channels.email', ['webhook_password' => 'secret', 'inbound_address' => 'yak@yak.example.test', 'require_dkim' => true]);
    (new ChannelServiceProvider(app()))->boot();
    Mail::fake();
    Queue::fake();
    UserEmailAddress::factory()->confirmed()->for($this->user)->create(['email' => 'mhansen@hey.com']);

    $this->withBasicAuth('yak', 'secret')
        ->postJson('/webhooks/email', postmarkPayload())
        ->assertOk()->assertJson(['skipped' => 'dkim_failed']);

    Http::assertSent(fn (Request $request) => $request['channel'] === 'U123');
    Mail::assertNothingOutgoing();
});

it('tells the owner which address to use when they emailed the wrong one on Yak\'s domain', function () {
    $email = app(InputDriver::class)->parsePayload(postmarkPayload([
        'Subject' => 'Fwd: Budget alert',
        'OriginalRecipient' => 'team@yak.example.test',
        'ToFull' => [['Email' => 'team@yak.example.test']],
    ]));

    app(DroppedEmailNotifier::class)->wrongRecipient($this->user, $email, 'yak@yak.example.test');

    Http::assertSent(fn (Request $request) => $request['channel'] === 'U123'
        && $request['text'] === 'Yak got your email "Fwd: Budget alert" at team@yak.example.test, but it only takes email at yak@yak.example.test, so it did nothing. Forward it there instead.');
});

it('limits wrong-address and failed-verification messages separately', function () {
    app(DroppedEmailNotifier::class)->verificationFailed($this->user, $this->email);
    app(DroppedEmailNotifier::class)->wrongRecipient($this->user, $this->email, 'yak@yak.example.test');
    app(DroppedEmailNotifier::class)->wrongRecipient($this->user, $this->email, 'yak@yak.example.test');

    Http::assertSentCount(2);
});

it('DMs a known sender from the webhook when they used the wrong address, and sends no email', function () {
    config()->set('yak.channels.email', ['webhook_password' => 'secret', 'inbound_address' => 'yak@yak.example.test', 'require_dkim' => true]);
    (new ChannelServiceProvider(app()))->boot();
    Mail::fake();
    UserEmailAddress::factory()->confirmed()->for($this->user)->create(['email' => 'mhansen@hey.com']);

    $this->withBasicAuth('yak', 'secret')
        ->postJson('/webhooks/email', postmarkPayload(['OriginalRecipient' => 'team@yak.example.test', 'ToFull' => [['Email' => 'team@yak.example.test']]]))
        ->assertOk()->assertJson(['skipped' => 'wrong_recipient']);

    Http::assertSent(fn (Request $request) => $request['channel'] === 'U123' && str_contains($request['text'], 'team@yak.example.test'));
    Mail::assertNothingOutgoing();
});

it('stays silent when a stranger or an auto-responder emails the wrong address', function (array $overrides, array $headers, string $reason) {
    config()->set('yak.channels.email', ['webhook_password' => 'secret', 'inbound_address' => 'yak@yak.example.test', 'require_dkim' => true]);
    (new ChannelServiceProvider(app()))->boot();
    UserEmailAddress::factory()->confirmed()->for($this->user)->create(['email' => 'mhansen@hey.com']);

    $this->withBasicAuth('yak', 'secret')
        ->postJson('/webhooks/email', postmarkPayload(['OriginalRecipient' => 'no-reply@yak.example.test', 'ToFull' => [['Email' => 'no-reply@yak.example.test']], ...$overrides], $headers))
        ->assertOk()->assertJson(['skipped' => $reason]);

    Http::assertNothingSent();
})->with([
    'stranger' => [['FromFull' => ['Email' => 'stranger@hey.com']], [], 'unknown_sender'],
    'auto-responder' => [[], ['Auto-Submitted' => 'auto-replied'], 'auto_submitted'],
]);

it('sends no DM when the failing address belongs to nobody', function () {
    config()->set('yak.channels.email', ['webhook_password' => 'secret', 'inbound_address' => 'yak@yak.example.test', 'require_dkim' => true]);
    (new ChannelServiceProvider(app()))->boot();

    $this->withBasicAuth('yak', 'secret')
        ->postJson('/webhooks/email', postmarkPayload(['FromFull' => ['Email' => 'stranger@hey.com']]))
        ->assertOk();

    Http::assertNothingSent();
});
