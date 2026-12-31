<?php

use App\Jobs\Webhooks\ProcessWebhookJob;
use App\Mail\EmailNotHandledMail;
use App\Models\EmailMessage;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Models\UserEmailAddress;
use App\Models\YakTask;
use App\Providers\ChannelServiceProvider;
use App\Support\TaskPageUrl;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

beforeEach(function (): void {
    config()->set('yak.channels.email', ['webhook_password' => 'secret', 'inbound_address' => 'yak@yak.example.test', 'require_dkim' => true]);
    config()->set('yak.intent_classifier.enabled', false);
    (new ChannelServiceProvider(app()))->boot();
    app('router')->getRoutes()->refreshNameLookups();

    Mail::fake();
    Queue::fake()->except(ProcessWebhookJob::class);
    Process::fake(['*' => Process::result('["cc", "from", "subject", "to"]')]);

    $this->user = User::factory()->create(['name' => 'Jane Cooper']);
    UserEmailAddress::factory()->confirmed()->for($this->user)->create(['email' => 'jane@sender.test']);
    Repository::factory()->create(['slug' => 'acme', 'is_active' => true]);
});

function emailRepeatedPost(string $messageId, ?string $body = null, string $address = 'jane@sender.test'): TestResponse
{
    return test()->withBasicAuth('yak', 'secret')->postJson('/webhooks/email', postmarkPayload([
        'FromFull' => ['Email' => $address, 'Name' => '', 'MailboxHash' => ''],
        ...($body === null ? [] : ['TextBody' => $body]),
    ], ['Message-ID' => "<{$messageId}>"]));
}

it('answers a second forward with a link, waits for one in flight and adds a new note to the thread once', function () {
    emailRepeatedPost('one@sender.test')->assertOk();

    // A copy that arrives while the same mail is being handled waits for the lock and starts nothing.
    $lock = Cache::lock('email-forward:' . EmailMessage::query()->whereNotNull('forward_fingerprint')->value('forward_fingerprint'), 60);
    expect($lock->get())->toBeTrue();
    $this->withoutExceptionHandling();
    expect(fn () => emailRepeatedPost('two@sender.test'))->toThrow(LockTimeoutException::class);
    $lock->release();

    emailRepeatedPost('three@sender.test')->assertOk()->assertWebhookJson(['skipped' => 'duplicate_forward']);

    expect(YakTask::query()->count())->toBe(1)->and(Thread::query()->count())->toBe(1)
        ->and(EmailMessage::seen(['three@sender.test']))->toBeTrue()
        ->and(PendingSteeringMessage::query()->count())->toBe(0);
    Mail::assertQueued(EmailNotHandledMail::class, fn (EmailNotHandledMail $mail) => $mail->reason === EmailNotHandledMail::REASON_DUPLICATE_FORWARD
        && $mail->threadUrl === TaskPageUrl::for(YakTask::query()->sole())
        && str_contains($mail->render(), (string) $mail->threadUrl)
        && ! str_contains($mail->render(), EmailNotHandledMail::REASON_DUPLICATE_FORWARD)
        && $mail->hasTo('jane@sender.test'));

    $note = 'One more thing: also check the staging project';
    emailRepeatedPost('four@sender.test', forwardedEmailBody('gmail', $note))->assertOk()->assertWebhookJson(['handled' => 'forward_note_added']);
    emailRepeatedPost('five@sender.test', forwardedEmailBody('gmail', $note))->assertOk()->assertWebhookJson(['skipped' => 'duplicate_forward']);

    expect(YakTask::query()->count())->toBe(1)
        ->and(PendingSteeringMessage::query()->sole())->text->toBe($note)->author_user_id->toBe($this->user->id);
});

it('starts a new thread when the sender lost access to the first one', function () {
    emailRepeatedPost('one@sender.test')->assertOk();
    Thread::query()->update(['visibility' => 'private', 'owner_user_id' => User::factory()->create()->id]);

    emailRepeatedPost('two@sender.test', forwardedEmailBody('gmail', 'A new note'))->assertOk();

    expect(YakTask::query()->count())->toBe(2)->and(PendingSteeringMessage::query()->count())->toBe(0);
    Mail::assertNotQueued(EmailNotHandledMail::class);
});

it('starts its own thread for another forwarder and for another mail with the same subject', function () {
    emailRepeatedPost('one@sender.test')->assertOk();
    UserEmailAddress::factory()->confirmed()->for(User::factory()->create(['name' => 'Priya Shah']))->create(['email' => 'priya@sender.test']);

    emailRepeatedPost('two@sender.test', address: 'priya@sender.test')->assertOk();
    $different = str_replace(['Errors 1,718,278 / 100,000', 'Sun, Nov 9, 2026 at 8:31 PM'], ['Errors 52 / 100,000', 'Mon, Nov 10, 2026 at 9:02 AM'], forwardedEmailBody('gmail'));
    emailRepeatedPost('three@sender.test', $different)->assertOk();

    expect(YakTask::query()->count())->toBe(3)->and(Thread::query()->count())->toBe(3);
});
