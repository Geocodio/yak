<?php

use App\Channels\Email\WebhookController;
use App\Enums\ThreadSource;
use App\Jobs\ResearchYakJob;
use App\Jobs\RunYakJob;
use App\Jobs\SendEmailAcknowledgmentJob;
use App\Jobs\Webhooks\ProcessWebhookJob;
use App\Mail\TaskStartedMail;
use App\Models\EmailMessage;
use App\Models\Observation;
use App\Models\Repository;
use App\Models\TaskAttachment;
use App\Models\Thread;
use App\Models\User;
use App\Models\UserEmailAddress;
use App\Models\YakTask;
use App\Providers\ChannelServiceProvider;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

beforeEach(function (): void {
    config()->set('yak.channels.email', ['webhook_password' => 'secret', 'inbound_address' => 'yak@yak.example.test', 'require_dkim' => true]);
    config()->set('ai.providers.anthropic.key', '');
    config()->set('yak.intent_classifier.enabled', false);
    (new ChannelServiceProvider(app()))->boot();
    app('router')->getRoutes()->refreshNameLookups();

    Mail::fake();
    Queue::fake()->except(ProcessWebhookJob::class);
    Storage::fake('artifacts');
    Storage::fake('local');
    Process::fake(['*' => Process::result('["cc", "from", "subject", "to"]')]);

    $this->user = User::factory()->create(['email' => 'alex@example.org', 'name' => 'Alex Morgan']);
    UserEmailAddress::factory()->confirmed()->for($this->user)->create(['email' => 'amorgan@example.com']);
    Repository::factory()->create(['slug' => 'acme', 'is_active' => true]);
});

/**
 * @param  array<string, mixed>  $overrides
 * @param  array<string, string>  $headers
 */
function emailWebhookPost(array $overrides = [], array $headers = [], string $password = 'secret', string $username = 'yak'): TestResponse
{
    return test()->withBasicAuth($username, $password)->postJson('/webhooks/email', postmarkPayload($overrides, $headers));
}

/** A different mail for each number: forwarding the same mail again starts nothing. */
function emailWebhookForward(int $number, string $note = 'Check acme'): TestResponse
{
    return emailWebhookPost(['TextBody' => str_replace('Errors 1,718,278', "Errors {$number}", forwardedEmailBody('gmail', $note))], ['Message-ID' => "<forward-{$number}@example.com>"]);
}

it('refuses a delivery without the webhook credentials', function (?string $configured, string $username, string $password) {
    config()->set('yak.channels.email.webhook_password', $configured);

    emailWebhookPost(password: $password, username: $username)->assertForbidden();

    expect(YakTask::query()->count())->toBe(0);
})->with([
    'wrong password' => ['secret', 'yak', 'wrong'],
    'wrong user name' => ['secret', 'postmark', 'secret'],
    'no password configured' => ['', 'yak', ''],
]);

it('refuses a delivery without basic auth', function () {
    $this->postJson('/webhooks/email', postmarkPayload())->assertForbidden();

    expect(YakTask::query()->count())->toBe(0);
});

it('drops mail it must not act on, answers 200 and records why', function (string $reason, array $overrides, array $headers = [], bool $signatureFails = false) {
    UserEmailAddress::factory()->unconfirmed()->for($this->user)->create(['email' => 'pending@example.com']);
    EmailMessage::query()->create(['message_id' => 'ack-1@yak.example.test', 'direction' => 'outbound']);
    if ($signatureFails) {
        Process::fake(['*' => Process::result('signature verification failed', exitCode: 1)]);
    }

    emailWebhookPost($overrides, $headers)->assertOk()->assertWebhookJson(['ok' => true, 'skipped' => $reason]);

    expect(YakTask::query()->count())->toBe(0)
        ->and(Observation::query()->where('kind', "email.{$reason}")->exists())->toBeTrue();
    Mail::assertNotSent(TaskStartedMail::class);
    Mail::assertNotQueued(TaskStartedMail::class);
    Queue::assertNotPushed(SendEmailAcknowledgmentJob::class);

    // Mail from strangers and machines never reaches the verifier.
    if (in_array($reason, ['unknown_sender', 'auto_submitted'], true)) {
        Process::assertNothingRan();
        Mail::assertNothingOutgoing();
    }
})->with([
    'stranger' => ['unknown_sender', ['FromFull' => ['Email' => 'stranger@example.com']]],
    'unconfirmed address' => ['unknown_sender', ['FromFull' => ['Email' => 'pending@example.com']]],
    'auto-reply' => ['auto_submitted', [], ['Auto-Submitted' => 'auto-replied']],
    'bulk mail' => ['auto_submitted', [], ['Precedence' => 'bulk']],
    'signature does not verify' => ['dkim_failed', [], [], true],
    'no raw message' => ['dkim_failed', ['RawEmail' => '']],
    'forged spam test header' => ['dkim_failed', [], ['X-Spam-Tests' => 'DKIM_SIGNED,DKIM_VALID,DKIM_VALID_AU'], true],
    'blind copy, so no signed header names Yak' => ['dkim_failed', ['ToFull' => [['Email' => 'someone@example.com']], 'OriginalRecipient' => 'yak@yak.example.test']],
    'another recipient' => ['wrong_recipient', ['OriginalRecipient' => 'no-reply@yak.example.test', 'ToFull' => [['Email' => 'no-reply@yak.example.test']]]],
    'two addresses in From' => ['malformed', ['From' => 'amorgan@example.com, attacker@evil.test']],
    'reply to a Yak auto-reply' => ['thread_follow_up', [], ['Message-ID' => '<reply-1@example.com>', 'In-Reply-To' => '<ack-1@yak.example.test>']],
]);

it('answers 200 for payloads it cannot read', function (array $payload, string $reason) {
    $this->withBasicAuth('yak', 'secret')->postJson('/webhooks/email', $payload)->assertOk()->assertWebhookJson(['skipped' => $reason]);
})->with([
    'empty' => [[], 'malformed'],
    'sender not an object' => [['FromFull' => 'x'], 'malformed'],
    'malformed optional fields' => [['FromFull' => ['Email' => 'amorgan@example.com'], 'Headers' => 'nope', 'Attachments' => 'nope'], 'wrong_recipient'],
]);

it('checks the sender again when the queued job runs', function () {
    Storage::disk('local')->put('webhooks/email/stranger.json', (string) json_encode(postmarkPayload(['FromFull' => ['Email' => 'stranger@example.com']])));

    app(WebhookController::class)->processStored(request(), 'webhooks/email/stranger.json');

    expect(Observation::query()->where('kind', 'email.unknown_sender')->exists())->toBeTrue()
        ->and(YakTask::query()->count())->toBe(0);
    Process::assertNothingRan();
});

it('answers at once and queues the signature check, the replies and the task', function () {
    Queue::fake();
    Process::fake();

    emailWebhookPost()->assertOk()->assertJson(['queued' => true]);

    Process::assertNothingRan();
    expect(YakTask::query()->count())->toBe(0);
    Queue::assertPushed(ProcessWebhookJob::class, fn (ProcessWebhookJob $job): bool => $job->method === 'processStored' && Storage::disk('local')->exists($job->arguments[0]));
});

it('creates a task for the sender and queues the fix and the acknowledgment', function () {
    emailWebhookPost()->assertOk()->assertWebhookJson(['handled' => 'task_created']);

    $task = YakTask::query()->sole();
    $context = json_decode((string) $task->context, true);

    expect($task->source)->toBe('email')
        ->and($task->repo)->toBe('acme')
        ->and($task->external_id)->toBe('EMAIL-' . now()->format('Ymd') . '-1')
        ->and($task->started_by_user_id)->toBe($this->user->id)
        ->and($task->author_name)->toBe('Alex Morgan')
        ->and($task->description)->toStartWith("Figure out why the error consumption is so high, and whether it's in the acme repo")
        ->and($task->description)->toContain('consumed 82%')
        ->and($context['email'])->toMatchArray([
            'from' => 'amorgan@example.com',
            'subject' => "Fwd: You've consumed 82% of your monthly pay-as-you-go budget for errors",
            'message_id' => 'forward-1@example.com',
            'original_sender' => 'Sentry <noreply@md.getsentry.com>',
        ])
        ->and($task->channel_card)->toMatchArray(['channel' => 'email', 'reference' => 'amorgan@example.com', 'title' => $context['email']['subject']])
        ->and(EmailMessage::query()->where('message_id', 'forward-1@example.com')->value('yak_task_id'))->toBe($task->id);
    Queue::assertPushed(RunYakJob::class);
    Queue::assertPushed(SendEmailAcknowledgmentJob::class, fn (SendEmailAcknowledgmentJob $job) => $job->taskIds === [$task->id]);
    Process::assertRan(fn (PendingProcess $process) => $process->command === ['python3', app_path('Channels/Email/dkim_verify.py'), 'example.com']
        && str_contains((string) $process->input, 'From: Alex Morgan <amorgan@example.com>'));
});

it('starts research when the note asks for it', function () {
    emailWebhookPost(['TextBody' => forwardedEmailBody('gmail', 'research: why are errors so high?')])->assertOk();

    expect(YakTask::query()->sole()->mode->value)->toBe('research');
    Queue::assertPushed(ResearchYakJob::class);
});

it('accepts Yak in Cc, ignoring case', function () {
    emailWebhookPost(['ToFull' => [['Email' => 'someone@example.com']], 'CcFull' => [['Email' => 'YAK@yak.example.test']], 'OriginalRecipient' => ''])
        ->assertOk()->assertWebhookJson(['handled' => 'task_created']);
});

it('accepts unsigned mail when the signature check is turned off', function () {
    config()->set('yak.channels.email.require_dkim', false);

    emailWebhookPost(['RawEmail' => ''])->assertOk()->assertWebhookJson(['handled' => 'task_created']);

    Process::assertNothingRan();
});

it('starts one task for a delivery that repeats and for replies to it', function () {
    emailWebhookPost()->assertOk();

    emailWebhookPost()->assertOk()->assertWebhookJson(['skipped' => 'duplicate']);
    emailWebhookPost(headers: ['Message-ID' => '<reply-1@example.com>', 'References' => '<forward-1@example.com>'])
        ->assertOk()->assertWebhookJson(['skipped' => 'thread_follow_up']);

    expect(YakTask::query()->count())->toBe(1);
});

it('does not create a second task when Postmark retries after a failure mid-request', function () {
    $artifacts = Mockery::mock(Filesystem::class);
    $artifacts->shouldReceive('put')->andThrow(new RuntimeException('disk full'));
    Storage::set('artifacts', $artifacts);
    $attachment = ['Name' => 'log.txt', 'Content' => base64_encode('line'), 'ContentType' => 'text/plain'];

    $this->withoutExceptionHandling();
    expect(fn () => emailWebhookPost(['Attachments' => [$attachment]]))->toThrow(RuntimeException::class);

    Storage::fake('artifacts');
    emailWebhookPost(['Attachments' => [$attachment]])->assertOk()->assertWebhookJson(['skipped' => 'duplicate']);
    expect(YakTask::query()->count())->toBe(1);
});

it('creates one task and thread for each repository and counts each against the 30 an hour', function () {
    Repository::factory()->create(['slug' => 'acme-website', 'is_active' => true]);
    RateLimiter::increment("email-tasks:{$this->user->id}", 3600, 27);

    emailWebhookForward(1, 'Check this in acme and acme-website')->assertOk();

    $tasks = YakTask::query()->orderBy('id')->get();
    expect($tasks->pluck('repo')->sort()->values()->all())->toBe(['acme', 'acme-website'])
        ->and(Thread::query()->pluck('source')->all())->toBe([ThreadSource::Email, ThreadSource::Email]);
    Queue::assertPushed(SendEmailAcknowledgmentJob::class, fn (SendEmailAcknowledgmentJob $job) => $job->taskIds === $tasks->pluck('id')->all());

    emailWebhookForward(2, 'Why in acme: so high')->assertOk()->assertWebhookJson(['handled' => 'task_created']);
    emailWebhookForward(3, 'Why in acme: so high')->assertOk()->assertWebhookJson(['skipped' => 'rate_limited']);

    expect(YakTask::query()->count())->toBe(3);
});

it('asks which repository is meant when the router is unsure and starts no agent', function () {
    Repository::factory()->create(['slug' => 'acme-website', 'is_active' => true]);

    emailWebhookPost(['TextBody' => forwardedEmailBody('gmail', 'Why is this so high?')])->assertOk();

    $task = YakTask::query()->sole();
    expect($task->repo)->toBe('unknown')
        ->and($task->status->value)->toBe('awaiting_clarification')
        ->and($task->clarification_options)->toEqualCanonicalizing(['acme', 'acme-website'])
        ->and($task->thread->repo)->toBe(Thread::UNKNOWN_REPOSITORY);
    Queue::assertNotPushed(RunYakJob::class);
    Queue::assertNotPushed(ResearchYakJob::class);
});

it('stores attachments under safe unique names and skips images under 10 KB', function () {
    $big = base64_encode(str_repeat('a', 12 * 1024));

    emailWebhookPost(['Attachments' => [
        ['Name' => 'usage-chart.png', 'Content' => $big, 'ContentType' => 'image/png'],
        ['Name' => 'usage-chart.png', 'Content' => $big, 'ContentType' => 'image/png'],
        ['Name' => '../../etc/passwd', 'Content' => base64_encode('root:x:0:0'), 'ContentType' => 'text/plain'],
        ['Name' => 'logo.png', 'Content' => base64_encode(str_repeat('l', 2048)), 'ContentType' => 'image/png', 'ContentID' => 'logo'],
    ]])->assertOk();

    $attachments = TaskAttachment::query()->orderBy('id')->get();

    expect($attachments->pluck('original_name')->all())->toBe(['usage-chart.png', 'usage-chart.png', 'passwd'])
        ->and($attachments->pluck('disk_path')->unique())->toHaveCount(3)
        ->and($attachments->every(fn (TaskAttachment $attachment) => ! str_contains($attachment->disk_path, '..')))->toBeTrue()
        ->and($attachments->first()->uploaded_by_user_id)->toBe($this->user->id)
        ->and($attachments->first()->size_bytes)->toBe(12 * 1024)
        ->and((require config_path('yak.php'))['channels']['email']['max_attachment_bytes'])->toBe(25 * 1024 * 1024);
    Storage::disk('artifacts')->assertExists($attachments->first()->disk_path);
});

it('skips attachments over the size limit and keeps at most 20', function () {
    config()->set('yak.channels.email.max_attachment_bytes', 1024);
    $small = ['Name' => 'log.txt', 'Content' => base64_encode('line'), 'ContentType' => 'text/plain'];
    $huge = ['Name' => 'dump.bin', 'Content' => base64_encode(str_repeat('x', 1025)), 'ContentType' => 'application/octet-stream'];

    emailWebhookPost(['Attachments' => [$huge, ...array_fill(0, 21, $small)]])->assertOk();

    expect(TaskAttachment::query()->count())->toBe(20)
        ->and(TaskAttachment::query()->where('original_name', 'dump.bin')->exists())->toBeFalse();
});

it('numbers inline images where the text points at them and leaves other files to the end', function () {
    $big = base64_encode(str_repeat('a', 12 * 1024));
    $small = base64_encode(str_repeat('a', 2 * 1024));

    emailWebhookPost([
        'TextBody' => "Look at [image: CleanShot 2026-12-01 at 10.00.png] and [image: missing.png] and [cid:ii_abc123] and [image: icon.png]\n\n---------- Forwarded message ---------\nFrom: A <a@example.test>\nDate: Sun, Nov 9, 2026 at 8:31 PM\nSubject: S\n\nbody [image: Other Shot.png]\n",
        'Attachments' => [
            ['Name' => 'CleanShot 2026-12-01 at 10.00.png', 'Content' => $big, 'ContentType' => 'image/png'],
            ['Name' => 'Other Shot.png', 'Content' => $big, 'ContentType' => 'image/png', 'ContentID' => 'ii_other'],
            ['Name' => 'unlinked.png', 'Content' => $big, 'ContentType' => 'image/png', 'ContentID' => 'ii_unknown'],
            ['Name' => 'image001.png', 'Content' => $big, 'ContentType' => 'image/png', 'ContentID' => 'ii_abc123'],
            ['Name' => 'icon.png', 'Content' => $small, 'ContentType' => 'image/png'],
            ['Name' => 'logo.png', 'Content' => $small, 'ContentType' => 'image/png'],
        ],
    ])->assertOk();

    expect(TaskAttachment::query()->orderBy('id')->pluck('reference', 'original_name')->all())->toBe([
        'cleanshot-2026-12-01-at-1000.png' => 'Image #1',
        'other-shot.png' => 'Image #2',
        'unlinked.png' => null,
        'image001.png' => 'Image #3',
        'icon.png' => 'Image #4',
    ])->and(YakTask::query()->sole()->description)
        ->toContain('Look at [Image #1] and [image: missing.png] and [Image #3] and [Image #4]')
        ->toContain('body [Image #2]');
});
