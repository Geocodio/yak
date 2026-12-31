<?php

use App\Jobs\Push\DeleteLiveActivityChannelJob;
use App\Models\DeviceLiveActivity;
use App\Models\TaskRun;
use App\Models\Thread;
use Illuminate\Support\Facades\Queue;

function idleThreadWithChannel(string $channel, array $runStartedDaysAgo = [], int $ageInDays = 30, bool $closed = false): void
{
    $thread = Thread::factory()->create(['live_activity_channel' => $channel, 'created_at' => now()->subDays($ageInDays)]);

    if ($closed) {
        $thread->forceFill(['closed_at' => now()])->saveQuietly();
    }

    foreach ($runStartedDaysAgo as $days) {
        TaskRun::factory()->create(['thread_id' => $thread->id, 'started_at' => now()->subDays($days)]);
    }
}

it('deletes the channels of idle and closed threads and old activity rows, across chunks', function () {
    Queue::fake();
    $this->artisan('yak:live-activities:prune-channels')->assertSuccessful();

    idleThreadWithChannel('idle', [8]);
    idleThreadWithChannel('never-run');
    idleThreadWithChannel('closed', [0], closed: true);
    idleThreadWithChannel('busy', [6, 20]);
    idleThreadWithChannel('new', ageInDays: 0);
    Thread::factory()->create(['live_activity_channel' => null, 'created_at' => now()->subDays(30)]);
    DeviceLiveActivity::factory()->count(3)->create(['started_at' => now()->subHours(9)]);
    $recent = DeviceLiveActivity::factory()->create(['started_at' => now()->subHours(7)]);

    $this->artisan('yak:live-activities:prune-channels', ['--chunk' => 2])->assertSuccessful();

    expect(Queue::pushed(DeleteLiveActivityChannelJob::class)->map(fn ($job) => $job->channelId)->sort()->values()->all())->toBe(['closed', 'idle', 'never-run'])
        ->and(DeviceLiveActivity::query()->pluck('id')->all())->toBe([$recent->id]);
});
