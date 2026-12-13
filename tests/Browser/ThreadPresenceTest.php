<?php

use App\Enums\TurnState;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;

require_once __DIR__ . '/../Feature/Threads/Realtime/RealtimeRedis.php';
require_once __DIR__ . '/RealtimeReverb.php';
require_once __DIR__ . '/../Support/ReverbBundle.php';

/** @return array{0: User, 1: User, 2: Thread, 3: string} */
function presenceThread(): array
{
    $priya = User::factory()->create(['name' => 'Priya Nair']);
    $jonas = User::factory()->create(['name' => 'Jonas Lund']);
    $thread = Thread::factory()->create(['created_by_user_id' => $priya->id, 'owner_user_id' => $priya->id, 'title' => 'Plan the quarterly import review with the whole team and the vendor']);
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'started_by_user_id' => $priya->id]);
    // The in-process server answers every later request as the last person signed in, so the thread must be in each person's list.
    YakTask::factory()->create(['thread_id' => $thread->id, 'started_by_user_id' => $jonas->id]);
    TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => TurnState::Completed, 'finished_at' => now()->subHour()]);

    return [$priya, $jonas, $thread, "/threads/{$thread->public_id}"];
}

const FACES = '[data-testid="thread-presence"] [data-person-id]';
const TYPING = '[data-testid="thread-typing"]';
const COMPOSER = '[data-testid="thread-composer-input"]';

/*
 * Presence on the real Reverb: who else has the thread open, that they write, and that they leave. The other cases
 * (one person in two tabs, alone, five people, the socket down) are checked in tests/Pages/live/presence.test.ts.
 */
it('shows who else has the thread open, that they write without the text, and removes them when they leave', function () {
    withReverbBundle(function () {
        [$priya, $jonas, $thread, $url] = presenceThread();

        $priyaPage = joinAs($priya, $url)->resize(1280, 800);
        $jonasPage = joinAs($jonas, $url);
        waitUntilPresent($priyaPage, '[data-testid="thread-presence"]');
        waitUntilPresent($jonasPage, '[data-testid="thread-presence"]');

        expect($priyaPage->script("document.querySelectorAll('" . FACES . "').length"))->toBe(2)
            ->and($priyaPage->script("document.querySelector('" . FACES . "').getAttribute('data-person-id')"))->toBe((string) $priya->id)
            ->and($jonasPage->script("document.querySelectorAll('" . FACES . "').length"))->toBe(2)
            ->and($jonasPage->script("document.querySelector('" . FACES . "').getAttribute('data-person-id')"))->toBe((string) $jonas->id);
        $priyaPage->assertPresent("[data-testid=\"thread-row-presence-{$thread->public_id}\"]")
            ->assertMissing("[data-testid=\"thread-starter-{$thread->public_id}\"]");

        $jonasPage->type(COMPOSER, 'secret draft');
        waitUntilSeen($priyaPage, 'Jonas is writing to Yak');
        $priyaPage->assertSeeIn(TYPING, 'Jonas is writing to Yak');
        expect($priyaPage->script('document.body.innerText'))->not->toContain('secret draft');

        $jonasPage->navigate('/settings');
        waitUntilPresent($priyaPage, '[data-testid="thread-presence"]', false);
        $priyaPage->assertMissing(TYPING)
            ->assertMissing("[data-testid=\"thread-row-presence-{$thread->public_id}\"]")
            ->assertNoJavaScriptErrors();
    });
});
