<?php

use App\Enums\StackThreadMessageKind;
use App\Enums\TaskStatus;
use App\Enums\ThreadKind;
use App\Enums\TurnState;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\StackThreadMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\PullRequests\ThreadPullRequestSync;
use App\Services\Threads\ThreadParticipants;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../Helpers/BrowserHelpers.php';
require_once __DIR__ . '/../Support/ThreadTurnsHelpers.php';
require_once __DIR__ . '/../Feature/Threads/Realtime/RealtimeRedis.php';
require_once __DIR__ . '/RealtimeReverb.php';

/**
 * A main thread of Jane and Priya with two sub-threads: the website, which asks Jane, and the docs, which failed.
 *
 * @return array{0: User, 1: User, 2: Thread, 3: Thread, 4: Thread}
 */
function familyOfTwoPeople(TaskStatus $websiteStatus = TaskStatus::Success): array
{
    Queue::fake();
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'turn', 'stop', 'interrupt')->andReturnNull();
    $fakes['concurrency']->shouldReceive('heldCount')->andReturn(0);
    [$jane, $priya] = [User::factory()->create(['name' => 'Jane Cooper']), User::factory()->create(['name' => 'Priya Shah'])];
    $account = ClaudeAccount::factory()->create();
    $parent = Thread::factory()->create(['title' => 'Add team invites', 'claude_account_id' => $account->id, 'created_by_user_id' => $jane->id, 'owner_user_id' => $jane->id]);
    YakTask::factory()->create(['thread_id' => $parent->id, 'status' => TaskStatus::Success, 'started_by_user_id' => $jane->id]);
    $child = function (string $name, TaskStatus $status, TurnState $turn) use ($parent, $account, $jane): Thread {
        Repository::factory()->create(['slug' => "acme/{$name}", 'is_active' => true]);
        $child = Thread::factory()->child($parent)->create(['name' => $name, 'title' => "Build the {$name} part of the team invites", 'repo' => "acme/{$name}", 'kind' => ThreadKind::Implement, 'claude_account_id' => $account->id, 'brief' => "Build the {$name}."]);
        ThreadRepository::factory()->create(['thread_id' => $child->id, 'repo' => $child->repo]);
        $task = YakTask::factory()->create(['thread_id' => $child->id, 'repo' => $child->repo, 'status' => $status, 'started_by_user_id' => $jane->id]);
        TaskRun::factory()->create(['thread_id' => $child->id, 'yak_task_id' => $task->id, 'turn_state' => $turn, 'started_at' => now()->subMinutes(9), 'finished_at' => now()->subMinutes(4)]);

        return $child;
    };
    $website = $child('website', $websiteStatus, TurnState::Completed);
    $website->forceFill(['result_summary' => 'The form is there.', 'open_questions' => [['id' => 'q1', 'userId' => $jane->id, 'runId' => null, 'questions' => [['text' => 'Show the form on every plan?', 'options' => ['Yes', 'No']]]]]])->save();

    foreach ([$jane, $priya] as $person) {
        app(ThreadParticipants::class)->record($parent, $person);
    }

    $docs = $child('docs', TaskStatus::Failed, TurnState::Failed);
    StackThreadMessage::factory()->create(['root_thread_id' => $parent->id, 'from_thread_id' => $docs->id, 'to_thread_id' => $parent->id, 'kind' => StackThreadMessageKind::Failure, 'text' => 'The link checker found 3 broken links.', 'delivered_at' => now()]);

    return [$jane, $priya, $parent, $website, $docs];
}

/** What the board, the Work list, the sidebar and, when it is open, the page beside the thread say about the sub-thread. */
function saidAbout(Thread $child): string
{
    return <<<JS
        (() => {
            const said = (root, selector) => root?.querySelector(selector)?.textContent.replace(/[,:]/g, '').trim().toLowerCase() ?? null;
            const frame = document.querySelector('[data-testid="sub-thread-frame"]')?.contentDocument;
            return {
                board: said(document, '[data-testid="board-row-{$child->public_id}"] [data-testid="board-row-toggle"] .sr-only'),
                work: said(document, '[data-testid="work-row-{$child->public_id}"] button .sr-only'),
                sidebar: said(document, '[data-testid="thread-title-{$child->public_id}"] .sr-only'),
                frame: said(frame, '[data-testid="sibling-tab-{$child->public_id}"] .sr-only'),
            };
        })()
    JS;
}

/**
 * Waits until each of these places shows the sub-thread and says the word.
 *
 * @param  list<string>  $places
 */
function expectAllSay(mixed $page, Thread $child, string $word, array $places): void
{
    $said = '(({ ' . implode(', ', $places) . ' }) => ({ ' . implode(', ', $places) . ' }))(' . saidAbout($child) . ')';
    $expected = array_fill_keys($places, $word);

    expect(settledWithin($page, "JSON.stringify({$said}) === " . json_encode(json_encode($expected)), $said))->toBe($expected);
}

/** Like `settled()`, for a change that another page or a poll brings. */
function settledWithin(mixed $page, string $ready, string $result): mixed
{
    return $page->script("(async () => { for (let attempt = 0; attempt < 200 && !({$ready}); attempt++) { await new Promise((resolve) => setTimeout(resolve, 100)); } return {$result}; })()");
}

it('says the same about a sub-thread in every place after an answer and after another try', function () {
    [$jane, , $parent, $website, $docs] = familyOfTwoPeople();
    $this->actingAs($jane);

    $page = visit(route('threads.show', $parent))->resize(1440, 900);
    waitUntilPresent($page, '[data-testid="work-row-' . $website->public_id . '"]');
    expectAllSay($page, $website, 'asks you', ['board', 'work', 'sidebar']);
    expectAllSay($page, $docs, 'failed', ['board', 'work', 'sidebar']);

    $page->click('[data-testid="open-question"] button:has-text("Yes")');
    waitUntilPresent($page, '[data-testid="open-question"]', false);
    expectAllSay($page, $website, 'working', ['board', 'work', 'sidebar']);

    $page->click('[data-testid="work-row-' . $docs->public_id . '"] button');
    waitUntilPresent($page, '[data-testid="sub-thread-frame"]');
    expectAllSay($page, $docs, 'failed', ['board', 'work', 'sidebar', 'frame']);

    $page->click('[data-testid="board-row-' . $docs->public_id . '"] [data-testid="board-try-again"]');
    expectAllSay($page, $docs, 'working', ['board', 'work', 'sidebar', 'frame']);
    expectAllSay($page, $website, 'working', ['board', 'work', 'sidebar', 'frame']);
    $page->assertNoJavaScriptErrors();
});

it('brings an answer and a merge to the page of the other person, with the name', function () {
    needRealtimeBundle();
    useThrowawayRedis();
    $reverb = useRealtimeReverb();

    try {
        [$jane, $priya, $parent, $website, $docs] = familyOfTwoPeople();
        $pullRequest = fn (Thread $child) => $child->repositories()->sole();
        app(ThreadPullRequestSync::class)->recordOpened($pullRequest($website), 77, 'https://github.com/acme/website/pull/77', 'Build the website part');
        $url = "/threads/{$parent->public_id}";
        // Both pages ask the test's own process, which answers as the person who signed in last, so their thread lists are not compared after that.
        $janePage = joinAs($jane, $url);
        $janePage->assertSeeIn('[data-testid="open-question"]', 'Show the form on every plan?');
        expectAllSay($janePage, $website, 'asks you', ['board', 'work', 'sidebar']);
        $janePage->assertSeeIn('[data-testid="thread-status-pill"]', '1 question');

        $priyaPage = joinAs($priya, $url);
        expectAllSay($priyaPage, $website, 'asks jane', ['board', 'work', 'sidebar']);
        // The question is for Jane, so it is no request to Priya in the header either.
        $priyaPage->assertSeeIn('[data-testid="thread-status-pill"]', '1 failed')
            ->assertSeeIn('[data-testid="open-question-from"]', 'asks Jane');

        $priyaPage->click('[data-testid="open-question"] button:has-text("Yes")');
        waitUntilPresent($priyaPage, '[data-testid="open-question"]', false);
        waitUntilPresent($janePage, '[data-testid="open-question"]', false);
        waitUntilSeen($janePage, "Priya answered Website's question for Jane");
        expectAllSay($janePage, $website, 'working', ['board', 'work']);
        expect($website->fresh()->open_questions)->toBeNull();

        // The page beside the thread is the one of another sub-thread, and its tabs hear about the merge too.
        $janePage->click('[data-testid="work-row-' . $docs->public_id . '"] button');
        waitUntilPresent($janePage, '[data-testid="sub-thread-frame"]');
        expectAllSay($janePage, $website, 'working', ['board', 'work', 'frame']);

        $website->runs()->latest('id')->first()->forceFill(['turn_state' => TurnState::Completed, 'finished_at' => now()])->save();
        app(ThreadPullRequestSync::class)->recordOutcome($pullRequest($website)->refresh(), merged: true);

        expectAllSay($janePage, $website, 'merged', ['board', 'work', 'frame']);
        expectAllSay($priyaPage, $website, 'merged', ['board', 'work']);
        $janePage->assertNoJavaScriptErrors();
        $priyaPage->assertNoJavaScriptErrors();
    } finally {
        proc_terminate($reverb);
        stopThrowawayRedis();
    }
});
