<?php

use App\Ai\Agents\TaskTitleAgent;
use App\Jobs\SendEmailAcknowledgmentJob;
use App\Mail\TaskStartedMail;
use App\Models\EmailMessage;
use App\Models\TaskAttachment;
use App\Models\User;
use App\Models\YakTask;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    config()->set('yak.channels.email.inbound_address', 'yak@yak.example.test');
    config()->set('yak.channels.email.reply_to', null);
});

/**
 * @param  array<string, mixed>  $attributes
 * @param  array<string, mixed>  $email
 */
function emailAckTask(array $attributes = [], array $email = []): YakTask
{
    return YakTask::factory()->create([
        'source' => 'email',
        'repo' => 'acme',
        'mode' => 'research',
        'external_id' => 'EMAIL-20261109-1',
        'description' => "Figure out why the error consumption is so high\n\n---\n\nforwarded",
        'context' => json_encode(['email' => [
            'from' => 'amorgan@example.com',
            'subject' => "Fwd: You've consumed 82% of your monthly pay-as-you-go budget for errors",
            'message_id' => 'forward-1@example.com',
            'original_sender' => 'Sentry <noreply@md.getsentry.com>',
            'original_date' => 'Sun, Nov 9, 2026 at 8:31 PM',
            'instruction' => 'Figure out why the error consumption is so high',
            ...$email,
        ]]),
        ...$attributes,
    ]);
}

function emailAckMail(YakTask ...$tasks): TaskStartedMail
{
    /** @var array<string, mixed> $email */
    $email = json_decode((string) $tasks[0]->context, true)['email'];

    return new TaskStartedMail(collect($tasks), 'Investigate high Sentry error consumption', $email, 'ack-1@yak.example.test');
}

it('generates a title, saves it and sends the acknowledgment to the sender', function () {
    Mail::fake();
    TaskTitleAgent::fake(['  Investigate high Sentry error consumption.  ']);
    $task = emailAckTask();

    (new SendEmailAcknowledgmentJob([$task->id]))->handle();

    expect($task->fresh())->title->toBe('Investigate high Sentry error consumption')
        ->headline()->toBe('Investigate high Sentry error consumption')
        ->and(EmailMessage::query()->where('direction', 'outbound')->where('yak_task_id', $task->id)->count())->toBe(1);
    Mail::assertSent(TaskStartedMail::class, fn (TaskStartedMail $mail) => $mail->hasTo('amorgan@example.com')
        && $mail->title === 'Investigate high Sentry error consumption');
});

it('falls back to the cleaned subject when title generation fails', function (string $subject, string $expected) {
    Mail::fake();
    TaskTitleAgent::fake(fn () => throw new RuntimeException('model down'));
    $task = emailAckTask(email: ['subject' => $subject]);

    (new SendEmailAcknowledgmentJob([$task->id]))->handle();

    expect($task->fresh()->title)->toBe($expected);
})->with([
    'forward prefixes' => ['Fwd: FW: Re: Budget alert', 'Budget alert'],
    'only a prefix' => ['Fwd: ', 'Forwarded email'],
    'emoji' => ['🔥', '🔥'],
]);

it('does nothing for tasks without email context', function () {
    Mail::fake();
    $task = YakTask::factory()->create(['source' => 'email', 'context' => null]);

    (new SendEmailAcknowledgmentJob([$task->id]))->handle();

    Mail::assertNothingSent();
});

it('threads the reply under the forward and marks it as an auto-reply', function () {
    $mail = emailAckMail(emailAckTask());

    $mail->assertHasSubject("Re: Fwd: You've consumed 82% of your monthly pay-as-you-go budget for errors");
    $mail->assertHasReplyTo('no-reply@yak.example.test');
    expect($mail->headers())
        ->messageId->toBe('ack-1@yak.example.test')
        ->references->toBe(['forward-1@example.com'])
        ->text->toBe(['In-Reply-To' => '<forward-1@example.com>', 'Auto-Submitted' => 'auto-replied']);

    $without = emailAckMail(emailAckTask(email: ['message_id' => null]))->headers();

    expect($without->references)->toBe([])->and($without->text)->toBe(['Auto-Submitted' => 'auto-replied']);
});

it('shows what was started, where, from what and how to open it', function () {
    Storage::fake('artifacts');
    $user = User::factory()->create();
    $task = emailAckTask(['started_by_user_id' => $user->id]);
    TaskAttachment::storeContent('usage-chart.png', str_repeat('a', 2048), 'image/png', ['yak_task_id' => $task->id]);
    $mail = emailAckMail($task);
    $url = route('threads.show', $task->thread()->first());

    foreach ([
        'Task started', 'Investigate high Sentry error consumption', 'researching this in', 'acme', 'Research', 'EMAIL-20261109-1',
        $url, 'Open task in Yak', 'Figure out why the error consumption is so high', 'noreply@md.getsentry.com', 'usage-chart.png', '2 KB',
        'you forwarded an email from amorgan@example.com', route('profile.edit'),
    ] as $shown) {
        $mail->assertSeeInHtml($shown);
    }
    $mail->assertSeeInHtml("Replies to this email aren't read", escape: false);
    $mail->assertSeeInText('Open task in Yak: ' . $url);
    $mail->assertDontSeeInHtml('Needs one answer');
    $mail->assertDontSeeInHtml('border-left', escape: false);
});

it('says it is working on a fix for fix tasks', function () {
    emailAckMail(emailAckTask(['mode' => 'fix']))->assertSeeInHtml('working on a fix in');
});

it('asks for the repository with one link per option', function () {
    $task = emailAckTask(['repo' => 'unknown', 'status' => 'awaiting_clarification', 'clarification_options' => ['acme', 'acme-website']]);
    $mail = emailAckMail($task);
    $thread = $task->thread()->first();

    $mail->assertSeeInHtml('Needs one answer');
    $mail->assertSeeInHtml(route('threads.show', ['thread' => $thread, 'repo' => 'acme']));
    $mail->assertSeeInHtml(route('threads.show', ['thread' => $thread, 'repo' => 'acme-website']));
    $mail->assertSeeInHtml('confirm with one click');
    $mail->assertDontSeeInHtml('Task started');
    $mail->assertSeeInText("What I read: Fwd: You've consumed 82%");
    $mail->assertDontSeeInText('&#039;');
});

it('lists one row for each task of a forward to several repositories', function () {
    $first = emailAckTask(['external_id' => 'EMAIL-20261109-1-acme']);
    $second = emailAckTask(['repo' => 'acme-website', 'external_id' => 'EMAIL-20261109-1-acme-website']);
    $mail = emailAckMail($first, $second);

    $mail->assertSeeInHtml('2 repositories');
    $mail->assertSeeInHtml(route('threads.show', $first->thread()->first()));
    $mail->assertSeeInHtml(route('threads.show', $second->thread()->first()));
});
