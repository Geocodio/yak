<?php

use App\Enums\RunnerState;
use App\Enums\StopKind;
use App\Enums\TaskStatus;
use App\Enums\TurnMessageState;
use App\Models\TaskAttachment;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\ThreadParticipant;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\ThreadEventProjector;
use App\Services\Threads\ThreadEventPublisher;
use App\Services\Threads\ThreadParticipants;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Storage;

/**
 * The pure merge is exposed as window.__mergeConversation for these checks.
 */
function threadMergeScript(string $messages, string $readUuids, string $items, string $readSequences = '{}'): string
{
    return "JSON.stringify(window.__mergeConversation({$messages}, {$readUuids}, {$items}, {$readSequences}).map(e => e.type === 'person' ? e.message.uuid + (e.pending ? '?' : '') : e.item.key))";
}

function threadMergePage(): mixed
{
    test()->actingAs(User::factory()->create());
    $thread = Thread::factory()->create();

    return visit("/threads/{$thread->public_id}");
}

$person = "{id:'m-a', uuid:'a', text:'a', authorName:'Ana', authorInitials:'A', model:null, state:'pending', sentAt:'2026-01-01T00:00:00Z', readAfterSequence:null, attachmentIds:[]}";
$event = fn (int $n) => "{kind:'text', key:'i{$n}', sequence:{$n}, role:'assistant', text:'t'}";

it('never renders a message twice when the same uuid is replayed', function () use ($person) {
    threadMergePage()->assertScript(threadMergeScript("[{$person},{$person}]", "['a','a','a']", '[]'), '["a"]');
});

it('keeps a message read once it was read', function () use ($person) {
    $script = "(() => { const track = window.__createReadTracker(); const messages = [{$person}]; track(['a']); const afterReplay = track([]); return JSON.stringify(window.__mergeConversation(messages, afterReplay, []).map(e => e.message.uuid + (e.pending ? '?' : ''))); })()";
    threadMergePage()->assertScript($script, '["a"]');
});

it('replays the full history after reconnect without duplicates', function () use ($event) {
    $items = '[' . implode(',', array_map($event, [1, 2, 3, 4, 5, 1, 2, 3, 4, 5])) . ']';
    threadMergePage()->assertScript(threadMergeScript('[]', '[]', $items), '["i1","i2","i3","i4","i5"]');
});

it('places a read message at readAfterSequence and a live read one after the answer', function () use ($person, $event) {
    $anchored = str_replace(["state:'pending'", 'readAfterSequence:null'], ["state:'read'", 'readAfterSequence:2'], $person);
    $live = str_replace(["'a'", "'m-a'"], ["'b'", "'m-b'"], $person);
    $items = '[' . implode(',', array_map($event, [1, 2, 3])) . ']';
    threadMergePage()->assertScript(threadMergeScript("[{$anchored},{$live}]", "['b']", $items), '["i1","i2","a","i3","b"]');
});

it('places a message anchored between two items before the next item', function () use ($person, $event) {
    $anchored = str_replace(["state:'pending'", 'readAfterSequence:null'], ["state:'read'", 'readAfterSequence:12'], $person);
    $items = '[' . implode(',', array_map($event, [9, 15])) . ']';
    threadMergePage()->assertScript(threadMergeScript("[{$anchored}]", '[]', $items), '["i9","a","i15"]');
});

it('keeps the person\'s messages in send order when an earlier one was read later', function () use ($person, $event) {
    $first = str_replace(["state:'pending'", 'readAfterSequence:null'], ["state:'read'", 'readAfterSequence:3'], $person);
    $second = str_replace(["'a'", "'m-a'", '00:00:00Z', "state:'pending'", 'readAfterSequence:null'], ["'b'", "'m-b'", '00:00:30Z', "state:'read'", 'readAfterSequence:1'], $person);
    $items = '[' . implode(',', array_map($event, [1, 2, 3])) . ']';
    threadMergePage()->assertScript(threadMergeScript("[{$first},{$second}]", '[]', $items), '["i1","a","b","i2","i3"]');
});

it('places a live read message where Claude read it', function () use ($person, $event) {
    $items = '[' . implode(',', array_map($event, [1, 2, 3])) . ']';
    threadMergePage()->assertScript(threadMergeScript("[{$person}]", "['a']", $items, '{a: 2}'), '["i1","i2","a","i3"]');
});

it('keeps a second result in the same turn', function () {
    $results = "[{kind:'result', key:'result:4', sequence:4, role:'assistant', text:'one'}, {kind:'result', key:'result:7', sequence:7, role:'assistant', text:'two'}]";
    threadMergePage()->assertScript(threadMergeScript('[]', '[]', $results), '["result:4","result:7"]');
});

it('keeps an unread message greyed at the end', function () use ($person, $event) {
    threadMergePage()->assertScript(threadMergeScript("[{$person}]", '[]', '[' . $event(1) . ']'), '["i1","a?"]');
});

it('shows a message sent while Claude works greyed', function () {
    $user = User::factory()->create();
    $thread = Thread::factory()->create(['created_by_user_id' => $user->id]);
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'description' => 'Fix the bug']);
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => 'running']);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'state' => TurnMessageState::Queued]);
    $this->actingAs($user);

    visit("/threads/{$thread->public_id}")
        ->assertVisible('[data-testid="thread-message-pending"]')
        ->assertSeeIn('[data-testid="thread-message-pending"]', 'Not read yet')
        ->assertScript("getComputedStyle(document.querySelector('[data-testid=\"thread-message-pending\"]')).opacity", '1')
        ->assertSeeIn('[data-testid="thread-queued"]', 'Queued. Claude picks this up next.')
        ->assertNoJavaScriptErrors();
});

it('shows Claude thinking once it read the message and before its first step', function () {
    $user = User::factory()->create();
    $thread = Thread::factory()->create(['created_by_user_id' => $user->id]);
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'description' => 'Fix the bug']);
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => 'running']);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'state' => TurnMessageState::Started]);
    $this->actingAs($user);

    visit("/threads/{$thread->public_id}")
        ->assertSeeIn('[data-testid="thread-thinking"]', 'Thinking…')
        ->assertMissing('[data-testid="thread-queued"]')
        ->assertNoJavaScriptErrors();
});

it('renders step rows with a chevron, the title block and the model chip', function () {
    $user = User::factory()->create();
    $thread = Thread::factory()->create(['created_by_user_id' => $user->id, 'title' => 'Fix the login redirect']);
    $publisher = app(ThreadEventPublisher::class);
    $publisher->append($thread->id, 'entry', ['role' => 'system', 'subtype' => 'init', 'model' => 'claude-sonnet-5-5']);
    $publisher->append($thread->id, 'entry', ['role' => 'assistant', 'messageId' => 'm1', 'blocks' => [['type' => 'tool_use', 'id' => 't1', 'name' => 'Read', 'input' => []], ['type' => 'tool_use', 'id' => 't2', 'name' => 'Read', 'input' => []], ['type' => 'text', 'text' => 'Done reading']]]);
    $publisher->append($thread->id, 'entry', ['role' => 'tool_result', 'toolUseId' => 't1', 'isError' => false, 'text' => 'file']);
    $publisher->append($thread->id, 'entry', ['role' => 'tool_result', 'toolUseId' => 't2', 'isError' => false, 'text' => 'file']);
    $this->actingAs($user);

    visit("/threads/{$thread->public_id}")->wait(1)
        ->assertSeeIn('[data-testid="thread-title"]', 'Fix the login redirect')
        ->assertMissing('[data-testid="thread-title-block"]')
        ->assertVisible('[data-testid="thread-tool-activity"] [data-testid="step-group"] > summary > .activity-chevron')
        ->assertSeeIn('[data-testid="thread-model-chip"]', 'Sonnet 5.5')
        ->assertNoJavaScriptErrors();
});

it('folds consecutive single-command messages into one group and shows a lone command as a row', function () {
    $user = User::factory()->create();
    $thread = Thread::factory()->create(['created_by_user_id' => $user->id]);
    $publisher = app(ThreadEventPublisher::class);

    foreach (range(1, 5) as $n) {
        $publisher->append($thread->id, 'entry', ['role' => 'assistant', 'messageId' => "m{$n}", 'blocks' => [['type' => 'text', 'text' => ''], ['type' => 'tool_use', 'id' => "t{$n}", 'name' => 'Bash', 'input' => ['command' => "echo {$n}"]]]]);
        $publisher->append($thread->id, 'entry', ['role' => 'tool_result', 'toolUseId' => "t{$n}", 'isError' => false, 'text' => 'ok']);
    }

    $publisher->append($thread->id, 'entry', ['role' => 'assistant', 'messageId' => 'm6', 'blocks' => [['type' => 'text', 'text' => 'Checked everything']]]);
    $publisher->append($thread->id, 'entry', ['role' => 'assistant', 'messageId' => 'm7', 'blocks' => [['type' => 'tool_use', 'id' => 't7', 'name' => 'Bash', 'input' => ['command' => 'echo lone']]]]);
    $publisher->append($thread->id, 'entry', ['role' => 'tool_result', 'toolUseId' => 't7', 'isError' => false, 'text' => 'ok']);
    $this->actingAs($user);

    $page = visit("/threads/{$thread->public_id}")->wait(1)
        ->assertSee('Ran 5 commands')
        ->assertDontSee('Ran 1 command');

    expect($page->script("document.querySelectorAll('[data-testid=\"step-group\"]').length"))->toBe(1)
        ->and($page->script("document.querySelectorAll('[data-testid=\"thread-claude-message\"]').length"))->toBe(1)
        ->and($page->script("[...document.querySelectorAll('[data-testid=\"step-row\"]')].filter(row => !row.closest('[data-testid=\"step-group\"]')).length"))->toBe(1);

    $page->assertNoJavaScriptErrors();
});

test('the phone Chat tab shows an activity dot only while Claude is busy', function () {
    $this->actingAs(User::factory()->create());
    $busy = Thread::factory()->create(['runner_state' => RunnerState::Busy]);
    $idle = Thread::factory()->create(['runner_state' => RunnerState::Idle]);

    visit(route('threads.show', $busy))->on()->mobile()
        ->assertPresent('[data-testid="thread-phone-tab-chat-dot"]')
        ->assertNoJavaScriptErrors();

    visit(route('threads.show', $idle))->on()->mobile()
        ->assertPresent('[data-testid="thread-phone-tabs"]')
        ->assertMissing('[data-testid="thread-phone-tab-chat-dot"]');
});

it('shows the first message attachment, rendered markdown, the summary once and the model label', function () {
    Storage::fake('artifacts');
    $user = User::factory()->create();
    $thread = Thread::factory()->create(['created_by_user_id' => $user->id, 'title' => 'Fix the tooltip']);
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'description' => 'Fix this tooltip [Image #1]']);
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => 'completed']);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'state' => TurnMessageState::Completed]);
    $attachment = TaskAttachment::factory()->create(['yak_task_id' => $task->id, 'original_name' => 'bug.png', 'reference' => 'Image #1']);
    Storage::disk('artifacts')->put($attachment->disk_path, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='));

    $projector = app(ThreadEventProjector::class);
    $publisher = app(ThreadEventPublisher::class);
    $summary = "## Summary\n\nFixed the `tooltip` overlay.";
    $lines = [
        ['type' => 'system', 'subtype' => 'init', 'model' => 'claude-sonnet-5-5'],
        ['type' => 'assistant', 'message' => ['id' => 'm1', 'content' => [['type' => 'text', 'text' => $summary]]]],
        ['type' => 'result', 'subtype' => 'success', 'result' => $summary],
    ];

    foreach ($lines as $line) {
        foreach ($projector->project($line) as $event) {
            $publisher->append($thread->id, $event['type'], $event['data']);
        }
    }

    $this->actingAs($user);

    visit("/threads/{$thread->public_id}")->wait(1)
        ->assertVisible("[data-testid=\"sent-attachment-{$attachment->id}\"] img")
        ->assertPresent('[data-testid="thread-claude-message"] h2')
        ->assertSeeIn('[data-testid="thread-claude-message"] h2', 'Summary')
        ->assertScript("document.querySelectorAll('[data-testid=\"thread-claude-message\"]').length", 1)
        ->assertSeeIn('[data-testid="thread-model-chip"]', 'Sonnet 5.5')
        ->assertNoJavaScriptErrors();
});

it('opens a long thread with tall late-loading media at the newest entry', function () {
    Storage::fake('artifacts');
    $user = User::factory()->create();
    $thread = Thread::factory()->create(['created_by_user_id' => $user->id]);
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'description' => 'Look at the long page']);
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => 'completed']);
    $image = imagecreatetruecolor(600, 1400);
    ob_start();
    imagepng($image);
    $png = (string) ob_get_clean();

    foreach (range(1, 40) as $number) {
        $message = ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'state' => TurnMessageState::Completed, 'text' => "Message {$number}\n\n" . str_repeat("A line of text.\n\n", 3)]);
        $attachment = TaskAttachment::factory()->create(['yak_task_id' => $task->id, 'thread_turn_message_id' => $message->id, 'original_name' => "shot-{$number}.png"]);
        Storage::disk('artifacts')->put($attachment->disk_path, $png);
    }

    $this->actingAs($user);

    visit("/threads/{$thread->public_id}")->wait(2)
        ->assertScript("(() => { const box = document.querySelector('[data-testid=\"thread-conversation-scroller\"]'); return box.scrollHeight - box.scrollTop - box.clientHeight < 80; })()", true)
        ->assertMissing('[data-testid="thread-jump-to-newest"]')
        ->assertNoJavaScriptErrors();
});

it('keeps following when content keeps growing between frames', function () {
    $user = User::factory()->create();
    $thread = Thread::factory()->create(['created_by_user_id' => $user->id]);
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'description' => 'Short request']);
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => 'completed']);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'state' => TurnMessageState::Completed, 'text' => 'Hello']);
    $this->actingAs($user);

    // Late media grows the page in a task after the follow already pinned the bottom, as an image load does.
    $grow = <<<'JS'
    (() => {
        const inner = document.querySelector('[data-testid="thread-conversation-scroller"]').firstElementChild;
        const append = () => { const block = document.createElement('div'); block.style.height = '600px'; inner.appendChild(block); };
        let rounds = 0;
        new ResizeObserver(() => { if (rounds++ < 4) { setTimeout(append, 0); } }).observe(inner);
        append();
    })()
    JS;

    $page = visit("/threads/{$thread->public_id}")->wait(1);
    $page->script($grow);
    $page->wait(1)
        ->assertScript("(() => { const box = document.querySelector('[data-testid=\"thread-conversation-scroller\"]'); return box.scrollHeight - box.scrollTop - box.clientHeight < 80; })()", true)
        ->assertMissing('[data-testid="thread-jump-to-newest"]');
});

it('lets a reader scroll up a little from the bottom without snapping back', function () {
    $user = User::factory()->create();
    $thread = Thread::factory()->create(['created_by_user_id' => $user->id]);
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'description' => 'A long talk']);
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => 'completed']);

    foreach (range(1, 30) as $number) {
        ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'state' => TurnMessageState::Completed, 'text' => "Message {$number}\n\n" . str_repeat("A line of text.\n\n", 3)]);
    }

    $this->actingAs($user);

    // A trackpad scroll: the browser has already moved the view when the wheel handler runs, and the scroll event follows.
    $nudgeUp = <<<'JS'
    (() => {
        const box = document.querySelector('[data-testid="thread-conversation-scroller"]');
        box.scrollTop -= 30;
        box.dispatchEvent(new WheelEvent('wheel', { deltaY: -30 }));
    })()
    JS;
    $distance = "(() => { const box = document.querySelector('[data-testid=\"thread-conversation-scroller\"]'); return Math.round(box.scrollHeight - box.scrollTop - box.clientHeight); })()";

    $page = visit("/threads/{$thread->public_id}")->wait(2);
    expect($page->script($distance))->toBeLessThan(2);

    $page->script($nudgeUp);
    $page->wait(0.5);

    expect($page->script($distance))->toBeGreaterThanOrEqual(28);
});

/**
 * A script listing the chips under $selector as "for Jonas": the label and the first name, without the avatar.
 */
function chipTexts(string $selector): string
{
    return "JSON.stringify(Array.from(document.querySelectorAll('{$selector} [data-testid=person-chip]')).map(chip => Array.from(chip.children).slice(1).map(part => part.textContent).join(' ')))";
}

/**
 * A run for $requester in a thread that $sharedWorkStartedAt makes shared (or leaves with one person), with
 * $replies Claude text replies. Everyone given has a participant position, so the person colours show.
 *
 * @param  array<string, mixed>  $runAttributes
 * @param  array<string, mixed>  $taskAttributes
 */
function threadWithFinishedRun(User $viewer, ?User $requester, ?CarbonInterface $sharedWorkStartedAt, array $runAttributes = [], int $replies = 1, ?User $steerer = null, array $taskAttributes = []): Thread
{
    $thread = Thread::factory()->create(['created_by_user_id' => $viewer->id, 'owner_user_id' => $viewer->id, 'shared_work_started_at' => $sharedWorkStartedAt]);
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'description' => 'Fix the login redirect', 'author_name' => $requester?->name, ...$taskAttributes]);
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => 'completed', 'started_at' => now(), ...$runAttributes]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'state' => TurnMessageState::Completed, 'text' => 'Fix the login redirect', 'author_user_id' => $requester?->id, 'author_name' => $requester?->name]);

    if ($steerer !== null) {
        ThreadTurnMessage::factory()->steer()->create(['task_run_id' => $run->id, 'state' => TurnMessageState::Completed, 'text' => 'Also add a test', 'author_user_id' => $steerer->id, 'author_name' => $steerer->name]);
    }

    foreach (array_filter([$requester, $steerer]) as $person) {
        app(ThreadParticipants::class)->record($thread, $person);
    }

    ThreadEvent::factory()->create(['thread_id' => $thread->id, 'sequence' => 1, 'type' => 'turn', 'payload' => ['turnId' => $run->id, 'state' => 'running']]);

    foreach (range(1, $replies) as $reply) {
        ThreadEvent::factory()->create(['thread_id' => $thread->id, 'sequence' => 1 + $reply, 'type' => 'entry', 'payload' => ['role' => 'assistant', 'messageId' => "m{$reply}", 'blocks' => [['type' => 'text', 'text' => "Reply {$reply}.", 'html' => "<p>Reply {$reply}.</p>"]]]]);
    }

    $thread->forceFill(['event_sequence' => 1 + $replies])->save();

    return $thread;
}

it('shows who Claude worked for in a shared thread', function () {
    $viewer = User::factory()->create(['name' => 'Priya Nair']);
    $thread = threadWithFinishedRun($viewer, User::factory()->create(['name' => 'Jonas Lund']), now()->subHour(), [], 2, $viewer);
    $this->actingAs($viewer);

    visit("/threads/{$thread->public_id}")->wait(1)
        ->assertScript(chipTexts('[data-testid="run-footer"]'), '["for Jonas","steered by Priya"]')
        ->assertScript(chipTexts('[data-testid="thread-claude-message"]'), '["for Jonas","for Jonas"]')
        ->screenshot(filename: 'task-7-shared-thread')
        ->assertNoJavaScriptErrors();
});

it('shows no marks in a thread with one person', function () {
    $viewer = User::factory()->create(['name' => 'Priya Nair']);
    $thread = threadWithFinishedRun($viewer, $viewer, null);
    $this->actingAs($viewer);

    visit("/threads/{$thread->public_id}")->wait(1)
        ->assertVisible('[data-testid="run-footer"]')
        ->assertMissing('[data-testid="person-chip"]')
        ->screenshot(filename: 'task-7-solo-thread')
        ->assertNoJavaScriptErrors();
});

it('marks every reply of a shared run', function () {
    $viewer = User::factory()->create(['name' => 'Priya Nair']);
    $thread = threadWithFinishedRun($viewer, User::factory()->create(['name' => 'Jonas Lund']), now()->subHour(), [], 2);
    $this->actingAs($viewer);

    visit("/threads/{$thread->public_id}")->wait(1)
        ->assertScript(chipTexts('[data-testid="thread-claude-message"]'), '["for Jonas","for Jonas"]')
        ->assertNoJavaScriptErrors();
});

it('shows who steered a run', function () {
    $viewer = User::factory()->create(['name' => 'Jonas Lund']);
    $thread = threadWithFinishedRun($viewer, $viewer, now()->subHour(), [], 1, User::factory()->create(['name' => 'Priya Nair']));
    $this->actingAs($viewer);

    visit("/threads/{$thread->public_id}")->wait(1)
        ->assertScript(chipTexts('[data-testid="run-footer"]'), '["for Jonas","steered by Priya"]')
        ->assertNoJavaScriptErrors();
});

it('shows who Claude is working for in the rail', function () {
    $viewer = User::factory()->create(['name' => 'Priya Nair']);
    $thread = threadWithFinishedRun($viewer, User::factory()->create(['name' => 'Jonas Lund']), now()->subHour(), ['turn_state' => 'running']);
    $this->actingAs($viewer);

    visit("/threads/{$thread->public_id}")->wait(1)
        ->assertSeeIn('[data-testid="request-status-person"]', 'for Jonas')
        ->assertScript('document.querySelector(\'[data-testid="request-status"]\').textContent.replace(/\\s+/g, " ").trim()', 'Working · for Jonas')
        ->assertNoJavaScriptErrors();
});

it('shows who stopped Claude in the rail and on the run', function () {
    $viewer = User::factory()->create(['name' => 'Jonas Lund']);
    $priya = User::factory()->create(['name' => 'Priya Nair']);
    $thread = threadWithFinishedRun($viewer, $viewer, now()->subHour(), ['turn_state' => 'interrupted', 'stopped_by_user_id' => $priya->id], 1, null, ['status' => TaskStatus::Failed, 'stop_kind' => StopKind::YakStopped, 'stop_summary' => 'Stopped by Priya.']);
    $this->actingAs($viewer);

    visit("/threads/{$thread->public_id}")->wait(1)
        ->assertScript('document.querySelector(\'[data-testid="request-status"]\').textContent.replace(/\\s+/g, " ").trim()', 'Stopped · by Priya')
        ->assertScript(chipTexts('[data-testid="run-footer"]'), '["for Jonas","stopped by Priya"]')
        ->screenshot(filename: 'task-7-stopped-rail')
        ->assertNoJavaScriptErrors();
});

it('draws a visible disc for a person with no picture', function () {
    $viewer = User::factory()->create(['name' => 'Priya Nair', 'avatar_url' => null]);
    $thread = threadWithFinishedRun($viewer, $viewer, null);
    ThreadParticipant::query()->delete();
    $this->actingAs($viewer);

    visit("/threads/{$thread->public_id}")->wait(1)
        ->assertPresent('[data-testid="thread-message"] span.bg-panel-2.ring-hair')
        ->assertScript('(() => { const disc = document.querySelector(\'[data-testid="thread-message"] span.bg-panel-2.ring-hair\'); const style = getComputedStyle(disc); return style.boxShadow !== \'none\' && !style.boxShadow.includes(style.color); })()', true)
        ->assertNoJavaScriptErrors();
});

it('shows the answerer name beside the answerer picture', function () {
    $viewer = User::factory()->create(['name' => 'Priya Nair']);
    $thread = threadWithFinishedRun($viewer, $viewer, now()->subHour(), [], 1, null, ['author_name' => 'Jonas Lund']);
    $this->actingAs($viewer);

    visit("/threads/{$thread->public_id}")->wait(1)
        ->assertScript('document.querySelector(\'[data-testid="thread-message"] .font-medium.text-body\').textContent', 'Priya Nair')
        ->screenshot(filename: 'pr-b-answerer-header')
        ->assertNoJavaScriptErrors();
});
