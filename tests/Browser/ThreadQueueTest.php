<?php

use App\DataTransferObjects\ThreadMessageInput;
use App\Enums\MessageDelivery;
use App\Models\PendingSteeringMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\ThreadMessageSender;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Str;
use Mockery\MockInterface;

require_once __DIR__ . '/../Support/ThreadTurnHelpers.php';
require_once __DIR__ . '/../Support/ThreadTurnsHelpers.php';
require_once __DIR__ . '/../Helpers/BrowserHelpers.php';

/**
 * The turn collaborators, with the account's held slots answered because the page reads them.
 *
 * @return array<string, MockInterface>
 */
function queuePageFakes(): array
{
    $fakes = fakeTurnCollaborators();
    $fakes['concurrency']->shouldReceive('heldCount')->andReturn(0);

    return $fakes;
}

/**
 * Priya's turn runs; Jonas and then Sam wrote while it ran, so their messages wait as their own requests.
 *
 * @return array{thread: Thread, run: TaskRun, priya: User, jonas: User, sam: User, first: PendingSteeringMessage, second: PendingSteeringMessage}
 */
function queuePageWithTwoWaiting(): array
{
    $fakes = queuePageFakes();
    $fakes['commands']->shouldReceive('startRunner', 'turn', 'setModel', 'setEffort', 'interrupt', 'steer');
    [$thread, , $account] = threadWithTask();
    $thread->forceFill(['title' => 'Add the export to the reports page'])->save();
    [$priya, $jonas, $sam] = [User::factory()->create(['name' => 'Priya Nair']), User::factory()->create(['name' => 'Jonas Lund']), User::factory()->create(['name' => 'Sam Example'])];
    $account->forceFill(['owner_user_id' => $priya->id])->save();
    $send = fn (User $person, string $text) => app(ThreadMessageSender::class)->send($thread, $person, new ThreadMessageInput($text, null, null, (string) Str::uuid(), MessageDelivery::Steer, null));
    $send($priya, 'Add the export');
    $run = ThreadTurns::activeTurn($thread->refresh());
    $send($jonas, 'Show the full name on each card');
    $send($sam, 'Update the readme');
    [$first, $second] = PendingSteeringMessage::queuedRequestsFor($thread)->get()->all();

    return compact('thread', 'run', 'priya', 'jonas', 'sam', 'first', 'second');
}

function queuePage(Thread $thread, string $theme, int $width = 1100): mixed
{
    $pending = visit(route('threads.show', $thread));

    return ($theme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode())->resize($width, 800);
}

it('moves a request up, stops, and everyone can resume', function () {
    ['thread' => $thread, 'run' => $run, 'priya' => $priya, 'jonas' => $jonas, 'first' => $first, 'second' => $second] = queuePageWithTwoWaiting();
    $this->actingAs($priya);

    $page = queuePage($thread, 'light');
    waitUntilPresent($page, "[data-testid=\"queued-message-up-{$second->id}\"]");
    $page->click("[data-testid=\"queued-message-up-{$second->id}\"]");
    waitUntilSeen($page, "Priya moved Sam's request up the queue");
    expect(PendingSteeringMessage::queuedRequestsFor($thread)->pluck('id')->all())->toBe([$second->id, $first->id]);

    $page->click('[data-testid="thread-stop"]');
    waitUntilPresent($page, '[data-testid="thread-queue-paused"]');
    $page->assertSeeIn('[data-testid="thread-queue-paused"]', 'Paused by Priya')
        ->assertSeeIn('[data-testid="thread-queue-paused"]', '2 requests waiting');

    // Another person opens the thread and resumes it.
    $this->actingAs($jonas);
    reloadUntilPresent($page, '[data-testid="thread-queue-resume"]');
    $page->click('[data-testid="thread-queue-resume"]');
    waitUntilPresent($page, '[data-testid="thread-queue-paused"]', false);
    waitUntilSeen($page, 'Jonas resumed the queue');

    // Sam's request moved up, so it is the one that runs now.
    $page->assertSeeIn('[data-testid="thread-queue-working"]', 'Sam')
        ->assertNoJavaScriptErrors();
    expect(TaskRun::query()->where('thread_id', $thread->id)->where('id', '>', $run->id)->count())->toBe(1);
});
