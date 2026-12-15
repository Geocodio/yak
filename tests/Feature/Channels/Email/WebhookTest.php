<?php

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
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

beforeEach(function (): void {
    config()->set('yak.channels.email', [
        'webhook_password' => 'secret',
        'inbound_address' => 'yak@yak.example.test',
        'require_dkim' => true,
    ]);
    config()->set('ai.providers.anthropic.key', '');
    config()->set('yak.intent_classifier.enabled', false);
    enableEmailChannelRoutes();

    Mail::fake();
    Queue::fake()->except(ProcessWebhookJob::class);
    Storage::fake('artifacts');
    Process::fake(['*' => Process::result('["cc", "from", "subject", "to"]')]);

    $this->user = User::factory()->create(['email' => 'alex@example.org', 'name' => 'Alex Morgan']);
    UserEmailAddress::factory()->confirmed()->for($this->user)->create(['email' => 'amorgan@example.com']);
    Repository::factory()->create(['slug' => 'acme', 'is_active' => true]);
});

function enableEmailChannelRoutes(): void
{
    (new ChannelServiceProvider(app()))->boot();
    app('router')->getRoutes()->refreshNameLookups();
}

/**
 * @param  array<string, mixed>  $overrides
 * @param  array<string, string>  $headers
 */
function postEmail(array $overrides = [], array $headers = [], string $password = 'secret'): TestResponse
{
    return test()->withBasicAuth('yak', $password)->postJson('/webhooks/email', postmarkPayload($overrides, $headers));
}

function expectDropped(TestResponse $response, string $reason): void
{
    $response->assertOk()->assertWebhookJson(['ok' => true, 'skipped' => $reason]);
    expect(YakTask::query()->count())->toBe(0);
    Mail::assertNotSent(TaskStartedMail::class);
    Mail::assertNotQueued(TaskStartedMail::class);
    Queue::assertNotPushed(SendEmailAcknowledgmentJob::class);
}

it('rejects a wrong webhook password with 403', function () {
    postEmail(password: 'wrong')->assertForbidden();
    test()->postJson('/webhooks/email', postmarkPayload())->assertForbidden();

    expect(YakTask::query()->count())->toBe(0);
});

it('verifies DKIM on the raw message', function () {
    postEmail()->assertOk();

    Process::assertRan(fn (PendingProcess $process) => $process->command === ['python3', app_path('Channels/Email/dkim_verify.py'), 'example.com']
        && str_contains((string) $process->input, 'From: Alex Morgan <amorgan@example.com>'));
});

it('does not start DKIM verification for senders it does not know', function () {
    expectDropped(postEmail(['FromFull' => ['Email' => 'stranger@example.com']]), 'unknown_sender');

    Process::assertNothingRan();
});

it('drops mail whose DKIM signature does not verify', function () {
    Process::fake(['*' => Process::result('signature verification failed', exitCode: 1)]);

    expectDropped(postEmail(), 'dkim_failed');
});

it('drops mail that arrives without the raw message', function () {
    expectDropped(postEmail(['RawEmail' => '']), 'dkim_failed');
});

it('ignores a forged X-Spam-Tests header', function () {
    Process::fake(['*' => Process::result('signature verification failed', exitCode: 1)]);

    expectDropped(postEmail(headers: ['X-Spam-Tests' => 'DKIM_SIGNED,DKIM_VALID,DKIM_VALID_AU']), 'dkim_failed');
});

it('accepts unsigned mail when the DKIM check is turned off', function () {
    config()->set('yak.channels.email.require_dkim', false);
    Process::fake();

    postEmail(['RawEmail' => ''])->assertOk();
    Process::assertNothingRan();
});

it('drops unknown senders and unconfirmed addresses', function (string $sender) {
    UserEmailAddress::factory()->unconfirmed()->for($this->user)->create(['email' => 'pending@example.com']);

    expectDropped(postEmail(['FromFull' => ['Email' => $sender]]), 'unknown_sender');
})->with(['stranger@example.com', 'pending@example.com']);

it('drops auto-submitted and bulk mail', function (array $headers) {
    expectDropped(postEmail(headers: $headers), 'auto_submitted');
})->with([[['Auto-Submitted' => 'auto-replied']], [['Precedence' => 'bulk']]]);

it('drops a repeat Message-ID', function () {
    postEmail()->assertOk();
    $second = postEmail();

    $second->assertOk()->assertWebhookJson(['skipped' => 'duplicate']);
    expect(YakTask::query()->count())->toBe(1);
});

it('drops a reply in a thread that already created a task', function () {
    postEmail()->assertOk();

    postEmail(headers: ['Message-ID' => '<reply-1@example.com>', 'References' => '<forward-1@example.com>'])
        ->assertOk()->assertWebhookJson(['skipped' => 'thread_follow_up']);

    expect(YakTask::query()->count())->toBe(1);
});

it('drops a reply to a Yak auto-reply', function () {
    EmailMessage::query()->create(['message_id' => 'ack-1@yak.example.test', 'direction' => 'outbound']);

    expectDropped(postEmail(headers: ['Message-ID' => '<reply-1@example.com>', 'In-Reply-To' => '<ack-1@yak.example.test>']), 'thread_follow_up');
});

it('drops the 31st task in an hour for one user', function () {
    // Each forward is a different mail: forwarding the same mail again is answered with a link instead.
    $differentMail = fn (int $number): array => ['TextBody' => str_replace('Errors 1,718,278', "Errors {$number}", forwardedEmailBody('gmail'))];

    foreach (range(1, 30) as $number) {
        postEmail($differentMail($number), ['Message-ID' => "<forward-{$number}@example.com>"])->assertOk();
    }

    postEmail($differentMail(31), ['Message-ID' => '<forward-31@example.com>'])->assertOk()->assertWebhookJson(['skipped' => 'rate_limited']);
    expect(YakTask::query()->count())->toBe(30);
});

it('counts every task a multi-repo forward creates against the hourly limit', function () {
    Repository::factory()->create(['slug' => 'acme-website', 'is_active' => true]);

    foreach (range(1, 15) as $number) {
        postEmail(['TextBody' => str_replace('Errors 1,718,278', "Errors {$number}", forwardedEmailBody('gmail', 'Check acme and acme-website'))], ['Message-ID' => "<multi-{$number}@example.com>"])->assertOk();
    }

    postEmail(['TextBody' => str_replace('Errors 1,718,278', 'Errors 99', forwardedEmailBody('gmail'))], ['Message-ID' => '<one-more@example.com>'])->assertOk()->assertWebhookJson(['skipped' => 'rate_limited']);
    expect(YakTask::query()->count())->toBe(30);
});

it('answers 200 for malformed payloads', function (array $payload) {
    test()->withBasicAuth('yak', 'secret')->postJson('/webhooks/email', $payload)
        ->assertOk()->assertWebhookJson(['skipped' => 'malformed']);
})->with([
    'empty' => [[]],
    'sender not an object' => [['FromFull' => 'x']],
]);

it('answers 200 when optional fields are malformed', function () {
    test()->withBasicAuth('yak', 'secret')
        ->postJson('/webhooks/email', ['FromFull' => ['Email' => 'amorgan@example.com'], 'Headers' => 'nope', 'Attachments' => 'nope'])
        ->assertOk()->assertWebhookJson(['skipped' => 'wrong_recipient']);
});

it('records a declined observation for each drop', function () {
    postEmail(['FromFull' => ['Email' => 'stranger@example.com']]);

    expect(Observation::query()->where('kind', 'email.unknown_sender')->exists())->toBeTrue();
});

it('creates a task attributed to the sender with email context', function () {
    $response = postEmail()->assertOk();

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
        ->and(EmailMessage::query()->where('message_id', 'forward-1@example.com')->value('yak_task_id'))->toBe($task->id)
        ->and($task->channel_card)->toMatchArray([
            'channel' => 'email',
            'reference' => $context['email']['from'],
            'title' => $context['email']['subject'],
        ]);
});

it('dispatches the research job when the note asks for research', function () {
    postEmail(['TextBody' => forwardedEmailBody('gmail', 'research: why are errors so high?')])->assertOk();

    expect(YakTask::query()->sole()->mode->value)->toBe('research');
    Queue::assertPushed(ResearchYakJob::class);
});

it('dispatches the fix job otherwise', function () {
    postEmail(['TextBody' => forwardedEmailBody('gmail', 'in acme: fix the error flood')])->assertOk();

    Queue::assertPushed(RunYakJob::class);
});

it('stores attachments, skips images under 10 KB, and keeps safe unique names', function () {
    $big = base64_encode(str_repeat('a', 12 * 1024));

    postEmail(['Attachments' => [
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
        ->and($attachments->first()->size_bytes)->toBe(12 * 1024);
    Storage::disk('artifacts')->assertExists($attachments->first()->disk_path);
});

it('defaults the attachment size limit to 25 MB', function () {
    expect((require config_path('yak.php'))['channels']['email']['max_attachment_bytes'])->toBe(25 * 1024 * 1024);
});

it('skips attachments over the size limit and keeps at most 20', function () {
    config()->set('yak.channels.email.max_attachment_bytes', 1024);
    $small = ['Name' => 'log.txt', 'Content' => base64_encode('line'), 'ContentType' => 'text/plain'];
    $huge = ['Name' => 'dump.bin', 'Content' => base64_encode(str_repeat('x', 1025)), 'ContentType' => 'application/octet-stream'];

    postEmail(['Attachments' => [$huge, ...array_fill(0, 25, $small)]])->assertOk();

    expect(TaskAttachment::query()->count())->toBe(20)
        ->and(TaskAttachment::query()->where('original_name', 'dump.bin')->exists())->toBeFalse();
});

it('creates an awaiting_clarification task when the router is unsure', function () {
    Repository::factory()->create(['slug' => 'acme-website', 'is_active' => true]);

    postEmail(['TextBody' => forwardedEmailBody('gmail', 'Why is this so high?')])->assertOk();

    $task = YakTask::query()->sole();
    expect($task->repo)->toBe('unknown')
        ->and($task->status->value)->toBe('awaiting_clarification')
        ->and($task->clarification_options)->toEqualCanonicalizing(['acme', 'acme-website'])
        ->and($task->thread->repo)->toBe(Thread::UNKNOWN_REPOSITORY);
    Queue::assertNotPushed(RunYakJob::class);
    Queue::assertNotPushed(ResearchYakJob::class);
});

it('creates one task per repo for multi-repo notes', function () {
    Repository::factory()->create(['slug' => 'acme-website', 'is_active' => true]);

    $response = postEmail(['TextBody' => forwardedEmailBody('gmail', 'Check this in acme and acme-website')])->assertOk();

    expect(YakTask::query()->pluck('repo')->sort()->values()->all())->toBe(['acme', 'acme-website'])
        ->and(YakTask::query()->count())->toBe(2)
        ->and(Thread::query()->pluck('source')->unique()->all())->toBe([ThreadSource::Email])
        ->and(Thread::query()->count())->toBe(2);
});

it('drops a From header that lists more than one address', function () {
    expectDropped(postEmail(['From' => 'amorgan@example.com, attacker@evil.test']), 'malformed');
});

it('drops mail that was not addressed to the inbound address', function () {
    expectDropped(postEmail([
        'OriginalRecipient' => 'no-reply@yak.example.test',
        'ToFull' => [['Email' => 'no-reply@yak.example.test']],
    ]), 'wrong_recipient');
});

it('accepts Yak in CC, ignoring case', function () {
    postEmail(['ToFull' => [['Email' => 'someone@example.com']], 'CcFull' => [['Email' => 'YAK@yak.example.test']], 'OriginalRecipient' => ''])->assertOk();
});

it('rejects a BCC, because no signed header names Yak', function () {
    expectDropped(postEmail(['ToFull' => [['Email' => 'someone@example.com']], 'OriginalRecipient' => 'yak@yak.example.test']), 'dkim_failed');
});

it('reports the created task in the shape webhook telemetry reads', function () {
    postEmail()->assertOk()->assertWebhookJson(['handled' => 'task_created']);
});

it('does not create a second task when Postmark retries after a failure mid-request', function () {
    $artifacts = Mockery::mock(Filesystem::class);
    $artifacts->shouldReceive('put')->andThrow(new RuntimeException('disk full'));
    Storage::set('artifacts', $artifacts);
    $attachment = ['Name' => 'log.txt', 'Content' => base64_encode('line'), 'ContentType' => 'text/plain'];

    $this->withoutExceptionHandling();
    expect(fn () => postEmail(['Attachments' => [$attachment]]))->toThrow(RuntimeException::class);

    Storage::fake('artifacts');
    postEmail(['Attachments' => [$attachment]])->assertOk()->assertWebhookJson(['skipped' => 'duplicate']);
    expect(YakTask::query()->count())->toBe(1);
});

it('dispatches the acknowledgment job with every task id', function () {
    postEmail()->assertOk();
    $taskIds = YakTask::query()->pluck('id')->all();

    Queue::assertPushed(SendEmailAcknowledgmentJob::class, fn (SendEmailAcknowledgmentJob $job) => $job->taskIds === $taskIds);
});

it('answers at once and queues the DKIM check, the replies and the task', function () {
    Queue::fake();
    Http::preventStrayRequests();
    Process::fake();

    postEmail()->assertOk()->assertJson(['queued' => true]);

    Process::assertNothingRan();
    expect(YakTask::query()->count())->toBe(0);
    Queue::assertPushed(ProcessWebhookJob::class, fn (ProcessWebhookJob $job): bool => $job->method === 'processStored' && Storage::disk('local')->exists($job->arguments[0]));
});
