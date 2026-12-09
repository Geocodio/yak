<?php

use App\DataTransferObjects\ThreadMessageInput;
use App\Enums\MessageDelivery;
use App\Enums\ThreadLockHolder;
use App\Enums\TurnState;
use App\Models\PendingSteeringMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\QueuedMessageRunner;
use App\Services\Threads\ThreadActions;
use App\Services\Threads\ThreadDriver;
use App\Services\Threads\ThreadMessageSender;
use App\Services\Threads\ThreadParticipants;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Mockery\MockInterface;

require_once __DIR__ . '/../Support/ThreadTurnHelpers.php';
require_once __DIR__ . '/../Support/ThreadTurnsHelpers.php';
require_once __DIR__ . '/../Support/App/AppEmbedHelpers.php';

const QUEUE_ROWS = '[data-testid="thread-queued-messages"]';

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

it('shows who Claude works for and the next requests by name with the account line', function (string $theme) {
    ['thread' => $thread, 'jonas' => $jonas, 'first' => $first, 'second' => $second] = queuePageWithTwoWaiting();
    $this->actingAs($jonas);

    queuePage($thread, $theme)
        ->assertSeeIn('[data-testid="thread-queue-working"]', 'Working for')
        ->assertSeeIn('[data-testid="thread-queue-working"]', 'Priya')
        ->assertSeeIn('[data-testid="thread-queue-working"]', 'Add the export')
        ->assertSeeIn("[data-testid=\"queued-message-{$first->id}\"]", 'Next')
        ->assertSeeIn("[data-testid=\"queued-message-author-{$first->id}\"]", 'Jonas')
        ->assertSeeIn("[data-testid=\"queued-message-author-{$second->id}\"]", 'Sam')
        ->assertSeeIn('[data-testid="thread-queue-account"]', "Runs on Priya's Claude account. Requests from everyone use it.")
        ->assertMissing("[data-testid=\"queued-message-up-{$first->id}\"]")
        ->assertPresent("[data-testid=\"queued-message-up-{$second->id}\"]")
        ->screenshot(filename: "step-3-queue-working-{$theme}")
        ->assertNoJavaScriptErrors();
})->with(['light', 'dark']);

it('pauses with the stopper\'s name and resumes for everyone', function (string $theme) {
    ['thread' => $thread, 'run' => $run, 'priya' => $priya, 'jonas' => $jonas] = queuePageWithTwoWaiting();
    $this->actingAs($priya)->post(route('threads.stop', $thread))->assertRedirect();
    $this->actingAs($jonas);

    $page = queuePage($thread, $theme)
        ->assertSeeIn('[data-testid="thread-queue-paused"]', 'Paused by Priya')
        ->assertSeeIn('[data-testid="thread-queue-paused"]', '2 requests waiting')
        ->assertMissing('[data-testid="thread-queue-working"]')
        ->screenshot(filename: "step-3-queue-paused-{$theme}");

    $page->click('[data-testid="thread-queue-resume"]')->wait(2)
        ->assertMissing('[data-testid="thread-queue-paused"]')
        ->assertSeeIn('[data-testid="thread-queue-working"]', 'Jonas')
        ->assertSeeIn('[data-testid="thread-conversation-scroller"]', 'Jonas resumed the queue')
        ->screenshot(filename: "step-3-resumed-{$theme}")
        ->assertNoJavaScriptErrors();

    expect(TaskRun::query()->where('thread_id', $thread->id)->where('id', '>', $run->id)->count())->toBe(1);
})->with(['light', 'dark']);

it('resumes again after a second stop in the same visit', function () {
    ['thread' => $thread, 'run' => $run, 'priya' => $priya, 'jonas' => $jonas] = queuePageWithTwoWaiting();
    $this->actingAs($priya)->post(route('threads.stop', $thread))->assertRedirect();
    $this->actingAs($jonas);

    queuePage($thread, 'light')
        ->click('[data-testid="thread-queue-resume"]')->wait(2)
        ->assertSeeIn('[data-testid="thread-queue-working"]', 'Jonas')
        ->click('[data-testid="thread-stop"]')->wait(2)
        ->assertSeeIn('[data-testid="thread-queue-paused"]', 'Paused by Jonas')
        ->assertEnabled('[data-testid="thread-queue-resume"]')
        ->click('[data-testid="thread-queue-resume"]')->wait(2)
        ->assertMissing('[data-testid="thread-queue-paused"]')
        ->assertNoJavaScriptErrors();

    expect(TaskRun::query()->where('thread_id', $thread->id)->where('id', '>', $run->id)->count())->toBe(2);
});

it('shows a failed turn as a pause everyone can resume', function (string $theme) {
    ['thread' => $thread, 'jonas' => $jonas] = queuePageWithTwoWaiting();
    $this->travel(241)->minutes();
    app(ThreadDriver::class)->tick();
    $this->actingAs($jonas);

    queuePage($thread, $theme)
        ->assertSeeIn('[data-testid="thread-queue-paused"]', 'Paused: the last turn failed')
        ->assertPresent('[data-testid="thread-queue-resume"]')
        ->screenshot(filename: "step-3-queue-failed-{$theme}")
        ->assertNoJavaScriptErrors();
})->with(['light', 'dark']);

it('moves a request up', function () {
    ['thread' => $thread, 'priya' => $priya, 'first' => $first, 'second' => $second] = queuePageWithTwoWaiting();
    $this->actingAs($priya);

    $page = queuePage($thread, 'light')
        ->click("[data-testid=\"queued-message-up-{$second->id}\"]");
    waitUntilSeen($page, "Priya moved Sam's request up the queue");
    $page->assertSeeIn('[data-testid="thread-conversation-scroller"]', "Priya moved Sam's request up the queue")
        ->assertNoJavaScriptErrors();

    expect(PendingSteeringMessage::queuedRequestsFor($thread)->pluck('id')->all())->toBe([$second->id, $first->id]);
});

it('shows the handover line with how long the request waited', function (string $theme) {
    ['thread' => $thread, 'run' => $run, 'priya' => $priya] = queuePageWithTwoWaiting();
    $this->travel(3)->minutes();
    $run->forceFill(['turn_state' => TurnState::Completed, 'finished_at' => now()])->save();
    $thread->forceFill(['lock_holder' => ThreadLockHolder::None, 'lock_turn_id' => null])->save();
    app(QueuedMessageRunner::class)->afterTurn($run->refresh());
    $this->actingAs($priya);

    queuePage($thread, $theme)
        ->assertSeeIn('[data-testid="thread-handover"]', 'Now working for Jonas')
        ->assertSeeIn('[data-testid="thread-handover"]', 'waited 3m in the queue')
        ->assertSeeIn('[data-testid="thread-queue-working"]', 'Jonas')
        ->screenshot(filename: "step-3-handover-{$theme}")
        ->assertNoJavaScriptErrors();
})->with(['light', 'dark']);

it('shows the handover line in the phone\'s embedded conversation at phone width', function (string $theme) {
    Queue::fake();
    [$user, , $headers] = embedPhone();
    $jonas = User::factory()->create(['name' => 'Jonas Lund']);
    $thread = Thread::factory()->create(['created_by_user_id' => $user->id, 'owner_user_id' => $user->id, 'title' => 'Add the export to the reports page']);
    YakTask::factory()->create(['thread_id' => $thread->id, 'started_by_user_id' => $user->id]);
    app(ThreadParticipants::class)->record($thread, $user);
    app(ThreadParticipants::class)->record($thread, $jonas);
    app(ThreadActions::class)->recordHandover($thread->refresh(), $jonas, null, 3600 + 300, null);

    visitEmbedThread($thread, $headers, 390, 844, $theme === 'dark')
        ->assertSeeIn('[data-testid="thread-handover"]', 'Now working for Jonas')
        ->assertSeeIn('[data-testid="thread-handover"]', 'waited 1h 5m in the queue')
        ->assertMissing('[data-testid="thread-composer"]')
        ->screenshot(filename: "step-3-handover-phone-{$theme}")
        ->assertNoJavaScriptErrors();
})->with(['light', 'dark']);

it('shows a person alone neutral rows, no stored pause after a stop, and Resume', function (string $theme) {
    $fakes = queuePageFakes();
    $fakes['commands']->shouldReceive('startRunner', 'turn', 'setModel', 'setEffort', 'interrupt', 'steer');
    [$thread, $task] = threadWithTask();
    $solo = User::factory()->create(['name' => 'Priya Nair']);
    app(ThreadTurns::class)->start($task, 'Add the export', $solo, null);
    $message = app(ThreadMessageSender::class)->send($thread, $solo, new ThreadMessageInput('Then the docs', null, null, (string) Str::uuid(), MessageDelivery::AfterTurn, null));
    $this->actingAs($solo);

    queuePage($thread, $theme)
        ->assertSeeIn(QUEUE_ROWS, 'Then the docs')
        ->assertSeeIn(QUEUE_ROWS, 'Next')
        ->assertMissing('[data-testid="thread-queue-working"]')
        ->assertMissing('[data-testid="thread-queue-account"]')
        ->assertMissing('[data-testid^="queued-message-author-"]')
        ->assertMissing('[data-testid^="queued-message-up-"]')
        ->screenshot(filename: "step-3-queue-solo-{$theme}")
        ->assertNoJavaScriptErrors();

    $this->actingAs($solo)->post(route('threads.stop', $thread))->assertRedirect();

    queuePage($thread, $theme)
        ->assertSeeIn(QUEUE_ROWS, 'Then the docs')
        ->assertMissing('[data-testid="thread-queue-paused"]')
        ->assertSeeIn('[data-testid="thread-queue-waiting"]', '1 request waiting')
        ->screenshot(filename: "step-3-queue-solo-waiting-{$theme}")
        ->click('[data-testid="thread-queue-resume"]')->wait(2)
        ->assertMissing('[data-testid="thread-queue-waiting"]')
        ->assertNoJavaScriptErrors();

    expect(PendingSteeringMessage::queuedRequestsFor($thread)->count())->toBe(0);
})->with(['light', 'dark']);
