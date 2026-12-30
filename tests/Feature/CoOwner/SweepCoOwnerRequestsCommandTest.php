<?php

use App\Enums\CoOwnerRequestStatus;
use App\Enums\TaskStatus;
use App\Jobs\SendCoOwnerMessagesJob;
use App\Models\CoOwnerRequest;
use App\Models\Repository;
use App\Models\YakTask;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Bus;

/** @param array<string, mixed> $attributes */
function coOwnerSweepRequest(array $attributes, ?YakTask $task = null): CoOwnerRequest
{
    $task ??= YakTask::factory()->awaitingCoOwner()->create();

    return CoOwnerRequest::factory()->create(['task_id' => $task->id, 'repository_id' => Repository::factory(), ...$attributes]);
}

it('expires overdue holds, reminds once about holds two days old and leaves the rest alone', function () {
    Bus::fake([SendCoOwnerMessagesJob::class]);
    $expiring = coOwnerSweepRequest(['held_at' => now()->subDays(7), 'expires_at' => now()]);
    $due = coOwnerSweepRequest(['held_at' => now()->subDays(2), 'expires_at' => now()->addSecond()]);
    $young = coOwnerSweepRequest(['held_at' => now()->subDays(2)->addSecond()]);
    $decided = coOwnerSweepRequest(['status' => CoOwnerRequestStatus::Approved, 'held_at' => now()->subDays(4), 'expires_at' => now()->subDay()]);
    $expiring->task->update(['branch_name' => 'yak/overdue']);
    $notHeld = coOwnerSweepRequest(['held_at' => now()->subDays(4), 'expires_at' => now()->subDay()], YakTask::factory()->awaitingCi()->create());

    $this->artisan('yak:co-owner:sweep')->expectsOutputToContain('Expired 1 and reminded 1 co-owner request(s).')->assertSuccessful();
    $this->artisan('yak:co-owner:sweep')->expectsOutputToContain('Expired 0 and reminded 0 co-owner request(s).')->assertSuccessful();

    expect($expiring->fresh()->status)->toBe(CoOwnerRequestStatus::Expired)
        ->and($expiring->fresh()->reminded_at)->toBeNull()
        ->and($expiring->task->fresh()->status)->toBe(TaskStatus::Expired)
        ->and($expiring->task->fresh()->branch_name)->toBe('yak/overdue')
        ->and($due->fresh()->reminded_at)->toEqual(now()->toImmutable())
        ->and($due->fresh()->status)->toBe(CoOwnerRequestStatus::Pending)
        ->and($young->fresh()->reminded_at)->toBeNull()
        ->and($decided->fresh()->status)->toBe(CoOwnerRequestStatus::Approved)
        ->and($notHeld->fresh()->status)->toBe(CoOwnerRequestStatus::Pending)
        ->and($notHeld->fresh()->reminded_at)->toBeNull();
    expect(Bus::dispatched(SendCoOwnerMessagesJob::class)->map(fn (SendCoOwnerMessagesJob $job): array => [$job->request->id, $job->event])->all())
        ->toBe([[$expiring->id, 'resolved'], [$due->id, 'reminder']]);
});

it('runs hourly, once, and never on top of itself', function () {
    $events = collect(app(Schedule::class)->events())->filter(fn ($event): bool => str_contains((string) $event->command, 'yak:co-owner:sweep'))->values();

    expect($events)->toHaveCount(1)
        ->and($events[0]->expression)->toBe('0 * * * *')
        ->and($events[0]->withoutOverlapping)->toBeTrue();
});
