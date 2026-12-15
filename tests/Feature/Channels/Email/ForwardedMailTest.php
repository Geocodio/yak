<?php

use App\Jobs\Webhooks\ProcessWebhookJob;
use App\Mail\EmailNotHandledMail;
use App\Models\EmailMessage;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\TaskAttachment;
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
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;

beforeEach(function (): void {
    config()->set('yak.channels.email', ['webhook_password' => 'secret', 'inbound_address' => 'yak@yak.example.test', 'require_dkim' => true]);
    config()->set('yak.intent_classifier.enabled', false);
    (new ChannelServiceProvider(app()))->boot();
    app('router')->getRoutes()->refreshNameLookups();

    Mail::fake();
    Queue::fake()->except(ProcessWebhookJob::class);
    Storage::fake('artifacts');
    Process::fake(['*' => Process::result('["cc", "from", "subject", "to"]')]);

    $this->user = User::factory()->create(['name' => 'Jane Cooper']);
    UserEmailAddress::factory()->confirmed()->for($this->user)->create(['email' => 'jane@sender.test']);
    Repository::factory()->create(['slug' => 'acme', 'is_active' => true]);
});

/**
 * @param  array<string, mixed>  $overrides
 */
function forwardFrom(string $address, string $messageId, array $overrides = []): TestResponse
{
    return test()->withBasicAuth('yak', 'secret')->postJson('/webhooks/email', postmarkPayload([
        'FromFull' => ['Email' => $address, 'Name' => '', 'MailboxHash' => ''],
        ...$overrides,
    ], ['Message-ID' => "<{$messageId}>"]));
}

it('answers a second forward by the same person with a link and starts nothing', function () {
    forwardFrom('jane@sender.test', 'one@sender.test')->assertOk();

    forwardFrom('jane@sender.test', 'two@sender.test')->assertOk()->assertWebhookJson(['skipped' => 'duplicate_forward']);

    expect(YakTask::query()->count())->toBe(1)->and(Thread::query()->count())->toBe(1)
        ->and(EmailMessage::seen(['two@sender.test']))->toBeTrue();
    Mail::assertQueued(EmailNotHandledMail::class, fn (EmailNotHandledMail $mail) => $mail->reason === EmailNotHandledMail::REASON_DUPLICATE_FORWARD
        && $mail->threadUrl === TaskPageUrl::for(YakTask::query()->sole())
        && str_contains($mail->render(), (string) $mail->threadUrl)
        && ! str_contains($mail->render(), EmailNotHandledMail::REASON_DUPLICATE_FORWARD)
        && $mail->hasTo('jane@sender.test'));
});

it('a forward that arrives while the same mail is being handled waits for it and starts nothing', function () {
    Sleep::fake(syncWithCarbon: true);
    forwardFrom('jane@sender.test', 'one@sender.test')->assertOk();
    $lock = Cache::lock('email-forward:' . EmailMessage::query()->whereNotNull('forward_fingerprint')->value('forward_fingerprint'), 60);
    expect($lock->get())->toBeTrue();

    $this->withoutExceptionHandling();

    expect(fn () => forwardFrom('jane@sender.test', 'two@sender.test'))->toThrow(LockTimeoutException::class)
        ->and(YakTask::query()->count())->toBe(1);

    $lock->release();
    forwardFrom('jane@sender.test', 'three@sender.test')->assertOk()->assertWebhookJson(['skipped' => 'duplicate_forward']);
});

it('adds the note of a second forward to the first thread', function () {
    forwardFrom('jane@sender.test', 'one@sender.test')->assertOk();
    $note = 'One more thing: also check the staging project';

    forwardFrom('jane@sender.test', 'two@sender.test', ['TextBody' => forwardedEmailBody('gmail', $note)])->assertOk()->assertWebhookJson(['handled' => 'forward_note_added']);

    expect(YakTask::query()->count())->toBe(1)
        ->and(PendingSteeringMessage::query()->sole())->text->toBe($note)->author_user_id->toBe($this->user->id);

    forwardFrom('jane@sender.test', 'three@sender.test', ['TextBody' => forwardedEmailBody('gmail', $note)])->assertOk()->assertWebhookJson(['skipped' => 'duplicate_forward']);
    expect(PendingSteeringMessage::query()->count())->toBe(1);
});

it('starts a new thread when the sender lost access to the first one', function () {
    forwardFrom('jane@sender.test', 'one@sender.test')->assertOk();
    Thread::query()->update(['visibility' => 'private', 'owner_user_id' => User::factory()->create()->id]);

    forwardFrom('jane@sender.test', 'two@sender.test', ['TextBody' => forwardedEmailBody('gmail', 'A new note')])->assertOk();

    expect(YakTask::query()->count())->toBe(2)->and(PendingSteeringMessage::query()->count())->toBe(0);
    Mail::assertNotQueued(EmailNotHandledMail::class);
});

it('starts a thread when the same mail is forwarded by another person', function () {
    forwardFrom('jane@sender.test', 'one@sender.test')->assertOk();
    UserEmailAddress::factory()->confirmed()->for(User::factory()->create(['name' => 'Priya Shah']))->create(['email' => 'priya@sender.test']);

    forwardFrom('priya@sender.test', 'two@sender.test')->assertOk();

    expect(YakTask::query()->count())->toBe(2)->and(Thread::query()->count())->toBe(2);
});

it('starts two threads for two different mails with the same subject', function () {
    forwardFrom('jane@sender.test', 'one@sender.test')->assertOk();

    $different = str_replace(['Errors 1,718,278 / 100,000', 'Sun, Nov 9, 2026 at 8:31 PM'], ['Errors 52 / 100,000', 'Mon, Nov 10, 2026 at 9:02 AM'], forwardedEmailBody('gmail'));
    forwardFrom('jane@sender.test', 'two@sender.test', ['TextBody' => $different])->assertOk();

    expect(YakTask::query()->count())->toBe(2);
});

it('stores an inline image where the mail put it and leaves other files to the end', function () {
    $big = base64_encode(str_repeat('a', 12 * 1024));

    forwardFrom('jane@sender.test', 'one@sender.test', [
        'TextBody' => "Look at [image: CleanShot 2026-12-01 at 10.00.png] and [image: missing.png]\n\n---------- Forwarded message ---------\nFrom: A <a@example.test>\nDate: Sun, Nov 9, 2026 at 8:31 PM\nSubject: S\n\nbody [image: Other Shot.png]\n",
        'Attachments' => [
            ['Name' => 'CleanShot 2026-12-01 at 10.00.png', 'Content' => $big, 'ContentType' => 'image/png'],
            ['Name' => 'Other Shot.png', 'Content' => $big, 'ContentType' => 'image/png', 'ContentID' => 'ii_other'],
            ['Name' => 'unlinked.png', 'Content' => $big, 'ContentType' => 'image/png', 'ContentID' => 'ii_unknown'],
        ],
    ])->assertOk();

    $references = TaskAttachment::query()->orderBy('id')->pluck('reference', 'original_name')->all();

    expect($references)->toBe(['cleanshot-2026-12-01-at-1000.png' => 'Image #1', 'other-shot.png' => 'Image #2', 'unlinked.png' => null])
        ->and(YakTask::query()->sole()->description)->toContain('Look at [Image #1] and [image: missing.png]')->toContain('body [Image #2]');
});

it('matches an inline image by its content id', function () {
    forwardFrom('jane@sender.test', 'one@sender.test', [
        'TextBody' => "See [cid:ii_abc123] now\n",
        'Attachments' => [['Name' => 'image001.png', 'Content' => base64_encode(str_repeat('a', 12 * 1024)), 'ContentType' => 'image/png', 'ContentID' => 'ii_abc123']],
    ])->assertOk();

    expect(TaskAttachment::query()->sole()->reference)->toBe('Image #1')
        ->and(YakTask::query()->sole()->description)->toContain('See [Image #1] now');
});

it('keeps a small image that the text points at and drops one it does not', function () {
    $small = base64_encode(str_repeat('a', 2 * 1024));

    forwardFrom('jane@sender.test', 'one@sender.test', [
        'TextBody' => "See [image: icon.png] now\n",
        'Attachments' => [
            ['Name' => 'icon.png', 'Content' => $small, 'ContentType' => 'image/png'],
            ['Name' => 'logo.png', 'Content' => $small, 'ContentType' => 'image/png'],
        ],
    ])->assertOk();

    expect(TaskAttachment::query()->pluck('reference', 'original_name')->all())->toBe(['icon.png' => 'Image #1'])
        ->and(YakTask::query()->sole()->description)->toContain('See [Image #1] now');
});
