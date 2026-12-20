<?php

use App\Enums\NeedsYouReason;
use App\Enums\NotificationType;
use App\Enums\StepHoldAnswer;
use App\Jobs\SendNotificationJob;
use App\Models\Repository;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\CoOwner\GitHubWriteAccess;
use App\Services\Push\PushEvent;
use App\Services\Push\ThreadPush;
use App\Services\Remote\RemoteRead;
use App\Services\Threads\Holds\StepHolds;
use App\Services\Threads\ThreadWaits;
use App\Services\Threads\TurnOrigin;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../../Support/ThreadTurnHelpers.php';
require_once __DIR__ . '/../../../Support/WaitHelpers.php';

function heldLine(string $toolUseId, string $title = 'Publish the package'): array
{
    return ['toolUseId' => $toolUseId, 'toolName' => 'Bash', 'input' => ['command' => 'npm publish', 'description' => $title], 'reasonType' => 'classifier'];
}

it('needs every participant with write access while a hold is open, and nobody once answered', function () {
    [$thread, $run] = runningTurnFor();
    $repository = Repository::factory()->create();
    $thread->forceFill(['repo' => $repository->slug])->save();
    $writer = User::factory()->create(['github_id' => 101]);
    $reader = User::factory()->create(['github_id' => 102]);
    RemoteRead::put(GitHubWriteAccess::readKey($repository, $writer), 'write');
    RemoteRead::put(GitHubWriteAccess::readKey($repository, $reader), 'read');
    Queue::fake();
    $holds = app(StepHolds::class);

    $holds->open($thread, $run, heldLine('toolu_1'));

    $wait = ThreadWaits::for(collect([$thread->fresh()]), $writer)[$thread->id];
    expect($wait['reason'])->toBe(NeedsYouReason::HeldStep)
        ->and($wait['isForViewer'])->toBeTrue()
        ->and($wait['label'])->toBe('Step held · Publish the package')
        ->and(waitReason($thread->fresh(), $reader))->toBeNull();

    $holds->closeAll($thread, StepHoldAnswer::AllowOnce, $writer, null);

    expect(ThreadWaits::for(collect([$thread->fresh()]), $writer)[$thread->id])->toBeNull();
});

it('notifies once per turn, not once per hold', function () {
    [$thread, $run] = runningTurnFor();
    YakTask::factory()->create(['thread_id' => $thread->id]);
    Queue::fake();
    $push = Mockery::mock(ThreadPush::class);
    $push->shouldReceive('send')->once()->withArgs(fn ($event, $sent) => $event === PushEvent::NeedsYou && $sent->is($thread));
    app()->instance(ThreadPush::class, $push);

    app(StepHolds::class)->open($thread, $run, heldLine('toolu_1'));
    app(StepHolds::class)->open($thread, $run, heldLine('toolu_2', 'Other step'));

    Queue::assertPushed(SendNotificationJob::class, 1);
    Queue::assertPushed(SendNotificationJob::class, fn (SendNotificationJob $job) => $job->type === NotificationType::HeldStep && $job->directMessagesOnly && $job->message === 'Step held: Publish the package');
});

it('notifies a hold outside a turn only when no other hold is open', function () {
    [$thread] = runningTurnFor();
    YakTask::factory()->create(['thread_id' => $thread->id]);
    Queue::fake();
    $push = Mockery::mock(ThreadPush::class);
    $push->shouldReceive('send')->once();
    app()->instance(ThreadPush::class, $push);

    app(StepHolds::class)->open($thread, null, heldLine('toolu_1'));
    app(StepHolds::class)->open($thread, null, heldLine('toolu_2'));

    Queue::assertPushed(SendNotificationJob::class, 1);
});

it('has no footer for a turn a person started', function () {
    [$thread, $run] = runningTurnFor();
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'source' => 'dashboard', 'author_user_id' => User::factory()->create()->id]);

    expect(TurnOrigin::for($thread)->isPerson())->toBeTrue()
        ->and(TurnOrigin::footer($thread))->toBeNull();
});

it('names the origin and the notified owner when no person started the turn', function (string $source, string $label) {
    [$thread, $run] = runningTurnFor();
    $owner = User::factory()->create(['name' => 'Dana Scully']);
    $thread->forceFill(['created_by_user_id' => $owner->id, 'owner_user_id' => $owner->id])->save();
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'source' => $source]);

    expect(TurnOrigin::for($thread)->label())->toBe($label)
        ->and(TurnOrigin::footer($thread->fresh()))->toBe("Started by {$label} · Dana notified");
})->with([
    'sentry' => ['sentry', 'a Sentry alert'],
    'automation' => ['automation', 'an automation'],
    'review' => ['github_review', 'a review request'],
    'system' => ['system', 'Yak'],
]);

it('names the root owner who is notified, not the thread creator', function () {
    [$thread, $run] = runningTurnFor();
    $creator = User::factory()->create(['name' => 'Sam Rivera']);
    $owner = User::factory()->create(['name' => 'Dana Scully']);
    $thread->forceFill(['created_by_user_id' => $creator->id, 'owner_user_id' => $owner->id])->save();
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'source' => 'sentry']);

    expect(TurnOrigin::footer($thread->fresh()))->toBe('Started by a Sentry alert · Dana notified');
});
