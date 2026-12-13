<?php

use App\DataTransferObjects\ThreadMessageInput;
use App\DataTransferObjects\ThreadMessageResult;
use App\Enums\TurnMessageState;
use App\Enums\TurnState;
use App\Exceptions\ThreadActionRefused;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\ThreadView;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\ThreadEventPublisher;
use App\Services\Threads\ThreadMessageSender;
use Illuminate\Support\Str;

require_once __DIR__ . '/../Support/App/AppEmbedHelpers.php';

const FOLD_STEPS = '[data-testid="thread-steps"]';
const FOLD_STEPS_TOGGLE = '[data-testid="thread-steps-toggle"]';
const FOLD_REPLY = '[data-testid="thread-folded-reply"]';
const FOLD_QUESTION = '[data-testid="open-question"]';

/**
 * A finished turn: the request, some short words, the steps, and a reply.
 */
function foldingTurn(Thread $thread, User $user, string $request, string $reply, int $steps = 6, TurnState $state = TurnState::Completed): TaskRun
{
    $events = app(ThreadEventPublisher::class);
    $task = $thread->tasks()->first() ?? YakTask::factory()->create(['thread_id' => $thread->id, 'description' => $request, 'started_by_user_id' => $user->id]);
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => $state, 'started_at' => now()->subMinutes(5), 'finished_at' => now()]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'state' => TurnMessageState::Completed, 'text' => $request, 'author_user_id' => $user->id, 'author_name' => $user->name]);
    $events->append($thread->id, 'turn', ['turnId' => $run->id, 'state' => 'running']);
    $events->append($thread->id, 'entry', ['role' => 'assistant', 'messageId' => "lead{$run->id}", 'blocks' => [['type' => 'text', 'text' => "First I read the code of turn {$run->id}."]]]);

    foreach (range(1, $steps) as $index) {
        $name = $index % 2 === 0 ? 'Read' : 'Bash';
        $events->append($thread->id, 'entry', ['role' => 'assistant', 'messageId' => "m{$run->id}-{$index}", 'blocks' => [['type' => 'tool_use', 'id' => "t{$run->id}-{$index}", 'name' => $name, 'input' => $name === 'Read' ? ['file_path' => "app/File{$index}.php"] : ['command' => "echo {$index}"]]]]);
        $events->append($thread->id, 'entry', ['role' => 'tool_result', 'toolUseId' => "t{$run->id}-{$index}", 'isError' => false, 'text' => 'ok']);
    }

    $events->append($thread->id, 'entry', ['role' => 'assistant', 'messageId' => "reply{$run->id}", 'blocks' => [['type' => 'text', 'text' => $reply, 'html' => '<p>' . str_replace("\n\n", '</p><p>', $reply) . '</p>']]]);
    $events->append($thread->id, 'turn', ['turnId' => $run->id, 'state' => $state->value]);

    return $run;
}

function longReply(string $conclusion): string
{
    return $conclusion . "\n\n" . implode("\n\n", array_fill(0, 12, 'The importer reads the whole file before it writes the first row, so a large file fills the memory of the job.'));
}

/**
 * Two finished turns with long replies in a thread of `$user`.
 */
function foldingThread(User $user): Thread
{
    $thread = Thread::factory()->create(['created_by_user_id' => $user->id, 'owner_user_id' => $user->id, 'title' => 'Fix the importer']);
    foldingTurn($thread, $user, 'Why did the import stop?', longReply('The import ran out of memory on the largest file.'));
    foldingTurn($thread, $user, 'What should we change?', longReply('Read the file in chunks of 5,000 rows.'));

    return $thread->refresh();
}

function hasRead(Thread $thread, User $user, ?int $sequence = null): void
{
    ThreadView::query()->updateOrCreate(['thread_id' => $thread->id, 'user_id' => $user->id], ['last_seen_at' => now()->subHour(), 'last_read_sequence' => $sequence ?? $thread->refresh()->event_sequence]);
}

/**
 * @param  list<array{text: string, options: list<string>}>  $questions
 */
function openQuestion(Thread $thread, User $user, array $questions): void
{
    $thread->forceFill(['open_questions' => [['id' => (string) Str::ulid(), 'userId' => $user->id, 'runId' => null, 'questions' => $questions]]])->save();
}

/**
 * Clicks the element twice, so its message or line opens and folds again, and says after each click how far that message
 * moved on the screen: at once, and after the follow of new content has resumed.
 */
function movedByClicks(mixed $page, string $selector): mixed
{
    $quoted = json_encode($selector, JSON_THROW_ON_ERROR);

    return $page->script("(async () => {
        const pause = (time) => new Promise((resolve) => setTimeout(resolve, time));
        const boxOf = () => document.querySelector('[data-measured]') ?? document.getElementById(id);
        const box = document.querySelector({$quoted}).closest('[id^=\"message-\"], [data-testid=\"thread-steps\"]');
        const id = box.id;
        if (id === '') { box.setAttribute('data-measured', ''); }
        const before = box.getBoundingClientRect().top;
        const moves = [];
        for (let click = 0; click < 2; click++) {
            boxOf().querySelector('button').click();
            await pause(100);
            moves.push(Math.round(Math.abs(boxOf().getBoundingClientRect().top - before)));
            await pause(1300);
            moves.push(Math.round(Math.abs(boxOf().getBoundingClientRect().top - before)));
        }
        return moves;
    })()");
}

beforeEach(function () {
    $this->user = User::factory()->create(['name' => 'Jane Cooper']);
    $this->actingAs($this->user);
});

it('shows a first visit in full, and folds the steps and the older replies once they are read', function () {
    $thread = foldingThread($this->user);

    $page = visit("/threads/{$thread->public_id}");
    waitUntilSeen($page, 'Read the file in chunks');
    $page->assertMissing(FOLD_STEPS)->assertMissing(FOLD_REPLY)->assertMissing('[data-testid="thread-reply-more"]');

    hasRead($thread, $this->user);
    $page = visit("/threads/{$thread->public_id}");
    waitUntilPresent($page, FOLD_STEPS);

    $page->assertCount(FOLD_STEPS, 2)
        ->assertSeeIn(FOLD_STEPS . ' >> nth=0', 'Ran 3 commands, read 3 files')
        ->assertSeeIn(FOLD_STEPS . ' >> nth=0', '6 steps')
        ->assertDontSee('First I read the code')
        ->assertCount(FOLD_REPLY, 1)
        ->assertSeeIn(FOLD_REPLY, 'The import ran out of memory on the largest file.')
        ->assertSeeIn('[data-testid="thread-claude-message"]', 'Read the file in chunks of 5,000 rows.')
        ->assertDontSee('fills the memory of the job')
        ->assertSee('Why did the import stop?')
        ->click('[data-testid="thread-reply-more"]')
        ->assertSee('fills the memory of the job')
        ->assertSeeIn('[data-testid="thread-reply-more"]', 'Show less')
        ->assertNoJavaScriptErrors();
});

it('opens the steps and the short words of a turn, and folds them again', function () {
    $thread = foldingThread($this->user);
    hasRead($thread, $this->user);

    $page = visit("/threads/{$thread->public_id}");
    waitUntilPresent($page, FOLD_STEPS);

    $page->assertAttribute(FOLD_STEPS_TOGGLE . ' >> nth=0', 'aria-expanded', 'false')
        ->click(FOLD_STEPS_TOGGLE . ' >> nth=0')
        ->assertAttribute(FOLD_STEPS_TOGGLE . ' >> nth=0', 'aria-expanded', 'true')
        ->assertSeeIn('[data-testid="thread-steps-words"]', 'First I read the code of turn')
        ->assertCount('[data-testid="thread-steps-body"] [data-testid="step-row"]', 6)
        ->assertVisible('[data-testid="thread-steps-body"] [data-testid="run-log-button"]')
        ->click(FOLD_STEPS_TOGGLE . ' >> nth=0')
        ->assertMissing('[data-testid="thread-steps-body"]')
        ->assertNoJavaScriptErrors();
});

it('keeps a message where it is on the screen when it opens or folds, also at the end of the conversation', function (string $selector) {
    $thread = foldingThread($this->user);
    hasRead($thread, $this->user);

    $page = visit("/threads/{$thread->public_id}")->resize(1200, 560);
    waitUntilPresent($page, $selector);
    $page->wait(0.5)->script("document.querySelector('{$selector}').scrollIntoView({ block: 'nearest' })");
    $page->wait(0.3);

    expect(movedByClicks($page, $selector))->toBe([0, 0, 0, 0]);
})->with([
    'the steps of a turn' => ['[data-testid="thread-steps-toggle"]'],
    'the newest reply' => ['[data-testid="thread-reply-more"]'],
    'an older reply' => ['[data-testid="thread-folded-reply"] button'],
]);

it('leaves everything after the last visit open', function () {
    $thread = foldingThread($this->user);
    $thread->forceFill(['shared_work_started_at' => now()->subHour()])->save();
    hasRead($thread, $this->user, (int) $thread->event_sequence);
    foldingTurn($thread, $this->user, 'And the test?', longReply('The test covers a file of 310 MB.'));

    $page = visit("/threads/{$thread->public_id}");
    waitUntilPresent($page, FOLD_STEPS);

    $page->assertCount(FOLD_STEPS, 2)
        ->assertPresent('#thread-unread-line')
        ->assertSee('The test covers a file of 310 MB.')
        ->assertSee('fills the memory of the job')
        ->assertNoJavaScriptErrors();
    expect($page->script('(() => { const line = document.getElementById("thread-unread-line"); return [...document.querySelectorAll(\'' . FOLD_STEPS . ', ' . FOLD_REPLY . '\')].every((fold) => (fold.compareDocumentPosition(line) & Node.DOCUMENT_POSITION_FOLLOWING) !== 0); })()'))->toBeTrue();
});

it('opens the folded message that a link names', function () {
    $thread = foldingThread($this->user);
    hasRead($thread, $this->user);
    $first = TaskRun::query()->where('thread_id', $thread->id)->orderBy('id')->firstOrFail();

    $page = visit("/threads/{$thread->public_id}");
    waitUntilPresent($page, FOLD_REPLY);
    $page->script("location.hash = 'message-reply{$first->id}:0'; true");
    waitUntilPresent($page, '[data-testid="thread-reply-fold"]');

    $page->assertMissing(FOLD_REPLY)->assertCount(FOLD_STEPS, 2);

    $page->script("location.hash = 'message-lead{$first->id}:0'; true");
    $page->refresh();
    waitUntilPresent($page, '[data-testid="thread-steps-words"]');
    $page->assertSeeIn('[data-testid="thread-steps-words"]', "First I read the code of turn {$first->id}.")->assertNoJavaScriptErrors();
});

it('shows what went to and came from the sub-threads as lines', function () {
    $thread = foldingThread($this->user);
    $events = app(ThreadEventPublisher::class);
    $line = fn (string $name, string $direction, string $kind, string $text): array => ['threadId' => 'abcd1234', 'name' => $name, 'direction' => $direction, 'kind' => $kind, 'text' => $text, 'at' => now()->toIso8601String(), 'seconds' => null];
    $events->append($thread->id, 'stack.message', $line('website', 'sent', 'brief', 'Replace the links to the removed page.'));
    $events->append($thread->id, 'stack.message', $line('docs', 'sent', 'brief', 'Add the country coverage.'));
    $events->append($thread->id, 'stack.message', $line('website', 'received', 'question', 'Which page replaces it?'));

    $page = visit("/threads/{$thread->public_id}");
    waitUntilPresent($page, '[data-testid="stack-message"]');

    $page->assertCount('[data-testid="stack-message"]', 2)
        ->assertSeeIn('[data-testid="stack-message"] >> nth=0', 'Started 2 sub-threads: Website and Docs')
        ->assertSeeIn('[data-testid="stack-message"] >> nth=1', 'Website asks: Which page replaces it?')
        ->click('[data-testid="stack-message-toggle"] >> nth=0')
        ->assertSeeIn('[data-testid="stack-message"] >> nth=0', 'Add the country coverage.')
        ->assertNoJavaScriptErrors();
});

it('answers the question of a reply with one click', function () {
    $thread = foldingThread($this->user);
    openQuestion($thread, $this->user, [['text' => 'Should I also change the export?', 'options' => ['Yes, change it', 'No']]]);
    $this->mock(ThreadMessageSender::class)->shouldReceive('send')->once()->withArgs(fn (Thread $sent, User $by, ThreadMessageInput $input): bool => $sent->is($thread) && $by->is($this->user) && $input->text === 'Yes, change it')->andReturn(new ThreadMessageResult('sent', null, null));

    $page = visit("/threads/{$thread->public_id}");
    waitUntilPresent($page, FOLD_QUESTION);

    $page->assertSeeIn(FOLD_QUESTION, 'Yak asks')
        ->assertDontSeeIn(FOLD_QUESTION, 'Anyone here can answer')
        ->assertSeeIn(FOLD_QUESTION, 'Should I also change the export?')
        ->click('[data-testid="open-question-option"] >> nth=0');
    waitUntilPresent($page, FOLD_QUESTION, false);

    $page->assertNoJavaScriptErrors();
    expect($thread->fresh()->open_questions)->toBeNull();
});

it('asks several questions one at a time and takes own words', function () {
    $thread = foldingThread($this->user);
    openQuestion($thread, $this->user, [['text' => 'Should I also change the export?', 'options' => ['Yes', 'No']], ['text' => 'Which size should the test use?', 'options' => ['310 MB', '1 GB']]]);
    $this->mock(ThreadMessageSender::class)->shouldReceive('send')->once()->withArgs(fn (Thread $sent, User $by, ThreadMessageInput $input): bool => $input->text === "Should I also change the export? No\nWhich size should the test use? 500 MB is enough")->andReturn(new ThreadMessageResult('sent', null, null));

    $page = visit("/threads/{$thread->public_id}");
    waitUntilPresent($page, FOLD_QUESTION);

    $page->assertSeeIn('[data-testid="open-question-position"]', '1 of 2')
        ->click('[data-testid="open-question-option"] >> nth=0')
        ->assertSeeIn(FOLD_QUESTION, 'Which size should the test use?')
        ->click('[data-testid="open-question-back"]')
        ->assertSeeIn(FOLD_QUESTION, 'Should I also change the export?')
        ->click('[data-testid="open-question-option"] >> nth=1')
        ->click('[data-testid="open-question-write"]')
        ->assertDisabled('[data-testid="open-question-send"]')
        ->fill('[data-testid="open-question-words"]', '500 MB is enough')
        ->click('[data-testid="open-question-send"]');
    waitUntilPresent($page, FOLD_QUESTION, false);

    $page->assertNoJavaScriptErrors();
});

it('puts a question away with Not now', function () {
    $thread = foldingThread($this->user);
    openQuestion($thread, $this->user, [['text' => 'Should I also change the export?', 'options' => ['Yes', 'No']]]);

    $page = visit("/threads/{$thread->public_id}");
    waitUntilPresent($page, FOLD_QUESTION);
    $page->click('[data-testid="open-question-dismiss"]');
    waitUntilPresent($page, FOLD_QUESTION, false);

    expect($thread->fresh()->open_questions)->toBeNull();
});

it('keeps the question and says why when the answer is refused', function () {
    $thread = foldingThread($this->user);
    openQuestion($thread, $this->user, [['text' => 'Should I also change the export?', 'options' => ['Yes', 'No']]]);
    $this->mock(ThreadMessageSender::class)->shouldReceive('send')->once()->andThrow(new ThreadActionRefused(ThreadActionRefused::THREAD_CLOSED, 'This thread is closed.'));

    $page = visit("/threads/{$thread->public_id}");
    waitUntilPresent($page, FOLD_QUESTION);
    $page->click('[data-testid="open-question-option"] >> nth=0');
    waitUntilPresent($page, '[data-testid="open-question-error"]');

    $page->assertSeeIn('[data-testid="open-question-error"]', 'This thread is closed.')
        ->assertSeeIn(FOLD_QUESTION, 'Should I also change the export?')
        ->assertEnabled('[data-testid="open-question-option"] >> nth=0');
});

it('answers the question of a sub-thread on the main thread', function () {
    $thread = foldingThread($this->user);
    $thread->forceFill(['shared_work_started_at' => now()])->save();
    $child = Thread::factory()->child($thread)->create(['title' => 'Replace the invite links', 'name' => 'website', 'created_by_user_id' => $this->user->id]);
    openQuestion($thread, $this->user, [['text' => 'Should I also change the export?', 'options' => ['Yes', 'No']]]);
    openQuestion($child, $this->user, [['text' => 'Which page replaces it?', 'options' => ['The pricing page', 'The start page']]]);
    $this->mock(ThreadMessageSender::class)->shouldReceive('send')->once()->withArgs(fn (Thread $sent): bool => $sent->is($child))->andReturn(new ThreadMessageResult('sent', null, null));

    $page = visit("/threads/{$thread->public_id}");
    waitUntilPresent($page, FOLD_QUESTION);

    $page->assertSeeIn('[data-testid="open-question-position"]', '1 of 2')
        ->click('[data-testid="open-question-next"]')
        ->assertSeeIn('[data-testid="open-question-from"]', 'Website asks. Anyone here can answer.')
        ->assertSeeIn(FOLD_QUESTION, 'Which page replaces it?')
        ->click('[data-testid="open-question-option"] >> nth=1');
    waitUntilPresent($page, '[data-testid="open-question-position"]', false);

    $page->assertSeeIn(FOLD_QUESTION, 'Should I also change the export?')->assertNoJavaScriptErrors();
    expect($child->fresh()->open_questions)->toBeNull()
        ->and($thread->fresh()->open_questions)->not->toBeNull();
});

it('folds and asks in the embedded page, and only the conversation scrolls', function () {
    [$user, , $headers] = embedPhone();
    $thread = foldingThread($user);
    hasRead($thread, $user);
    openQuestion($thread, $user, [['text' => 'Should I also change the export of the accounts that use the old address format?', 'options' => ['Yes, change it', 'No, leave the export as it is today']]]);

    $page = visitEmbedThread($thread, $headers, height: 360);
    waitUntilPresent($page, FOLD_STEPS);
    waitUntilPresent($page, FOLD_QUESTION);

    $page->assertCount(FOLD_STEPS, 2)->assertCount(FOLD_REPLY, 1);
    expect($page->script('document.documentElement.scrollWidth <= window.innerWidth && document.documentElement.scrollHeight <= window.innerHeight'))->toBeTrue();

    $page->click('[data-testid="open-question-dismiss"]');
    waitUntilPresent($page, FOLD_QUESTION, false);
    expect($thread->fresh()->open_questions)->toBeNull();
    $page->assertNoJavaScriptErrors();
});
