<?php

use App\Enums\GitHubVisibility;
use App\Enums\NotificationType;
use App\Jobs\SendNotificationJob;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\YakTask;
use App\Services\Push\PushEvent;
use App\Services\Push\ThreadPush;
use App\Services\Threads\GuardStopNotifier;
use App\Services\Threads\RunawayGuard;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Exceptions;

function threadDriverAskToGoOn(TaskRun $run): void
{
    app(GuardStopNotifier::class)->ask($run, RunawayGuard::ASSISTANT_TURNS, 40);
}

it('pushes the reason of a private thread to the driver only, and reports a push that fails', function (): void {
    Bus::fake([SendNotificationJob::class]);
    Exceptions::fake();
    $thread = Thread::factory()->private()->create();
    $run = TaskRun::factory()->create(['thread_id' => $thread->id, 'driver_user_id' => $thread->owner_user_id]);
    $push = Mockery::mock(ThreadPush::class);
    $push->shouldReceive('send')->once()->withArgs(fn ($event, $given, $recipients, $body, $tag): bool => $event === PushEvent::NeedsYou
        && $given->is($thread)
        && collect($recipients)->pluck('id')->all() === [$thread->owner_user_id]
        && str_contains($body, 'after 40 steps')
        && str_contains($body, route('threads.show', $thread))
        && $tag === "guard-run-{$run->id}")->andThrow(new RuntimeException('boom'));
    app()->instance(ThreadPush::class, $push);

    threadDriverAskToGoOn($run);

    Bus::assertNothingDispatched();
    Exceptions::assertReported(RuntimeException::class);
});

it('gives the reason and the thread link to the task notification when no one drives, but no link on a public GitHub repository', function (): void {
    Bus::fake([SendNotificationJob::class]);
    $cases = ['private repository' => [GitHubVisibility::Private, true], 'public repository' => [GitHubVisibility::Public, false]];

    foreach ($cases as $case => [$visibility, $hasLink]) {
        $slug = 'acme/' . str_replace(' ', '-', $case);
        Repository::factory()->create(['slug' => $slug, 'github_visibility' => $visibility]);
        $thread = Thread::factory()->private()->create(['repo' => $slug]);
        $task = YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => $slug, 'source' => 'github']);
        $run = TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $task->id, 'driver_user_id' => null]);

        threadDriverAskToGoOn($run);

        $job = Bus::dispatched(SendNotificationJob::class)->last();

        expect($job->task->is($task))->toBeTrue($case)
            ->and($job->type)->toBe(NotificationType::Error)
            ->and($job->personalize)->toBeFalse($case)
            ->and($job->message)->toContain('after 40 steps')
            ->and(str_contains($job->message, route('threads.show', $thread)))->toBe($hasLink, $case);
    }
});
