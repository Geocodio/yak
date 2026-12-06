<?php

use App\DataTransferObjects\ThreadMessageResult;
use App\Enums\TurnState;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\ThreadMessageSender;

require_once __DIR__ . '/../Feature/Threads/Realtime/RealtimeRedis.php';
require_once __DIR__ . '/RealtimeReverb.php';
require_once __DIR__ . '/../Support/App/AppEmbedHelpers.php';

/**
 * Runs the body with Reverb up, and stops it afterwards.
 *
 * @param  Closure(): void  $body
 */
function withReverbBundle(Closure $body): void
{
    if (! realtimeBundleIsBuilt()) {
        test()->markTestSkipped('The frontend bundle was not built with the realtime E2E variables (see tests/Browser/RealtimeReverb.php).');
    }

    useThrowawayRedis();
    $reverb = useRealtimeReverb();

    try {
        $body();
    } finally {
        proc_terminate($reverb);
        stopThrowawayRedis();
    }
}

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

it('shows who else has the thread open', function (string $theme) {
    withReverbBundle(function () use ($theme) {
        [$priya, $jonas, $thread, $url] = presenceThread();

        $priyaPage = joinAs($priya, $url, $theme)->resize(1280, 800);
        $jonasPage = joinAs($jonas, $url)->resize(1280, 800);
        $priyaPage->wait(1);
        $jonasPage->wait(1);

        expect($priyaPage->script("document.querySelectorAll('" . FACES . "').length"))->toBe(2)
            ->and($priyaPage->script("document.querySelector('" . FACES . "').getAttribute('data-person-id')"))->toBe((string) $priya->id)
            ->and($jonasPage->script("document.querySelectorAll('" . FACES . "').length"))->toBe(2)
            ->and($jonasPage->script("document.querySelector('" . FACES . "').getAttribute('data-person-id')"))->toBe((string) $jonas->id);

        $priyaPage->assertPresent("[data-testid=\"thread-row-presence-{$thread->public_id}\"]")
            ->assertMissing("[data-testid=\"thread-starter-{$thread->public_id}\"]")
            ->screenshot(filename: "step-2-presence-header-{$theme}")
            ->assertNoJavaScriptErrors();
    });
})->with(['light', 'dark']);

it('removes a person who closes the thread', function () {
    withReverbBundle(function () {
        [$priya, $jonas, $thread, $url] = presenceThread();

        $priyaPage = joinAs($priya, $url)->resize(1280, 800);
        $jonasPage = joinAs($jonas, $url);
        $priyaPage->wait(1)->assertPresent('[data-testid="thread-presence"]');

        $jonasPage->navigate('/settings');
        $priyaPage->wait(3)
            ->assertMissing('[data-testid="thread-presence"]')
            ->assertPresent("[data-testid=\"thread-starter-{$thread->public_id}\"]");
    });
});

it('forgets who is here while the socket is down and shows them again after a reconnect', function () {
    withReverbBundle(function () {
        [$priya, $jonas, $thread, $url] = presenceThread();

        $priyaPage = joinAs($priya, $url)->resize(1280, 800);
        joinAs($jonas, $url);
        $priyaPage->wait(1)->assertPresent('[data-testid="thread-presence"]');

        $priyaPage->script('window.Echo.connector.pusher.disconnect()');
        $priyaPage->wait(2)
            ->assertMissing('[data-testid="thread-presence"]')
            ->assertMissing("[data-testid=\"thread-row-presence-{$thread->public_id}\"]")
            ->assertPresent("[data-testid=\"thread-starter-{$thread->public_id}\"]")
            ->assertNoJavaScriptErrors();

        // The in-process server authorises the rejoin as the last person signed in.
        test()->actingAs($priya);
        $priyaPage->script('window.Echo.connector.pusher.connect()');
        $priyaPage->wait(3)->assertPresent('[data-testid="thread-presence"]');

        expect($priyaPage->script("document.querySelectorAll('" . FACES . "').length"))->toBe(2);
    });
});

it('shows nothing to one person in two tabs', function () {
    withReverbBundle(function () {
        [$priya, , $thread, $url] = presenceThread();

        $first = joinAs($priya, $url)->resize(1280, 800);
        $second = joinAs($priya, $url)->resize(1280, 800);
        $first->wait(1);

        foreach ([$first, $second] as $page) {
            $page->assertMissing('[data-testid="thread-presence"]')
                ->assertMissing("[data-testid=\"thread-row-presence-{$thread->public_id}\"]");
        }
    });
});

it('shows nothing new to a person alone', function () {
    withReverbBundle(function () {
        [$priya, , $thread, $url] = presenceThread();

        $page = joinAs($priya, $url)->resize(1280, 800);
        $page->script("(() => { window.__whispers = 0; const channel = window.Echo.connector.pusher.channel('presence-thread-presence.{$thread->public_id}'); const trigger = channel.trigger.bind(channel); channel.trigger = (...args) => { window.__whispers++; return trigger(...args); }; })()");
        $page->type('[data-testid="thread-composer-input"]', 'draft')->wait(1);

        $page->assertMissing('[data-testid="thread-presence"]')
            ->assertMissing("[data-testid=\"thread-row-presence-{$thread->public_id}\"]")
            ->assertMissing('[data-testid="thread-typing"]')
            ->assertScript('window.__whispers', 0)
            ->assertNoJavaScriptErrors();
    });
});

it('shows four faces and a count for five people', function (string $theme) {
    withReverbBundle(function () use ($theme) {
        [$priya, , , $url] = presenceThread();
        $others = collect(['Jonas Lund', 'Sam Example', 'Elena Costa', 'Robin Example'])->map(fn (string $name) => User::factory()->create(['name' => $name]));

        $priyaPage = joinAs($priya, $url, $theme)->resize(1440, 800);
        $others->each(fn (User $user) => joinAs($user, $url));
        $priyaPage->wait(2)->screenshot(filename: "step-2-presence-overflow-{$theme}");

        expect($priyaPage->script("document.querySelectorAll('" . FACES . "').length"))->toBe(4)
            ->and($priyaPage->script("document.querySelector('[data-testid=\"thread-presence-more\"]').textContent.trim()"))->toBe('+1')
            ->and($priyaPage->script("document.querySelector('[data-testid=\"thread-title\"]').getBoundingClientRect().width >= 200"))->toBeTrue();

        $priyaPage->assertNoJavaScriptErrors();
    });
})->with(['light', 'dark']);

it('shows no presence without realtime', function () {
    if (realtimeBundleIsBuilt()) {
        test()->markTestSkipped('This test needs the normal bundle, built without Reverb variables.');
    }

    [$priya, , , $url] = presenceThread();
    $this->actingAs($priya);

    visit($url)->resize(1280, 800)->wait(1)
        ->assertPresent('[data-testid="thread-header"]')
        ->assertMissing('[data-testid="thread-presence"]')
        ->assertNoJavaScriptErrors();
});

it('keeps presence out of the phone web view', function () {
    withReverbBundle(function () {
        [$thread, $headers] = embedQuestionThread();

        $page = visitEmbedThread($thread, $headers)->wait(2);
        $channels = $page->script('Object.keys(window.Echo?.connector?.channels ?? {})');

        expect(array_values(array_filter($channels, fn (string $name) => str_starts_with($name, 'presence-thread-presence.'))))->toBe([]);
    });
});

const TYPING = '[data-testid="thread-typing"]';
const COMPOSER = '[data-testid="thread-composer-input"]';

it('shows that a teammate is writing, without the text', function (string $theme) {
    withReverbBundle(function () use ($theme) {
        [$priya, $jonas, , $url] = presenceThread();

        $priyaPage = joinAs($priya, $url, $theme)->resize(1280, 800);
        $jonasPage = joinAs($jonas, $url);
        $jonasPage->type(COMPOSER, 'secret draft');
        $priyaPage->wait(1)->assertPresent(TYPING)->assertSeeIn(TYPING, 'Jonas is writing to Claude')
            ->screenshot(filename: "step-2-typing-{$theme}");

        expect($priyaPage->script('document.body.innerText'))->not->toContain('secret draft');

        $priyaPage->wait(6)->assertMissing(TYPING)->assertNoJavaScriptErrors();
    });
})->with(['light', 'dark']);

it('clears the typing line when the teammate sends', function () {
    withReverbBundle(function () {
        $this->mock(ThreadMessageSender::class)->shouldReceive('send')->andReturn(new ThreadMessageResult('steered', 'u-1', null));
        [$priya, $jonas, , $url] = presenceThread();

        $priyaPage = joinAs($priya, $url)->resize(1280, 800);
        $jonasPage = joinAs($jonas, $url);
        $jonasPage->type(COMPOSER, 'a question');
        $priyaPage->wait(1)->assertPresent(TYPING);

        $jonasPage->keys(COMPOSER, 'Enter');
        $priyaPage->wait(1)->assertMissing(TYPING);
    });
});

it('clears the typing line when the teammate leaves', function () {
    withReverbBundle(function () {
        [$priya, $jonas, , $url] = presenceThread();

        $priyaPage = joinAs($priya, $url)->resize(1280, 800);
        $jonasPage = joinAs($jonas, $url);
        $jonasPage->type(COMPOSER, 'half a thought');
        $priyaPage->wait(1)->assertPresent(TYPING);

        $jonasPage->navigate('/settings');
        $priyaPage->wait(3)->assertMissing(TYPING);
    });
});
