<?php

use App\Enums\ClaudeAccountStatus;
use App\Enums\NotificationType;
use App\Enums\TaskStatus;
use App\Jobs\SendNotificationJob;
use App\Models\ClaudeAccount;
use App\Models\YakTask;
use App\Services\ClaudeAccounts\AccountNotifier;
use Illuminate\Support\Facades\Queue;

function openQuestion(array $attributes = []): YakTask
{
    return YakTask::factory()->awaitingClarification()->create([
        'clarification_reminder_at' => now()->subMinute(),
        'clarification_expires_at' => now()->subDay(),
        ...$attributes,
    ]);
}

it('reminds once of an open question, with its options, and never expires it', function () {
    Queue::fake();
    $task = openQuestion(['clarification_options' => ['Use the default queue', 'Use the high queue']]);

    $this->artisan('yak:cleanup')->expectsOutputToContain('Sent 1 reminder(s).')->assertSuccessful();
    $this->artisan('yak:cleanup')->expectsOutputToContain('Sent 0 reminder(s).')->assertSuccessful();

    expect($task->fresh()->status)->toBe(TaskStatus::AwaitingClarification)
        ->and($task->fresh()->clarification_reminder_at)->toBeNull();
    Queue::assertPushed(SendNotificationJob::class, 1);
    Queue::assertPushed(SendNotificationJob::class, fn (SendNotificationJob $job): bool => $job->task->is($task)
        && $job->type === NotificationType::Reminder && $job->personalize === true
        && $job->message === "Still waiting on an answer to my question.\n1. Use the default queue\n2. Use the high queue");
});

it('points a reminder for structured questions to the form, in fixed words', function () {
    Queue::fake();
    $task = YakTask::factory()->withClarificationQuestions()->create(['clarification_reminder_at' => now()->subMinute()]);

    $this->artisan('yak:cleanup')->assertSuccessful();

    Queue::assertPushed(SendNotificationJob::class, fn (SendNotificationJob $job): bool => $job->task->is($task)
        && $job->personalize === false && str_contains($job->message, '#card-question'));
});

it('sends no reminder before it is due or after the answer', function (array $attributes) {
    Queue::fake();
    openQuestion($attributes);

    $this->artisan('yak:cleanup')->assertSuccessful();

    Queue::assertNotPushed(SendNotificationJob::class);
})->with([
    'due in an hour' => fn () => ['clarification_reminder_at' => now()->addHour()],
    'answered' => [['status' => TaskStatus::Running]],
]);

it('warns once of an account that expires soon, then expires it on its date', function () {
    $soon = ClaudeAccount::factory()->create(['expires_at' => now()->addDay()]);
    ClaudeAccount::factory()->expiring(40)->create();
    $key = ClaudeAccount::factory()->apiKey()->create(['expires_at' => null]);
    $notifier = $this->mock(AccountNotifier::class);
    $notifier->shouldReceive('expiringSoon')->once()->withArgs(fn (ClaudeAccount $account): bool => $account->is($soon));
    $notifier->shouldReceive('expired')->once()->withArgs(fn (ClaudeAccount $account): bool => $account->is($soon));

    $this->artisan('yak:claude-accounts-expiry')->assertSuccessful();
    $this->artisan('yak:claude-accounts-expiry')->assertSuccessful();
    expect($soon->fresh()->status)->toBe(ClaudeAccountStatus::Active)
        ->and($soon->fresh()->last_expiry_warning_at)->not->toBeNull();

    $this->travel(2)->days();
    $this->artisan('yak:claude-accounts-expiry')->assertSuccessful();
    $this->artisan('yak:claude-accounts-expiry')->assertSuccessful();

    expect($soon->fresh()->status)->toBe(ClaudeAccountStatus::Expired)
        ->and($key->fresh()->status)->toBe(ClaudeAccountStatus::Active);
});
