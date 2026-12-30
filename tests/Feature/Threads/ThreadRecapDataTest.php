<?php

use App\Enums\DecisionChoice;
use App\Enums\DecisionPick;
use App\Enums\DecisionState;
use App\Enums\TurnMessageKind;
use App\Enums\TurnState;
use App\Http\Resources\ThreadRecapData;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadComment;
use App\Models\ThreadDecision;
use App\Models\ThreadEvent;
use App\Models\ThreadNote;
use App\Models\ThreadTurnMessage;
use App\Models\ThreadView;
use App\Models\User;
use App\Models\YakTask;

require_once __DIR__ . '/../../Support/RecapHelpers.php';

/*
 * The recap is built from stored records, so these tests store them. ThreadRecapPageTest covers that real turns,
 * queued messages and replies store records the recap reads right.
 */

/** Priya left at event 10 of a shared thread that is now at event 100. */
beforeEach(function () {
    $this->priya = User::factory()->create(['name' => 'Priya Nair']);
    $this->jonas = User::factory()->create(['name' => 'Jonas Lund']);
    $this->thread = Thread::factory()->create(['shared_work_started_at' => now(), 'event_sequence' => 100]);
    $this->task = YakTask::factory()->create(['thread_id' => $this->thread->id]);
    $this->runs = [];
    $this->view = ThreadView::factory()->create(['user_id' => $this->priya->id, 'thread_id' => $this->thread->id, 'last_read_sequence' => 10]);
    $this->travel(1)->minutes();
});

/** The person as a run summary names them. */
function recapPerson(User|string $person): array
{
    $name = $person instanceof User ? $person->name : $person;

    return ['id' => $person instanceof User ? $person->id : null, 'name' => $name, 'firstName' => explode(' ', $name)[0]];
}

/**
 * Stores a run with the message that asked for it and adds its summary to the runs of the thread.
 *
 * @param  array<string, mixed>  $run  columns of the run
 * @param  array<string, mixed>  $summary  keys of the summary
 */
function storedRecapRun(?User $by, string $asked = 'Change something', string $result = 'Done.', array $run = [], array $summary = []): TaskRun
{
    $test = test();
    $stored = TaskRun::factory()->create(['thread_id' => $test->thread->id, 'yak_task_id' => $test->task->id, 'turn_state' => TurnState::Completed, 'started_at' => now(), 'finished_at' => now(), 'last_result_event' => ['result' => $result], ...$run]);

    if ($by !== null) {
        storedRecapMessage($stored, $by, $asked, ['kind' => TurnMessageKind::Prompt, 'created_at' => $stored->started_at]);
    }

    $test->runs = [...$test->runs, ['runId' => (string) $stored->id, 'afterSequence' => 20 + count($test->runs) * 10, 'requester' => $by === null ? null : recapPerson($by), 'stoppedBy' => null, ...$summary]];

    return $stored;
}

/** @param  array<string, mixed>  $columns */
function storedRecapMessage(TaskRun $run, ?User $by, string $text, array $columns = []): ThreadTurnMessage
{
    return ThreadTurnMessage::factory()->steer()->create(['task_run_id' => $run->id, 'text' => $text, 'author_user_id' => $by?->id, 'author_name' => $by?->name, 'created_at' => now(), ...$columns]);
}

function storedRecapComment(User $by, string $html, int $sequence): void
{
    $thread = test()->thread;
    $thread->forceFill(['first_comment_at' => now()])->save();
    ThreadComment::factory()->create(['thread_id' => $thread->id, 'author_user_id' => $by->id, 'author_name' => $by->name, 'event_sequence' => $sequence]);
    ThreadEvent::factory()->create(['thread_id' => $thread->id, 'sequence' => $sequence, 'type' => 'comment', 'payload' => ['author' => recapPerson($by), 'html' => $html]]);
}

function storedRecap(?User $viewer = null): ?array
{
    return ThreadRecapData::for(test()->thread->fresh(), $viewer ?? test()->priya, test()->runs);
}

it('reads nothing for a thread without shared work or an old task thread', function (array $columns) {
    $this->thread->forceFill($columns)->save();
    storedRecapRun($this->jonas);

    [$recap, $queries] = countingQueries(fn () => ThreadRecapData::for($this->thread, $this->priya, $this->runs));

    expect($recap)->toBeNull()->and($queries)->toBe(0);
})->with(['one person' => [['shared_work_started_at' => null]], 'legacy' => [['is_legacy' => true]]]);

it('builds nothing after one query when nothing happened since the person left', function () {
    $this->thread->forceFill(['event_sequence' => 10])->save();
    storedRecapRun($this->jonas);

    [$recap, $queries] = countingQueries(fn () => ThreadRecapData::for($this->thread, $this->priya, $this->runs));

    expect($recap)->toBeNull()->and($queries)->toBe(1);
});

it("lists a request another person made with Claude's closing line", function () {
    storedRecapRun($this->jonas, result: "I renamed the column.\n\nThe Won column is now Closed.");

    $recap = storedRecap();

    expect($recap['items'])->toHaveCount(1)
        ->and($recap['items'][0]['kind'])->toBe('request')
        ->and($recap['items'][0]['person']['id'])->toBe($this->jonas->id)
        ->and($recap['items'][0]['text'])->toBe('asked for “Change something”. Yak: “The Won column is now Closed.”')
        ->and($recap['since'])->toBe($this->view->last_seen_at->toIso8601String())
        ->and($recap['afterSequence'])->toBe(10)
        ->and($recap['hasEarlier'])->toBeFalse();
});

it('says what was asked: the first line, cut at 80 characters, never the Yak line', function () {
    $long = 'Sort the cards by next step and show the owner on every card so that nobody has to open one to see who has it';
    storedRecapRun($this->jonas, "[Yak: request from Jonas Lund]\n{$long}\nA second line.", 'Sorted.');

    expect(storedRecap()['items'][0]['text'])->toBe('asked for “' . mb_substr($long, 0, 79) . '…”. Yak: “Sorted.”');
});

it('says how a request that did not complete stands', function (TurnState $state, string $text) {
    storedRecapRun($this->jonas, 'Keep the Lost column', run: ['turn_state' => $state]);

    expect(storedRecap()['items'])->toHaveCount(1)
        ->and(storedRecap()['items'][0]['text'])->toBe("asked for “Keep the Lost column”. {$text}");
})->with([
    'failed' => [TurnState::Failed, 'The turn failed.'],
    'running' => [TurnState::Running, 'Yak is working on it.'],
    'stopped by nobody known' => [TurnState::Interrupted, 'Stopped.'],
]);

it('names who stopped it', function () {
    storedRecapRun($this->jonas, 'Keep the Lost column', run: ['turn_state' => TurnState::Interrupted], summary: ['stoppedBy' => recapPerson($this->priya)]);
    $elena = User::factory()->create();

    expect(storedRecap($elena)['items'][0]['text'])->toBe('asked for “Keep the Lost column”. Stopped by Priya.')
        ->and(storedRecap()['items'][0]['text'])->toBe('asked for “Keep the Lost column”. Stopped by you.');
});

it("lists the viewer's own request that finished while they were away", function () {
    storedRecapRun($this->priya, result: 'The footer is fixed.');

    expect(storedRecap()['items'])->toHaveCount(1)
        ->and(storedRecap()['items'][0]['person']['id'])->toBe($this->priya->id);
});

it('lists a request only when it started or ended after the viewer left', function () {
    $before = $this->view->last_seen_at->subMinute();
    // Its summary reaches past the position, but it started and ended before Priya left.
    storedRecapRun($this->priya, 'Old request', run: ['started_at' => $before, 'finished_at' => $before]);

    expect(storedRecap())->toBeNull();

    // A run before this one ended ahead of the position, so only its end says that it is news.
    $this->runs = [['runId' => '0', 'afterSequence' => 9, 'requester' => null, 'stoppedBy' => null]];
    storedRecapRun($this->jonas, 'Began before she left', 'Ended after.', run: ['started_at' => $before]);

    expect(array_column(storedRecap()['items'], 'text'))->toBe(['asked for “Began before she left”. Yak: “Ended after.”']);

    // The run before ends at the position, so this one started after it.
    $this->runs = [['runId' => '0', 'afterSequence' => 10, 'requester' => null, 'stoppedBy' => null]];
    storedRecapRun($this->jonas, 'Still running', run: ['started_at' => $before, 'finished_at' => null, 'turn_state' => TurnState::Running]);

    expect(array_column(storedRecap()['items'], 'text'))->toBe(['asked for “Still running”. Yak is working on it.']);
});

it("lists others' comments with a plain excerpt and never the viewer's own", function () {
    storedRecapComment($this->priya, '<p>My own thought</p>', 11);

    expect(storedRecap())->toBeNull();

    storedRecapComment($this->jonas, '<p><strong>Keep</strong> the Lost column<br>second line</p>', 12);
    $items = storedRecap()['items'];

    expect($items)->toHaveCount(1)
        ->and($items[0]['kind'])->toBe('comment')
        ->and($items[0]['text'])->toBe('commented: “Keep the Lost column”')
        ->and($items[0]['person'])->toEqual(recapPerson($this->jonas));
});

it('keeps the newest eight in time order and says more happened', function () {
    foreach (range(1, 6) as $number) {
        storedRecapRun($this->jonas, result: "Result {$number}.");
        $this->travel(1)->minutes();

        if ($number <= 5) {
            storedRecapComment($this->jonas, "Comment {$number}", $number * 10 + 15);
            $this->travel(1)->minutes();
        }
    }

    $recap = storedRecap();

    expect(array_column($recap['items'], 'kind'))->toBe(['comment', 'request', 'comment', 'request', 'comment', 'request', 'comment', 'request'])
        ->and($recap['items'][0]['text'])->toBe('commented: “Comment 2”')
        ->and($recap['items'][7]['text'])->toBe('asked for “Change something”. Yak: “Result 6.”')
        ->and($recap['hasEarlier'])->toBeTrue();
});

it('lists a finished request before the comments stored at the same moment', function () {
    storedRecapComment($this->jonas, 'First', 11);
    storedRecapRun($this->jonas);

    expect(array_column(storedRecap()['items'], 'kind'))->toBe(['request', 'comment']);
});

it('catches up a person who never opened the thread', function () {
    storedRecapComment($this->jonas, 'Welcome', 11);

    $recap = storedRecap(User::factory()->create());

    expect($recap['since'])->toBeNull()
        ->and($recap['afterSequence'])->toBeNull()
        ->and($recap['items'])->toHaveCount(1);
});

it('places an old seen row by its time', function () {
    ThreadEvent::factory()->create(['thread_id' => $this->thread->id, 'sequence' => 11, 'created_at' => $this->view->last_seen_at]);
    storedRecapComment($this->jonas, 'After she looked', 12);
    $this->view->forceFill(['last_read_sequence' => null])->save();
    $this->thread->refresh();

    [$recap, $queries] = countingQueries(fn () => ThreadRecapData::for($this->thread, $this->priya, []));

    expect($recap['afterSequence'])->toBe(11)
        ->and(array_column($recap['items'], 'text'))->toBe(['commented: “After she looked”'])
        ->and($queries)->toBeLessThanOrEqual(4);
});

it('gives the person their own words when a CI failure joined their turn', function () {
    $run = storedRecapRun($this->jonas, 'Keep the Lost column', 'The Lost column stays.');
    storedRecapMessage($run, null, "CI failed on the lint job\nSee the log.", ['source' => 'ci']);

    expect(storedRecap()['items'])->toHaveCount(1)
        ->and(storedRecap()['items'][0]['text'])->toBe('asked for “Keep the Lost column”. Yak: “The Lost column stays.”');
});

it('lists steers and late replies of others as their own messages', function () {
    $elena = User::factory()->create(['name' => 'Elena Costa']);
    $run = storedRecapRun($this->jonas, 'Keep the Lost column', 'The Lost column stays.');
    storedRecapMessage($run, $elena, "Also fix the footer\nThanks");
    storedRecapMessage($run, $this->priya, 'My own steer');
    storedRecapMessage($run, $elena, 'Card steer', ['note_set' => ['notes' => []]]);
    storedRecapMessage($run, $elena, 'CI failed', ['source' => 'ci']);
    $this->travel(5)->seconds();
    storedRecapMessage($run, $this->jonas, 'Try again', ['kind' => TurnMessageKind::Prompt]);

    $messages = collect(storedRecap()['items'])->where('kind', 'message')->values();

    expect($messages->pluck('text')->all())->toBe(['wrote: “Also fix the footer”', 'wrote: “Try again”'])
        ->and($messages[0]['person']['id'])->toBe($elena->id);
});

it("never shows the requester's own late retry as what the run was asked", function () {
    $run = storedRecapRun($this->jonas, '', run: ['turn_state' => TurnState::Failed]);
    $this->travel(5)->seconds();
    storedRecapMessage($run, $this->jonas, 'Try again');

    expect(collect(storedRecap()['items'])->firstWhere('kind', 'request')['text'])->toBe('asked. The turn failed.');
});

it('takes a message as what the run was asked only when an outside sender has the same name and channel', function (string $name, string $source) {
    $run = storedRecapRun(null);
    storedRecapMessage($run, null, '', ['kind' => TurnMessageKind::Prompt, 'author_name' => 'Sam', 'source' => 'linear']);
    storedRecapMessage($run, null, 'Also the footer', ['author_name' => $name, 'source' => $source]);

    expect(collect(storedRecap()['items'])->pluck('text')->all())->toContain('wrote: “Also the footer”');
})->with(['another channel' => ['Sam', 'slack'], 'another name' => ['Alex', 'linear']]);

it('gives an outside sender the words of their own prompt, with their stored name and no id', function () {
    $run = storedRecapRun(null, result: 'The footer is fixed.', summary: ['requester' => recapPerson('Sam Example')]);
    storedRecapMessage($run, null, 'Fix the footer', ['kind' => TurnMessageKind::Prompt, 'author_name' => 'Sam Example', 'source' => 'slack']);

    $items = storedRecap()['items'];

    expect($items)->toHaveCount(1)
        ->and($items[0]['person']['id'])->toBeNull()
        ->and($items[0]['person']['name'])->toBe('Sam Example')
        ->and($items[0]['text'])->toBe('asked for “Fix the footer”. Yak: “The footer is fixed.”');
});

it('names Claude for its own follow-up and skips one without a closing line', function () {
    $followUp = storedRecapRun(null, result: 'Agent B finished too.');

    expect(storedRecap()['items'][0]['person'])->toBeNull()
        ->and(storedRecap()['items'][0]['text'])->toBe('followed up: “Agent B finished too.”');

    $followUp->forceFill(['last_result_event' => ['result' => '']])->save();

    expect(storedRecap())->toBeNull();
});

it('says what happened to a decision', function (array $columns, ?string $who, string $text) {
    $elena = User::factory()->create(['name' => 'Elena Costa']);
    $sam = User::factory()->create(['name' => 'Sam Example']);
    $columns = array_map(fn (mixed $value): mixed => $value === 'sam' ? $sam->id : $value, $columns);
    ThreadDecision::factory()->create(['thread_id' => $this->thread->id, 'event_sequence' => 11, ...$columns]);

    $items = storedRecap($elena)['items'];

    expect($items)->toHaveCount(1)
        ->and($items[0]['kind'])->toBe('decision')
        ->and($items[0]['person']['name'] ?? null)->toBe($who)
        ->and($items[0]['text'])->toBe($text);
})->with([
    'raised by a person' => [['raised_by_name' => 'Sam Example', 'raised_by_user_id' => 'sam'], 'Sam Example', "raised a decision: Jonas's request would undo Priya's."],
    'raised by Claude' => [[], null, "raised a decision: Jonas's request would undo Priya's."],
    'settled' => [['state' => DecisionState::Settled, 'choice' => DecisionChoice::First, 'decided_by_user_id' => 'sam'], 'Sam Example', "chose Priya's first."],
    'waiting for a pick' => [['state' => DecisionState::Variants, 'choice' => DecisionChoice::Both], null, 'is waiting for a pick: variant A for Priya, B for Jonas.'],
    'picked' => [['state' => DecisionState::Settled, 'pick' => DecisionPick::B, 'picked_by_user_id' => 'sam'], 'Sam Example', 'picked B.'],
    'mixed' => [['state' => DecisionState::Settled, 'pick' => DecisionPick::Mix, 'picked_by_user_id' => 'sam'], 'Sam Example', 'asked for a mix of the two variants.'],
    'withdrawn' => [['state' => DecisionState::Withdrawn, 'withdrawn_by_user_id' => 'sam'], 'Sam Example', "withdrew the decision: Jonas's request would undo Priya's."],
    'withdrawn by a deleted account' => [['state' => DecisionState::Withdrawn], null, "withdrew the decision: Jonas's request would undo Priya's."],
]);

it('builds the recap in a fixed number of queries', function () {
    $sequence = 11;
    $add = function (int $count) use (&$sequence): int {
        foreach (range(1, $count) as $number) {
            storedRecapRun($this->jonas);
            $author = User::factory()->create();
            storedRecapComment($author, "Comment {$number}", $sequence++);
            ThreadNote::factory()->create(['thread_id' => $this->thread->id, 'author_user_id' => $author->id, 'number' => $sequence, 'event_sequence' => $sequence++]);
            ThreadDecision::factory()->create(['thread_id' => $this->thread->id, 'event_sequence' => $sequence++]);
        }

        $this->thread->forceFill(['last_note_number' => $sequence])->save();
        $this->thread->refresh();

        [$recap, $queries] = countingQueries(fn () => ThreadRecapData::for($this->thread, $this->priya, $this->runs));

        expect($recap)->not->toBeNull();

        return $queries;
    };

    $small = $add(1);
    $large = $add(3);

    expect($large)->toBe($small)->and($large)->toBeLessThanOrEqual(7);
});
