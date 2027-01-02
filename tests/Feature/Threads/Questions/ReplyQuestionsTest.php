<?php

use App\Ai\Agents\OpenQuestionsAgent;
use App\DataTransferObjects\ClarificationQuestion;
use App\DataTransferObjects\ThreadMessageInput;
use App\DataTransferObjects\ThreadMessageResult;
use App\Enums\ThreadListFilter;
use App\Enums\TurnState;
use App\Events\TurnCompleted;
use App\Exceptions\ThreadActionRefused;
use App\Http\Resources\Redesign\ThreadOpenQuestionsData;
use App\Http\Resources\ThreadMessagesData;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\OpenQuestions\ThreadOpenQuestions;
use App\Services\Threads\ThreadAccess;
use App\Services\Threads\ThreadList;
use App\Services\Threads\ThreadMessageSender;
use App\Services\Threads\ThreadParticipants;
use App\Services\Threads\ThreadQueue;
use App\Services\Threads\ThreadShowChanged;
use App\Services\Threads\ThreadTurns;
use Laravel\Ai\Ai;
use Mockery\MockInterface;

const REPLY_QUESTION = [['text' => 'Use the new endpoint?', 'options' => ['New endpoint', 'Old endpoint']]];

it('makes a card for the asker after a turn whose reply ends in a question, without holding the queue', function () {
    modelFindsQuestions(REPLY_QUESTION);
    [$thread, $task] = replyingThread();
    [$asker, $other] = User::factory()->count(2)->create();

    expect(ThreadOpenQuestionsData::for($thread, $asker))->toBe([]);

    event(new TurnCompleted(finishedReply($thread, $task, $asker)));
    $thread = $thread->fresh();
    $card = ThreadOpenQuestionsData::for($thread, $asker)[0];
    $reason = function (User $user) use ($thread) {
        $list = ThreadList::for($user, ThreadListFilter::Everyone, withReviewCount: false);

        return collect([...$list['needsYou'], ...$list['threads']])->firstWhere('id', $thread->public_id)['needsYouReason'] ?? null;
    };

    expect($card)->toMatchArray(['kind' => 'reply', 'threadId' => $thread->public_id, 'from' => null, 'canAnswer' => true])
        ->and($card['questions'])->toBe(REPLY_QUESTION)
        ->and(app(ThreadQueue::class)->isPaused($thread))->toBeFalse()
        ->and($thread->blocked_reason)->toBeNull()
        ->and($reason($asker))->toBe('question')
        ->and($reason($other))->not->toBe('question');
    OpenQuestionsAgent::assertPrompted(fn ($prompt): bool => str_contains((string) $prompt->prompt, 'new endpoint or keep'));

    app(ThreadOpenQuestions::class)->answeredInPrompt($thread, $other);
    expect($thread->fresh()->open_questions)->toHaveCount(1);

    app(ThreadOpenQuestions::class)->answeredInPrompt($thread->fresh(), $asker);
    expect($thread->fresh()->open_questions)->toBeNull();
});

it('asks the owner what the turn of a person who handed the thread on asks, and keeps their card after a turn that asks nothing', function () {
    modelFindsQuestions(REPLY_QUESTION);
    [$starter, $owner] = User::factory()->count(2)->create();
    [$thread, $task] = replyingThread(Thread::factory()->create(['created_by_user_id' => $starter->id, 'owner_user_id' => $starter->id]));
    $run = finishedReply($thread, $task, $starter);
    $run->load('thread');
    // The handover comes after the turn was read, as it can while the model reads the reply.
    Thread::query()->whereKey($thread->id)->update(['owner_user_id' => $owner->id, 'former_owner_ids' => json_encode([$starter->id])]);

    app(ThreadOpenQuestions::class)->refresh($run);

    expect(array_column($thread->fresh()->open_questions, 'userId'))->toBe([$owner->id]);

    app(ThreadOpenQuestions::class)->refresh(finishedReply($thread, $task, $starter, 'All done.'));
    expect($thread->fresh()->open_questions)->toHaveCount(1);

    app(ThreadOpenQuestions::class)->refresh(finishedReply($thread, $task, $owner, 'All done.'));
    expect($thread->fresh()->open_questions)->toBeNull();
});

it('keeps the card from a turn of the owner when a turn of a former owner asks something, and replaces the former owner\'s own', function () {
    modelFindsQuestions(REPLY_QUESTION);
    [$starter, $owner] = User::factory()->count(2)->create();
    [$thread, $task] = replyingThread(Thread::factory()->create(['created_by_user_id' => $starter->id, 'owner_user_id' => $owner->id, 'former_owner_ids' => [$starter->id]]));
    $ask = function (User $person) use ($thread, $task): int {
        $run = finishedReply($thread, $task, $person);
        app(ThreadOpenQuestions::class)->refresh($run);

        return $run->id;
    };

    $ofOwner = $ask($owner);
    $ask($starter);
    $latest = $ask($starter);

    expect(array_map(fn (array $entry): array => [$entry['userId'], $entry['runId']], $thread->fresh()->open_questions))->toBe([[$owner->id, $ofOwner], [$owner->id, $latest]]);
});

it('makes no card without a question mark, a found question or with a live question in the turn', function () {
    modelFindsQuestions(REPLY_QUESTION);
    [$thread, $task] = replyingThread();
    $asker = User::factory()->create();
    $refresh = fn (TaskRun $run) => app(ThreadOpenQuestions::class)->refresh($run);

    $refresh(finishedReply($thread, $task, $asker, 'All done. The tests pass.'));

    expect($thread->fresh()->open_questions)->toBeNull();
    OpenQuestionsAgent::assertNeverPrompted();

    modelFindsQuestions([]);
    $refresh(finishedReply($thread, $task, $asker));

    expect($thread->fresh()->open_questions)->toBeNull();

    modelFindsQuestions(REPLY_QUESTION);
    $task->recordClarificationRound([new ClarificationQuestion('q', 'Pick', 'Which?', [['label' => 'A', 'description' => ''], ['label' => 'B', 'description' => '']])], '', ['live' => true, 'runner_question_id' => 'q1']);
    $refresh(finishedReply($thread, $task, $asker));

    expect($thread->fresh()->open_questions)->toBeNull();
});

it('sends the answers as that person\'s message with a card, and keeps the card when sending is refused', function () {
    modelFindsQuestions([...REPLY_QUESTION, ['text' => 'Who updates the docs?', 'options' => ['I do', 'Yak does']]]);
    [$thread, $task, $asker] = askedReply();
    $sent = [];
    $isRefused = true;
    $this->mock(ThreadMessageSender::class)->shouldReceive('send')->twice()->andReturnUsing(function (Thread $to, User $user, ThreadMessageInput $input) use (&$sent, &$isRefused): ThreadMessageResult {
        if ($isRefused) {
            throw ThreadActionRefused::because('x', 'Not now.');
        }

        $sent = [$to->id, $user->id, $input];

        return new ThreadMessageResult('sent', null, null);
    });
    $answer = fn () => $this->actingAs($asker)->postJson(route('threads.open-questions.answer', $thread), ['answers' => ['Old endpoint', 'What do you mean?']]);

    $answer()->assertStatus(422);
    expect($thread->fresh()->open_questions)->toHaveCount(1);

    $isRefused = false;
    $answer()->assertOk();

    $option = fn (string $label, bool $chosen): array => ['label' => $label, 'description' => null, 'chosen' => $chosen];
    expect($thread->fresh()->open_questions)->toBeNull()
        ->and($sent[0])->toBe($thread->id)
        ->and($sent[1])->toBe($asker->id)
        ->and($sent[2]->text)->toBe("**Use the new endpoint?**\nOld endpoint\n\n**Who updates the docs?**\nWhat do you mean?")
        ->and($sent[2]->answeredQuestions)->toBe([
            'questions' => [
                ['header' => '', 'question' => 'Use the new endpoint?', 'options' => [$option('New endpoint', false), $option('Old endpoint', true)], 'other' => null, 'skipped' => false],
                ['header' => '', 'question' => 'Who updates the docs?', 'options' => [$option('I do', false), $option('Yak does', false)], 'other' => 'What do you mean?', 'skipped' => false],
            ],
            'note' => null, 'leftToClaude' => false, 'cancelled' => false,
        ]);
});

it('sends one message when a second answer arrives while the first is being sent', function () {
    modelFindsQuestions(REPLY_QUESTION);
    [$thread, , $asker] = askedReply();
    $sent = 0;
    $this->mock(ThreadMessageSender::class)->shouldReceive('send')->andReturnUsing(function () use ($thread, $asker, &$sent): ThreadMessageResult {
        $sent++;
        app(ThreadOpenQuestions::class)->answer($thread, $asker, ['Other']);

        return new ThreadMessageResult('sent', null, null);
    });

    $this->actingAs($asker)->postJson(route('threads.open-questions.answer', $thread), ['answers' => ['New endpoint']])->assertOk();

    expect($sent)->toBe(1)
        ->and($thread->fresh()->open_questions)->toBeNull();
});

it('removes the card on Not now', function () {
    modelFindsQuestions(REPLY_QUESTION);
    [$thread, , $asker] = askedReply();

    $this->actingAs($asker)->deleteJson(route('threads.open-questions.dismiss', $thread))->assertOk();

    expect($thread->fresh()->open_questions)->toBeNull()
        ->and(ThreadOpenQuestionsData::for($thread->fresh(), $asker))->toBe([]);
});

it('sends a late answer to the thread as a message and says who came first', function () {
    modelFindsQuestions(REPLY_QUESTION);
    [$root, $child, $jane, $priya, $sent] = askedSubThread();
    $sam = User::factory()->create(['name' => 'Sam Lee']);
    $id = $child->fresh()->open_questions[0]['id'];
    $questions = app(ThreadOpenQuestions::class);

    $first = $questions->answer($child, $priya, ['New endpoint'], $id);

    expect($first)->toBe(['isSent' => true, 'message' => 'Sent.'])
        ->and(recordedActions($root))->toBe([['question.answered', 'Priya Shah']]);

    // The page of Jane still shows the card, and Priya presses the button a second time.
    $late = $questions->answer($child, $jane, ['Old endpoint'], $id);
    $again = $questions->answer($child, $priya, ['New endpoint'], $id);
    $questions->dismiss($child, $sam, $id);

    expect($late['message'])->toBe('Priya answered first. Yak got your answer as a message.')
        ->and($again)->toBe(['isSent' => true, 'message' => 'Sent.'])
        ->and($sent->getArrayCopy())->toBe([[$child->id, 'Priya Shah', 'New endpoint'], [$child->id, 'Jane Cooper', "**Use the new endpoint?**\nOld endpoint"]])
        ->and(recordedActions($root))->toBe([['question.answered', 'Priya Shah']]);
});

it('sends an answer that comes after Not now and names who put the question away', function () {
    modelFindsQuestions(REPLY_QUESTION);
    [$root, $child, $jane, $priya, $sent] = askedSubThread();
    $id = $child->fresh()->open_questions[0]['id'];
    $keyOfMain = ThreadShowChanged::key($root->id);

    $this->actingAs($priya)->deleteJson(route('threads.open-questions.dismiss', $child), ['id' => $id])->assertOk();

    expect(ThreadShowChanged::key($root->id))->not->toBe($keyOfMain)
        ->and(recordedActions($root))->toBe([['question.put_away', 'Priya Shah']]);

    $this->actingAs($jane)->postJson(route('threads.open-questions.answer', $child), ['id' => $id, 'answers' => ['New endpoint']])
        ->assertOk()->assertJsonPath('message', 'Priya put this question away. Yak got your answer as a message.');

    expect($sent->getArrayCopy())->toBe([[$child->id, 'Jane Cooper', "**Use the new endpoint?**\nNew endpoint"]]);
});

it('keeps the end of a question with the thread that asked it', function () {
    modelFindsQuestions(REPLY_QUESTION);
    [, $child, $jane, $priya, $sent] = askedSubThread();
    $id = $child->fresh()->open_questions[0]['id'];
    app(ThreadOpenQuestions::class)->dismiss($child, $priya, $id);
    $other = Thread::factory()->create();

    $this->actingAs($jane)->postJson(route('threads.open-questions.answer', $other), ['id' => $id, 'answers' => ['New endpoint']])
        ->assertOk()->assertJsonPath('message', 'This question was closed already. Yak got your answer as a message.');

    expect($sent->getArrayCopy())->toBe([[$other->id, 'Jane Cooper', 'New endpoint']]);
});

it('keeps one card for each person: a new turn replaces it and other turns leave it', function () {
    [$thread, $task] = replyingThread();
    [$asker, $other] = User::factory()->count(2)->create();
    $refresh = fn (TaskRun $run) => app(ThreadOpenQuestions::class)->refresh($run);
    $cards = fn () => collect($thread->fresh()->open_questions);
    $yaksOwn = function () use ($thread, $task): TaskRun {
        $recording = finishedReply($thread, $task, null, 'Recorded the walkthrough.');
        ThreadTurnMessage::query()->where('task_run_id', $recording->id)->update(['source' => 'system', 'intent' => 'record_walkthrough', 'author_name' => null]);

        return $recording;
    };

    modelFindsQuestions(REPLY_QUESTION);
    $refresh(finishedReply($thread, $task, $asker));
    $refresh(finishedReply($thread, $task, $other));
    $firstId = $cards()->firstWhere('userId', $asker->id)['id'];

    modelFindsQuestions([['text' => 'Ship it?', 'options' => ['Yes', 'No']]]);
    $refresh(finishedReply($thread, $task, $asker, 'Ready. Ship it?'));
    $refresh($yaksOwn());

    expect($cards())->toHaveCount(2)
        ->and($cards()->firstWhere('userId', $asker->id)['id'])->not->toBe($firstId)
        ->and($cards()->firstWhere('userId', $asker->id)['questions'][0]['text'])->toBe('Ship it?')
        ->and($cards()->firstWhere('userId', $other->id)['questions'])->toBe(REPLY_QUESTION);

    modelFindsQuestions([]);
    $refresh(finishedReply($thread, $task, $asker, 'Done?'));

    expect($cards()->pluck('userId')->all())->toBe([$other->id]);

    // A sender without an account asks beside the person, also while another turn of that person runs.
    $fromSlack = finishedReply($thread, $task, null, 'Done. Should it run every day?');
    ThreadTurnMessage::query()->where('task_run_id', $fromSlack->id)->update(['source' => 'slack', 'author_name' => 'Elena Costa']);
    finishedReply($thread, $task, $other)->forceFill(['turn_state' => TurnState::Running])->save();
    modelFindsQuestions([['text' => 'Should it run every day?', 'options' => ['Yes', 'No']]]);
    $refresh($fromSlack);
    $refresh($yaksOwn());

    expect($cards())->toHaveCount(2)
        ->and($cards()->firstWhere('userId', $other->id)['questions'])->toBe(REPLY_QUESTION)
        ->and($cards()->firstWhere('userId', null)['questions'][0]['text'])->toBe('Should it run every day?');
});

it('shows the question of a sub-thread on the main thread until it is answered', function () {
    modelFindsQuestions(REPLY_QUESTION);
    [$root, $child, $asker] = askedSubThread();

    $card = ThreadOpenQuestionsData::for($root->fresh(), $asker)[0];
    expect($card)->toMatchArray(['id' => $child->fresh()->open_questions[0]['id'], 'kind' => 'sub_thread', 'threadId' => $child->public_id, 'from' => 'website', 'canAnswer' => true]);

    app(ThreadOpenQuestions::class)->answer($child, $asker, ['Old endpoint']);

    expect(ThreadOpenQuestionsData::for($root->fresh(), $asker))->toBe([]);
});

it('keeps the card of an answer that waits behind a running turn, and nobody edits its text', function () {
    [$thread] = replyingThread();
    $asker = User::factory()->create();
    $card = ['questions' => [['header' => '', 'question' => 'Use the new endpoint?', 'options' => [], 'other' => 'Yes', 'skipped' => false]], 'note' => null, 'leftToClaude' => false, 'cancelled' => false];

    $message = app(ThreadTurns::class)->steer($thread, 'Yes', $asker, null, source: 'thread', isQueueOnly: true, answeredQuestions: $card);

    $shown = collect(ThreadMessagesData::for($thread->fresh(), $asker))->firstWhere('uuid', $message->uuid);
    expect($shown['answeredQuestions'])->toBe($card)
        ->and($shown['canEditText'])->toBeFalse();
});

function modelFindsQuestions(array $questions): void
{
    config(['yak.threads.find_open_questions' => true]);
    Ai::fakeAgent(OpenQuestionsAgent::class, array_fill(0, 5, ['questions' => $questions]));
}

/**
 * @return array{0: Thread, 1: YakTask}
 */
function replyingThread(?Thread $thread = null): array
{
    $thread ??= Thread::factory()->create();

    return [$thread, YakTask::factory()->create(['thread_id' => $thread->id])];
}

function finishedReply(Thread $thread, YakTask $task, ?User $author, string $text = "I checked both options.\n\nShould I use the new endpoint or keep the old one?"): TaskRun
{
    $run = TaskRun::factory()->create([
        'yak_task_id' => $task->id,
        'thread_id' => $thread->id,
        'turn_state' => TurnState::Completed,
        'last_result_event' => ['type' => 'result', 'result' => $text],
        'started_at' => now()->subMinute(),
    ]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'author_user_id' => $author?->id]);

    return $run;
}

/**
 * A thread whose card for one person is there.
 *
 * @return array{0: Thread, 1: YakTask, 2: User}
 */
function askedReply(): array
{
    [$thread, $task] = replyingThread();
    $asker = User::factory()->create();
    app(ThreadOpenQuestions::class)->refresh(finishedReply($thread, $task, $asker));

    return [$thread, $task, $asker];
}

/**
 * A sub-thread that asks Jane, who takes part in the main thread. Messages sent are collected instead of delivered.
 *
 * @return array{0: Thread, 1: Thread, 2: User, 3: User, 4: ArrayObject<int, array{int, string, string}>}
 */
function askedSubThread(): array
{
    $root = Thread::factory()->create(['name' => 'main']);
    [$child, $task] = replyingThread(Thread::factory()->child($root)->create(['name' => 'website']));
    $jane = User::factory()->create(['name' => 'Jane Cooper']);
    $priya = User::factory()->create(['name' => 'Priya Shah']);
    app(ThreadOpenQuestions::class)->refresh(finishedReply($child, $task, $jane));
    app(ThreadParticipants::class)->record($root, $jane, now());
    $sent = new ArrayObject;
    test()->mock(ThreadMessageSender::class, function (MockInterface $sender) use ($sent): void {
        $sender->shouldReceive('send')->andReturnUsing(function (Thread $to, User $user, ThreadMessageInput $input) use ($sent): ThreadMessageResult {
            $sent[] = [$to->id, $user->name, $input->text];

            return new ThreadMessageResult('sent', null, null);
        });
    });

    return [$root, $child, $jane, $priya, $sent];
}

/**
 * The actions the page of the thread shows, as kind and first person.
 *
 * @return list<array{0: string, 1: string}>
 */
function recordedActions(Thread $thread): array
{
    return ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'action')->orderBy('id')->get()
        ->map(fn (ThreadEvent $event): array => [$event->payload['kind'], $event->payload['actor']['name']])->all();
}

it("takes the viewer's own card first, names only other people and offers no answer to who may not drive", function () {
    [$thread] = replyingThread();
    $jane = User::factory()->create(['name' => 'Jane Cooper']);
    $priya = User::factory()->create(['name' => 'Priya Shah']);
    $entry = fn (string $id, User $asked): array => ['id' => $id, 'userId' => $asked->id, 'runId' => null, 'questions' => REPLY_QUESTION];
    $thread->forceFill(['open_questions' => [$entry('for-jane', $jane), $entry('for-priya', $priya)]])->save();
    $this->mock(ThreadMessageSender::class)->shouldReceive('send')->once()->andReturn(new ThreadMessageResult('sent', null, null));

    expect(array_column(ThreadOpenQuestionsData::for($thread, $priya), 'forName'))->toBe(['Jane', null]);

    $this->actingAs($priya)->postJson(route('threads.open-questions.answer', $thread), ['answers' => ['Old endpoint']])->assertOk();

    expect(array_column($thread->fresh()->open_questions, 'id'))->toBe(['for-jane']);

    $this->partialMock(ThreadAccess::class, fn ($mock) => $mock->shouldReceive('canDrive')->andReturnFalse());

    expect(ThreadOpenQuestionsData::for($thread->fresh(), $priya)[0]['canAnswer'])->toBeFalse();
});
