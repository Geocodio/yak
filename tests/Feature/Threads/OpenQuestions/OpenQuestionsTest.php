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
use App\Jobs\Threads\FindOpenQuestionsJob;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\OpenQuestions\ThreadOpenQuestions;
use App\Services\Threads\ThreadList;
use App\Services\Threads\ThreadMessageSender;
use App\Services\Threads\ThreadParticipants;
use App\Services\Threads\ThreadQueue;
use App\Services\Threads\ThreadShowChanged;
use App\Services\Threads\ThreadTurns;
use Laravel\Ai\Ai;
use Mockery\MockInterface;

const ASK_TEXT = "I checked both options.\n\nShould I use the new endpoint or keep the old one?";

/**
 * @return array{0: Thread, 1: YakTask}
 */
function openQuestionsThread(?Thread $thread = null): array
{
    $thread ??= Thread::factory()->create();

    return [$thread, YakTask::factory()->create(['thread_id' => $thread->id])];
}

function completedReply(Thread $thread, YakTask $task, ?User $author, string $text = ASK_TEXT): TaskRun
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

function fakeQuestions(array $questions): void
{
    config(['yak.threads.find_open_questions' => true]);
    Ai::fakeAgent(OpenQuestionsAgent::class, array_fill(0, 5, ['questions' => $questions]));
}

const ENDPOINT_QUESTION = [['text' => 'Use the new endpoint?', 'options' => ['New endpoint', 'Old endpoint']]];

it('a reply that ends in a question makes a card after the turn', function () {
    fakeQuestions(ENDPOINT_QUESTION);
    [$thread, $task] = openQuestionsThread();
    $asker = User::factory()->create();
    $run = completedReply($thread, $task, $asker);

    event(new TurnCompleted($run));

    $card = ThreadOpenQuestionsData::for($thread->fresh(), $asker)[0];
    expect($card)->toMatchArray(['kind' => 'reply', 'threadId' => $thread->public_id, 'from' => null, 'canAnswer' => true])
        ->and($card['questions'])->toBe(ENDPOINT_QUESTION);
    OpenQuestionsAgent::assertPrompted(fn ($prompt): bool => str_contains((string) $prompt->prompt, 'new endpoint or keep'));
});

it('asks nothing of the model when the reply has no question mark near its end', function () {
    fakeQuestions(ENDPOINT_QUESTION);
    [$thread, $task] = openQuestionsThread();
    $run = completedReply($thread, $task, User::factory()->create(), 'All done. The tests pass.');

    (new FindOpenQuestionsJob($run->id))->handle(app(ThreadOpenQuestions::class));

    expect($thread->fresh()->open_questions)->toBeNull();
    OpenQuestionsAgent::assertNeverPrompted();
});

it('no card when a round is open or the reply has no question', function () {
    [$thread, $task] = openQuestionsThread();
    $asker = User::factory()->create();

    fakeQuestions([]);
    $run = completedReply($thread, $task, $asker);
    event(new TurnCompleted($run));
    expect($thread->fresh()->open_questions)->toBeNull();

    fakeQuestions(ENDPOINT_QUESTION);
    $task->recordClarificationRound([new ClarificationQuestion('q', 'Pick', 'Which?', [['label' => 'A', 'description' => ''], ['label' => 'B', 'description' => '']])], '', ['live' => true, 'runner_question_id' => 'q1']);
    event(new TurnCompleted(completedReply($thread, $task, $asker)));

    expect($thread->fresh()->open_questions)->toBeNull();
});

it('it does not block the queue', function () {
    fakeQuestions(ENDPOINT_QUESTION);
    [$thread, $task] = openQuestionsThread();
    $asker = User::factory()->create();
    event(new TurnCompleted(completedReply($thread, $task, $asker)));

    $thread = $thread->fresh();

    expect($thread->open_questions)->not->toBeNull()
        ->and(app(ThreadQueue::class)->isPaused($thread))->toBeFalse()
        ->and($thread->blocked_reason)->toBeNull();
});

it('an answer is sent as that person\'s message', function () {
    fakeQuestions(ENDPOINT_QUESTION);
    [$thread, $task] = openQuestionsThread();
    $asker = User::factory()->create();
    event(new TurnCompleted(completedReply($thread, $task, $asker)));

    $this->mock(ThreadMessageSender::class, function (MockInterface $sender) use ($thread, $asker): void {
        $sender->shouldReceive('send')->once()->withArgs(fn (Thread $sent, User $user, $input): bool => $sent->is($thread) && $user->is($asker) && $input->text === 'New endpoint')
            ->andReturn(new ThreadMessageResult('sent', null, null));
    });

    $this->actingAs($asker)->postJson(route('threads.open-questions.answer', $thread), ['answers' => ['New endpoint']])->assertOk();

    expect($thread->fresh()->open_questions)->toBeNull();
});

it('keeps the card when the answer cannot be sent', function () {
    fakeQuestions(ENDPOINT_QUESTION);
    [$thread, $task] = openQuestionsThread();
    $asker = User::factory()->create();
    event(new TurnCompleted(completedReply($thread, $task, $asker)));
    $this->mock(ThreadMessageSender::class)->shouldReceive('send')->andThrow(ThreadActionRefused::because('x', 'Not now.'));

    $this->actingAs($asker)->postJson(route('threads.open-questions.answer', $thread), ['answers' => ['New endpoint']])->assertStatus(422);

    expect($thread->fresh()->open_questions)->not->toBeNull();
});

it('sends one message when a second answer arrives while the first is being sent', function () {
    fakeQuestions(ENDPOINT_QUESTION);
    [$thread, $task] = openQuestionsThread();
    $asker = User::factory()->create();
    event(new TurnCompleted(completedReply($thread, $task, $asker)));
    $sent = 0;

    $this->mock(ThreadMessageSender::class, function (MockInterface $sender) use ($thread, $asker, &$sent): void {
        $sender->shouldReceive('send')->andReturnUsing(function () use ($thread, $asker, &$sent): ThreadMessageResult {
            $sent++;
            app(ThreadOpenQuestions::class)->answer($thread, $asker, ['Other']);

            return new ThreadMessageResult('sent', null, null);
        });
    });

    $this->actingAs($asker)->postJson(route('threads.open-questions.answer', $thread), ['answers' => ['New endpoint']])->assertOk();

    expect($sent)->toBe(1)->and($thread->fresh()->open_questions)->toBeNull();
});

/**
 * The actions the page of the thread shows, as kind and first person.
 *
 * @return list<array{0: string, 1: string}>
 */
function shownActions(Thread $thread): array
{
    return ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'action')->orderBy('id')->get()
        ->map(fn (ThreadEvent $event): array => [$event->payload['kind'], $event->payload['actor']['name']])->all();
}

it('sends a late answer to the thread as a message and says who came first', function () {
    fakeQuestions(ENDPOINT_QUESTION);
    $root = Thread::factory()->create();
    [$child, $task] = openQuestionsThread(Thread::factory()->child($root)->create(['name' => 'website']));
    [$jane, $priya, $sam] = [User::factory()->create(['name' => 'Jane Cooper']), User::factory()->create(['name' => 'Priya Shah']), User::factory()->create(['name' => 'Sam Lee'])];
    event(new TurnCompleted(completedReply($child, $task, $jane)));
    $id = $child->fresh()->open_questions[0]['id'];
    app(ThreadParticipants::class)->record($root, $jane, now());
    $sent = [];
    $this->mock(ThreadMessageSender::class, function (MockInterface $sender) use (&$sent): void {
        $sender->shouldReceive('send')->andReturnUsing(function (Thread $thread, User $user, $input) use (&$sent): ThreadMessageResult {
            $sent[] = [$user->name, $input->text];

            return new ThreadMessageResult('sent', null, null);
        });
    });
    $answer = fn (User $user, string $text) => $this->actingAs($user)->postJson(route('threads.open-questions.answer', $child), ['id' => $id, 'answers' => [$text]]);

    $answer($priya, 'New endpoint')->assertOk()->assertJsonPath('message', 'Sent.');
    expect(shownActions($root))->toBe([['question.answered', 'Priya Shah']]);

    // The page of Jane still shows the card.
    $answer($jane, 'Old endpoint')->assertOk()->assertJsonPath('message', 'Priya answered first. Yak got your answer as a message.');
    // A second press of the button is the same answer.
    $answer($priya, 'New endpoint')->assertOk()->assertJsonPath('message', 'Sent.');
    $this->actingAs($sam)->deleteJson(route('threads.open-questions.dismiss', $child), ['id' => $id])->assertOk();

    expect($sent)->toBe([['Priya Shah', 'New endpoint'], ['Jane Cooper', "**Use the new endpoint?**\nOld endpoint"]])
        ->and(shownActions($root))->toBe([['question.answered', 'Priya Shah']]);
});

it('sends an answer that comes after Not now and names who put the question away', function () {
    fakeQuestions(ENDPOINT_QUESTION);
    $root = Thread::factory()->create();
    [$child, $task] = openQuestionsThread(Thread::factory()->child($root)->create(['name' => 'website']));
    [$jane, $priya] = [User::factory()->create(['name' => 'Jane Cooper']), User::factory()->create(['name' => 'Priya Shah'])];
    event(new TurnCompleted(completedReply($child, $task, $jane)));
    $id = $child->fresh()->open_questions[0]['id'];
    app(ThreadParticipants::class)->record($root, $jane, now());
    $keyOfMain = ThreadShowChanged::key($root->id);

    $this->actingAs($priya)->deleteJson(route('threads.open-questions.dismiss', $child), ['id' => $id])->assertOk();

    expect(ThreadShowChanged::key($root->id))->not->toBe($keyOfMain)
        ->and(shownActions($root))->toBe([['question.put_away', 'Priya Shah']]);

    $this->mock(ThreadMessageSender::class)->shouldReceive('send')->once()
        ->withArgs(fn (Thread $sent, User $user, $input): bool => $sent->is($child) && $user->is($jane) && $input->text === "**Use the new endpoint?**\nNew endpoint")
        ->andReturn(new ThreadMessageResult('sent', null, null));

    $this->actingAs($jane)->postJson(route('threads.open-questions.answer', $child), ['id' => $id, 'answers' => ['New endpoint']])
        ->assertOk()->assertJsonPath('message', 'Priya put this question away. Yak got your answer as a message.');
});

it('refuses an answer from somebody who cannot see the thread', function () {
    fakeQuestions(ENDPOINT_QUESTION);
    $owner = User::factory()->create();
    [$thread, $task] = openQuestionsThread(Thread::factory()->private($owner)->create());
    event(new TurnCompleted(completedReply($thread, $task, $owner)));

    $this->actingAs(User::factory()->create())->postJson(route('threads.open-questions.answer', $thread), ['answers' => ['x']])->assertNotFound();
    $this->actingAs(User::factory()->create())->deleteJson(route('threads.open-questions.dismiss', $thread))->assertNotFound();
});

it('Not now removes it', function () {
    fakeQuestions(ENDPOINT_QUESTION);
    [$thread, $task] = openQuestionsThread();
    $asker = User::factory()->create();
    event(new TurnCompleted(completedReply($thread, $task, $asker)));

    $this->actingAs($asker)->deleteJson(route('threads.open-questions.dismiss', $thread))->assertOk();

    expect($thread->fresh()->open_questions)->toBeNull()
        ->and(ThreadOpenQuestionsData::for($thread->fresh(), $asker))->toBe([]);
});

it('a new completed turn for the same person replaces it', function () {
    [$thread, $task] = openQuestionsThread();
    $asker = User::factory()->create();
    $other = User::factory()->create();

    fakeQuestions(ENDPOINT_QUESTION);
    event(new TurnCompleted(completedReply($thread, $task, $asker)));
    event(new TurnCompleted(completedReply($thread, $task, $other)));
    $firstId = ThreadOpenQuestionsData::for($thread->fresh(), $asker)[0]['id'];

    fakeQuestions([['text' => 'Ship it?', 'options' => ['Yes', 'No']]]);
    event(new TurnCompleted(completedReply($thread, $task, $asker, 'Ready. Ship it?')));

    $cards = ThreadOpenQuestionsData::for($thread->fresh(), $asker);
    expect($cards)->toHaveCount(2)
        ->and(collect($cards)->pluck('id')->contains($firstId))->toBeFalse()
        ->and(collect($cards)->pluck('questions.0.text')->all())->toContain('Ship it?', 'Use the new endpoint?');

    fakeQuestions([]);
    event(new TurnCompleted(completedReply($thread, $task, $asker, 'Done?')));
    expect(ThreadOpenQuestionsData::for($thread->fresh(), $asker))->toHaveCount(1);
});

it('a sub-thread question shows on the main thread and can be answered there', function () {
    $asker = User::factory()->create();
    $root = Thread::factory()->create(['name' => 'main']);
    $child = Thread::factory()->child($root)->create(['title' => 'Replace the invite links', 'name' => 'website']);
    [, $childTask] = openQuestionsThread($child);

    fakeQuestions(ENDPOINT_QUESTION);
    event(new TurnCompleted(completedReply($child, $childTask, $asker)));

    $card = ThreadOpenQuestionsData::for($root->fresh(), $asker)[0];
    expect($card)->toMatchArray(['kind' => 'sub_thread', 'threadId' => $child->public_id, 'from' => 'website', 'canAnswer' => true]);

    $this->mock(ThreadMessageSender::class)->shouldReceive('send')->once()->withArgs(fn (Thread $sent): bool => $sent->is($child))->andReturn(new ThreadMessageResult('sent', null, null));
    $this->actingAs($asker)->postJson(route('threads.open-questions.answer', $child), ['answers' => ['Old endpoint']])->assertOk();

    expect(ThreadOpenQuestionsData::for($root->fresh(), $asker))->toBe([]);
});

it('only the asker gets needs-you', function () {
    fakeQuestions(ENDPOINT_QUESTION);
    [$thread, $task] = openQuestionsThread();
    $asker = User::factory()->create();
    $other = User::factory()->create();
    event(new TurnCompleted(completedReply($thread, $task, $asker)));

    $reason = function (User $user) use ($thread) {
        $list = ThreadList::for($user, ThreadListFilter::Everyone, withReviewCount: false);

        return collect([...$list['needsYou'], ...$list['threads']])->firstWhere('id', $thread->public_id)['needsYouReason'] ?? null;
    };

    expect($reason($asker))->toBe('question')
        ->and($reason($other))->not->toBe('question');
});

it('opens an old thread without questions', function () {
    $thread = Thread::factory()->create(['open_questions' => null]);

    expect(ThreadOpenQuestionsData::for($thread, User::factory()->create()))->toBe([]);
});

it('the card of a person goes away when the same person answers in the prompt box', function () {
    fakeQuestions(ENDPOINT_QUESTION);
    [$thread, $task] = openQuestionsThread();
    $asker = User::factory()->create();
    $other = User::factory()->create();
    event(new TurnCompleted(completedReply($thread, $task, $asker)));
    expect(ThreadOpenQuestionsData::for($thread->fresh(), $asker))->toHaveCount(1);

    app(ThreadOpenQuestions::class)->answeredInPrompt($thread->fresh(), $other);
    expect(ThreadOpenQuestionsData::for($thread->fresh(), $asker))->toHaveCount(1);

    app(ThreadOpenQuestions::class)->answeredInPrompt($thread->fresh(), $asker);
    expect(ThreadOpenQuestionsData::for($thread->fresh(), $asker))->toBe([]);
});

it('a turn that Yak started itself leaves the cards of people alone', function () {
    $asker = User::factory()->create(['name' => 'Priya Shah']);
    $root = Thread::factory()->create(['name' => 'main']);
    [$child, $task] = openQuestionsThread(Thread::factory()->child($root)->create(['name' => 'website']));
    $task->forceFill(['started_by_user_id' => $asker->id])->save();
    fakeQuestions(ENDPOINT_QUESTION);
    event(new TurnCompleted(completedReply($child, $task, $asker)));

    $recording = completedReply($child, $task, null, 'Recorded the walkthrough.');
    ThreadTurnMessage::query()->where('task_run_id', $recording->id)->update(['source' => 'system', 'intent' => 'record_walkthrough', 'author_name' => null]);
    event(new TurnCompleted($recording));

    expect($child->fresh()->open_questions)->toHaveCount(1)
        ->and($child->fresh()->open_questions[0]['userId'])->toBe($asker->id);
});

it('a question for a sender without an account never replaces the question of the person who works next', function () {
    fakeQuestions(ENDPOINT_QUESTION);
    [$thread, $task] = openQuestionsThread();
    $jonas = User::factory()->create(['name' => 'Jonas Lund']);
    event(new TurnCompleted(completedReply($thread, $task, $jonas)));

    $fromSlack = completedReply($thread, $task, null, 'Done. Should it run every day?');
    ThreadTurnMessage::query()->where('task_run_id', $fromSlack->id)->update(['source' => 'slack', 'author_name' => 'Elena Costa']);
    completedReply($thread, $task, $jonas)->forceFill(['turn_state' => TurnState::Running])->save();
    fakeQuestions([['text' => 'Should it run every day?', 'options' => ['Yes', 'No']]]);
    event(new TurnCompleted($fromSlack));

    $entries = collect($thread->fresh()->open_questions);
    expect($entries->firstWhere('userId', $jonas->id)['questions'])->toBe(ENDPOINT_QUESTION)
        ->and($entries->firstWhere('userId', null)['questions'][0]['text'])->toBe('Should it run every day?');

    $recording = completedReply($thread, $task, null, 'Recorded the walkthrough.');
    ThreadTurnMessage::query()->where('task_run_id', $recording->id)->update(['source' => 'system', 'intent' => 'record_walkthrough', 'author_name' => null]);
    event(new TurnCompleted($recording));

    expect($thread->fresh()->open_questions)->toHaveCount(2);
});

it('the conversation shows the answers as a card with the questions, not as a message the person typed', function () {
    fakeQuestions([...ENDPOINT_QUESTION, ['text' => 'Who updates the docs?', 'options' => ['I do', 'Yak does']]]);
    [$thread, $task] = openQuestionsThread();
    $asker = User::factory()->create();
    event(new TurnCompleted(completedReply($thread, $task, $asker)));
    $sent = null;
    $this->mock(ThreadMessageSender::class)->shouldReceive('send')->once()->andReturnUsing(function (Thread $thread, User $user, ThreadMessageInput $input) use (&$sent): ThreadMessageResult {
        $sent = $input;

        return new ThreadMessageResult('sent', null, null);
    });

    $this->actingAs($asker)->postJson(route('threads.open-questions.answer', $thread), ['answers' => ['Old endpoint', 'What do you mean?']])->assertOk();

    $option = fn (string $label, bool $chosen): array => ['label' => $label, 'description' => null, 'chosen' => $chosen];
    expect($sent->text)->toBe("**Use the new endpoint?**\nOld endpoint\n\n**Who updates the docs?**\nWhat do you mean?")
        ->and($sent->answeredQuestions)->toBe([
            'questions' => [
                ['header' => '', 'question' => 'Use the new endpoint?', 'options' => [$option('New endpoint', false), $option('Old endpoint', true)], 'other' => null, 'skipped' => false],
                ['header' => '', 'question' => 'Who updates the docs?', 'options' => [$option('I do', false), $option('Yak does', false)], 'other' => 'What do you mean?', 'skipped' => false],
            ],
            'note' => null, 'leftToClaude' => false, 'cancelled' => false,
        ]);
});

it('keeps the card of an answer that waits behind a running turn, and nobody edits its text', function () {
    [$thread, $task] = openQuestionsThread();
    $asker = User::factory()->create();
    $card = ['questions' => [['header' => '', 'question' => 'Use the new endpoint?', 'options' => [], 'other' => 'Yes', 'skipped' => false]], 'note' => null, 'leftToClaude' => false, 'cancelled' => false];

    $message = app(ThreadTurns::class)->steer($thread, 'Yes', $asker, null, source: 'thread', isQueueOnly: true, answeredQuestions: $card);

    $shown = collect(ThreadMessagesData::for($thread->fresh(), $asker))->firstWhere('uuid', $message->uuid);
    expect($shown['answeredQuestions'])->toBe($card)->and($shown['canEditText'])->toBeFalse();
});
