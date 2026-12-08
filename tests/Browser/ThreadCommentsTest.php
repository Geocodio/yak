<?php

use App\Enums\TurnState;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadComment;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\ThreadParticipants;
use Illuminate\Support\Str;

require_once __DIR__ . '/../Feature/Threads/Realtime/RealtimeRedis.php';
require_once __DIR__ . '/RealtimeReverb.php';
require_once __DIR__ . '/../Support/App/AppEmbedHelpers.php';

const COMMENT_INPUT = '[data-testid="thread-composer-input"]';
const COMMENT_SWITCH = '[data-testid="composer-mode-switch"]';

/**
 * A thread Priya started and Jonas can see, with a finished run so the composer is idle.
 *
 * @return array{0: User, 1: User, 2: Thread, 3: string}
 */
function commentThread(): array
{
    $priya = User::factory()->create(['name' => 'Priya Nair']);
    $jonas = User::factory()->create(['name' => 'Jonas Lund']);
    $thread = Thread::factory()->create(['created_by_user_id' => $priya->id, 'owner_user_id' => $priya->id, 'title' => 'Plan the quarterly import review']);
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'started_by_user_id' => $priya->id]);
    // The in-process server answers every later request as the last person signed in, so the thread must be in each person's list.
    YakTask::factory()->create(['thread_id' => $thread->id, 'started_by_user_id' => $jonas->id]);
    TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => TurnState::Completed, 'finished_at' => now()->subHour()]);

    app(ThreadParticipants::class)->record($thread, $priya);

    return [$priya, $jonas, $thread, "/threads/{$thread->public_id}"];
}

/**
 * Runs the body with Reverb up, and stops it afterwards.
 *
 * @param  Closure(): void  $body
 */
function withCommentReverb(Closure $body): void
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

/** Jonas comments through the product's route, which makes the thread shared. */
function jonasComments(Thread $thread, User $jonas, string $body): void
{
    test()->actingAs($jonas)->postJson(route('threads.comments.store', $thread), ['body' => $body, 'send_key' => (string) Str::uuid()])->assertSuccessful();
}

function commentPage(string $url, User $user, string $theme, int $width = 1100): mixed
{
    test()->actingAs($user);
    $pending = visit($url);

    return ($theme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode())->resize($width, 800);
}

it('shows no switch to a person alone', function () {
    [$priya, , , $url] = commentThread();

    $page = commentPage($url, $priya, 'light')
        ->assertMissing(COMMENT_SWITCH)
        ->assertMissing('[data-testid="thread-comment"]')
        ->assertAttributeContains(COMMENT_INPUT, 'placeholder', 'Message Claude')
        ->assertSeeIn('[data-testid="thread-send"]', 'Send')
        ->assertNoJavaScriptErrors();

    $requests = $page->script("performance.getEntriesByType('resource').map((entry) => entry.name).filter((name) => /\\/(people|comments)/.test(name)).length");

    expect($requests)->toBe(0)->and(ThreadComment::query()->count())->toBe(0);
});

it('shows the switch in a shared thread and sends a comment that Claude does not act on', function (string $theme) {
    [$priya, $jonas, $thread, $url] = commentThread();
    jonasComments($thread, $jonas, 'I will look at the vendor side.');
    $runs = TaskRun::query()->count();

    $page = commentPage($url, $priya, $theme)
        ->assertPresent(COMMENT_SWITCH)
        ->assertAttribute('[data-testid="composer-mode-ask"]', 'aria-pressed', 'true')
        ->assertPresent('[data-testid="thread-comment"]');

    $page->click('[data-testid="composer-mode-comment"]')
        ->assertAttributeContains(COMMENT_INPUT, 'placeholder', 'Comment for the team. Claude reads it but does not act on it.')
        ->assertSeeIn('[data-testid="thread-send"]', 'Comment')
        ->assertMissing('[data-testid="composer-model"]')
        ->screenshot(filename: "step-4-comment-mode-{$theme}");

    $page->type(COMMENT_INPUT, 'Both of us should check the totals.')->keys(COMMENT_INPUT, 'Enter')->wait(2);

    $page->assertSee('Both of us should check the totals.')
        ->assertAttribute('[data-testid="composer-mode-ask"]', 'aria-pressed', 'true')
        ->assertAttributeContains(COMMENT_INPUT, 'placeholder', 'Message Claude')
        ->assertNoJavaScriptErrors();

    expect(TaskRun::query()->count())->toBe($runs)
        ->and(ThreadComment::query()->where('author_user_id', $priya->id)->count())->toBe(1);
})->with(['light', 'dark']);

it('explains only the first comment', function (string $theme) {
    [$priya, $jonas, $thread, $url] = commentThread();
    jonasComments($thread, $jonas, 'First, for the team.');
    jonasComments($thread, $jonas, 'Second, also for the team.');

    $page = commentPage($url, $priya, $theme)
        ->assertPresent('[data-testid="thread-comment"]')
        ->assertSee('Claude reads this as context and does not act on it')
        ->screenshot(filename: "step-4-first-comment-{$theme}")
        ->assertNoJavaScriptErrors();

    expect($page->script("document.querySelectorAll('[data-testid=\"thread-comment-explained\"]').length"))->toBe(1)
        ->and($page->script("document.querySelectorAll('[data-testid=\"thread-comment\"]').length"))->toBe(2);
})->with(['light', 'dark']);

it('mentions a teammate from the menu', function (string $theme) {
    [$priya, $jonas, $thread, $url] = commentThread();
    jonasComments($thread, $jonas, 'Hello from Jonas.');

    $page = commentPage($url, $priya, $theme)->click('[data-testid="composer-mode-comment"]');
    $page->type(COMMENT_INPUT, 'Please check this @jo')->wait(1)
        ->assertPresent('[data-testid="mention-menu"]')
        ->assertPresent("[data-testid=\"mention-option-{$jonas->id}\"]")
        ->assertScript("(() => { const button = document.querySelector('[data-testid=\"thread-recap-dismiss\"]'); const rect = button.getBoundingClientRect(); const top = document.elementFromPoint(rect.left + rect.width / 2, rect.top + rect.height / 2); return button.contains(top); })()", true)
        ->screenshot(filename: "step-4-mention-menu-{$theme}");

    $page->keys(COMMENT_INPUT, 'Enter');
    expect($page->script("document.querySelector('" . COMMENT_INPUT . "').value"))->toBe('Please check this @Jonas Lund ');

    $page->keys(COMMENT_INPUT, 'Enter')->wait(2)
        ->assertSee('Please check this')
        ->screenshot(filename: "step-4-comment-mention-{$theme}")
        ->assertNoJavaScriptErrors();

    $stored = ThreadComment::query()->where('author_user_id', $priya->id)->firstOrFail();
    expect($stored->mentions)->toContain($jonas->id);
})->with(['light', 'dark']);

it('hides the attach control in comment mode', function () {
    [$priya, $jonas, $thread, $url] = commentThread();
    jonasComments($thread, $jonas, 'Hello from Jonas.');

    commentPage($url, $priya, 'light')
        ->assertPresent('[data-testid="attachment-button"]')
        ->click('[data-testid="composer-mode-comment"]')
        ->assertMissing('[data-testid="attachment-button"]')
        ->assertNoJavaScriptErrors();
});

it('sends nothing when a comment still carries a file', function () {
    [$priya, $jonas, $thread, $url] = commentThread();
    jonasComments($thread, $jonas, 'Hello from Jonas.');
    $file = tempnam(sys_get_temp_dir(), 'yak') . '.log';
    file_put_contents($file, 'Stack trace');

    $page = commentPage($url, $priya, 'light')->attach('[data-testid="attachment-input"]', $file)->wait(1)
        ->assertPresent('[data-testid="draft-attachment"]')
        ->click('[data-testid="composer-mode-comment"]')
        ->append(COMMENT_INPUT, ' with a picture')->keys(COMMENT_INPUT, 'Enter')->wait(1)
        ->assertSeeIn('[data-testid="thread-composer-error"]', 'A comment cannot carry files. Remove them or switch to Ask Claude.')
        ->assertNoJavaScriptErrors();

    expect(ThreadComment::query()->where('author_user_id', $priya->id)->count())->toBe(0);
    unlink($file);
});

it('shows comments in the phone\'s embedded conversation at phone width', function (string $theme) {
    [$priya, $jonas, $thread] = commentThread();
    jonasComments($thread, $jonas, 'A comment for the team that is long enough to wrap onto a second line on a narrow phone screen.');
    [$user, , $headers] = embedPhone();
    $thread->forceFill(['created_by_user_id' => $user->id, 'owner_user_id' => $user->id])->save();

    $page = visitEmbedThread($thread, $headers, 375, 812, $theme === 'dark')
        ->assertPresent('[data-testid="thread-comment"]')
        ->assertSeeIn('[data-testid="thread-comment-label"]', 'Comment')
        ->assertSeeIn('[data-testid="thread-comment-explained"]', 'Claude reads this as context and does not act on it')
        ->screenshot(filename: "step-4-comment-phone-{$theme}")
        ->assertNoJavaScriptErrors();

    expect($page->script('document.documentElement.scrollWidth <= document.documentElement.clientWidth'))->toBeTrue();
})->with(['light', 'dark']);

it('shows who is writing a comment, never the text', function (string $theme) {
    withCommentReverb(function () use ($theme) {
        [$priya, $jonas, , $url] = commentThread();

        $priyaPage = joinAs($priya, $url, $theme)->resize(1280, 800);
        $jonasPage = joinAs($jonas, $url);
        $jonasPage->click('[data-testid="composer-mode-comment"]')->type(COMMENT_INPUT, 'secret remark');
        $priyaPage->wait(1)->assertSeeIn('[data-testid="thread-typing"]', 'Jonas is writing a comment')
            ->screenshot(filename: "step-4-typing-comment-{$theme}");

        expect($priyaPage->script('document.body.innerText'))->not->toContain('secret remark');
        $priyaPage->assertNoJavaScriptErrors();
    });
})->with(['light', 'dark']);

it('shows the switch while another person is present before anyone else acted', function () {
    withCommentReverb(function () {
        [$priya, $jonas, $thread, $url] = commentThread();

        $priyaPage = joinAs($priya, $url)->resize(1280, 800)->assertMissing(COMMENT_SWITCH);
        $jonasPage = joinAs($jonas, $url)->resize(1280, 800);
        $priyaPage->wait(1)->assertPresent(COMMENT_SWITCH);
        $jonasPage->wait(1)->assertPresent(COMMENT_SWITCH);

        $priyaPage->click('[data-testid="composer-mode-comment"]')->type(COMMENT_INPUT, 'Live for Jonas')->keys(COMMENT_INPUT, 'Enter');
        $jonasPage->wait(2)->assertSee('Live for Jonas')->assertNoJavaScriptErrors();
    });
});

it('keeps a comment a comment when the other person leaves before it is sent', function () {
    withCommentReverb(function () {
        [$priya, $jonas, $thread, $url] = commentThread();
        $runs = TaskRun::query()->count();

        $priyaPage = joinAs($priya, $url)->resize(1280, 800);
        $jonasPage = joinAs($jonas, $url)->resize(1280, 800);
        $priyaPage->wait(1)->click('[data-testid="composer-mode-comment"]')->type(COMMENT_INPUT, 'Only for the team');

        $jonasPage->navigate('/settings');
        $priyaPage->wait(3)->assertMissing('[data-testid="thread-presence"]')
            ->assertSeeIn('[data-testid="thread-send"]', 'Comment')
            ->keys(COMMENT_INPUT, 'Enter');
        $priyaPage->wait(2)->assertSee('Only for the team')->assertNoJavaScriptErrors();

        expect(ThreadComment::query()->where('thread_id', $thread->id)->pluck('body')->all())->toBe(['Only for the team'])
            ->and(TaskRun::query()->count())->toBe($runs);
    });
});
