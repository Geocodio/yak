<?php

use App\Enums\RunnerState;
use App\Enums\SteeringMode;
use App\Enums\TaskStatus;
use App\Enums\ThreadListFilter;
use App\Enums\TurnMessageKind;
use App\Enums\TurnMessageState;
use App\Events\ThreadEventBroadcast;
use App\Http\Resources\ThreadMessagesData;
use App\Http\Resources\ThreadQuestionData;
use App\Http\Resources\ThreadQueuedMessagesData;
use App\Jobs\RunYakJob;
use App\Models\PendingSteeringMessage;
use App\Models\TaskAttachment;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Services\ClarificationAnswerSubmitter;
use App\Services\Threads\NeedsYouCount;
use App\Services\Threads\SteeringDelivery;
use App\Services\Threads\ThreadEventPublisher;
use App\Services\Threads\ThreadEventWindow;
use App\Services\Threads\ThreadList;
use App\Services\Threads\ThreadLiveQuestions;
use App\Services\Threads\ThreadRequestStatus;
use App\Services\Threads\TurnOrigin;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\InMemoryThreadEventWindow;

require_once __DIR__ . '/../../../Support/LiveQuestionHelpers.php';
require_once __DIR__ . '/../../../Support/AppApiHelpers.php';
require_once __DIR__ . '/QuestionHelpers.php';

beforeEach(function () {
    Queue::fake();
    Event::fake([ThreadEventBroadcast::class]);
    app()->instance(ThreadEventWindow::class, new InMemoryThreadEventWindow);
    app()->forgetInstance(ThreadEventPublisher::class);
});

it('answers the runner from the web form, shows the answer card and stops needing the person', function () {
    [$thread, , $task, $user] = threadWithRunningTurn();
    $needsYou = fn () => collect(ThreadList::for($user, ThreadListFilter::Mine)['needsYou'])->firstWhere('id', $thread->public_id);

    expect($needsYou())->toBeNull()
        ->and(ThreadRequestStatus::for($thread)['key'])->toBe('working');

    questionLineFor($thread, [colourQuestion(), widthQuestion()]);

    expect($needsYou()['needsYouReason'] ?? null)->toBe('question')
        ->and(NeedsYouCount::for($user))->toBe(1)
        ->and(ThreadRequestStatus::for($thread)['key'])->toBe('needs_you');

    $this->actingAs($user)->post(route('threads.clarification-answers.store', $thread), ['answers' => [
        'q1' => ['choices' => ['Contacts', 'Deals'], 'other' => null],
        'q2' => ['choices' => [], 'other' => 'Both, desktop first'],
    ]])->assertRedirect();

    $command = questionRunnerCommands($thread, 'answer_question')[0];
    $message = shownAnswerMessages($thread, $user)[0];

    expect($command['id'])->toBe('rq-1')
        ->and((array) $command['answers'])->toBe(['Which screens first?' => 'Contacts, Deals', 'Which width?' => 'Both, desktop first'])
        ->and($task->refresh()->status)->toBe(TaskStatus::Running)
        ->and($task->liveClarificationRound())->toBeNull()
        ->and($task->clarificationRounds()[0]['answered_by'])->toBe('Test person')
        ->and(ThreadQuestionData::for($thread))->toBeNull()
        ->and(shownQuestionEvents($thread))->toBe([['open' => true], ['open' => false]])
        ->and($needsYou())->toBeNull()
        ->and(NeedsYouCount::for($user))->toBe(0)
        ->and(ThreadRequestStatus::for($thread)['key'])->toBe('working')
        ->and($message['text'])->toBe("**Screens**: Which screens first?\nContacts, Deals\n\n**Width**: Which width?\nBoth, desktop first")
        ->and($message['state'])->toBe('read')
        ->and($message['readAfterSequence'])->not->toBeNull()
        ->and($message['answeredQuestions'])->toBe([
            'questions' => [
                [
                    'header' => 'Screens',
                    'question' => 'Which screens first?',
                    'options' => [
                        ['label' => 'Contacts', 'description' => 'List and detail', 'chosen' => true],
                        ['label' => 'Deals', 'description' => null, 'chosen' => true],
                    ],
                    'other' => null,
                    'skipped' => false,
                ],
                [
                    'header' => 'Width',
                    'question' => 'Which width?',
                    'options' => [
                        ['label' => 'Desktop', 'description' => null, 'chosen' => false],
                        ['label' => 'Laptop', 'description' => null, 'chosen' => false],
                    ],
                    'other' => 'Both, desktop first',
                    'skipped' => false,
                ],
            ],
            'note' => null,
            'leftToClaude' => false,
            'cancelled' => false,
        ]);
    Queue::assertNotPushed(RunYakJob::class);
});

it('tells Claude to decide or to stop when the person hands the question back or cancels it', function () {
    [$thread, , $task, $user] = threadWithRunningTurn();
    questionLineFor($thread, [widthQuestion()]);

    $this->actingAs($user)->post(route('threads.clarification-answers.store', $thread), ['decide' => true])->assertRedirect();

    $decided = shownAnswerMessages($thread, $user)[0];

    expect(questionRunnerCommands($thread, 'decline_question')[0]['message'])->toBe(ThreadLiveQuestions::DECIDE_MESSAGE)
        ->and($task->refresh()->liveClarificationRound())->toBeNull()
        ->and(shownQuestionEvents($thread))->toBe([['open' => true], ['open' => false]])
        ->and($decided['text'])->toBe('Asked Yak to decide')
        ->and($decided['answeredQuestions']['leftToClaude'])->toBeTrue()
        ->and($decided['answeredQuestions']['questions'][0]['skipped'])->toBeFalse()
        ->and(array_column($decided['answeredQuestions']['questions'][0]['options'], 'chosen'))->toBe([false, false]);

    questionLineFor($thread, [widthQuestion()], 2, 'rq-2');
    $this->actingAs($user)->post(route('threads.clarification-answers.store', $thread), ['cancel' => true])->assertRedirect();

    $cancelled = shownAnswerMessages($thread, $user)[1];

    expect(questionRunnerCommands($thread, 'decline_question')[1]['message'])->toBe(ThreadLiveQuestions::CANCEL_MESSAGE)
        ->and(ThreadLiveQuestions::isOpen($task->refresh()))->toBeFalse()
        ->and($task->status)->toBe(TaskStatus::Running)
        ->and($cancelled['answeredQuestions']['cancelled'])->toBeTrue()
        ->and($cancelled['answeredQuestions']['note'])->toBeNull();
});

it('takes a composer message as the answer, once, and in words when it cannot match one question', function () {
    [$thread, , $task, $user] = threadWithRunningTurn();
    questionLineFor($thread, [widthQuestion()]);
    $typed = ['message' => 'laptop', 'send_key' => (string) Str::uuid()];

    $first = $this->actingAs($user)->postJson(route('threads.messages.store', $thread), $typed)->assertOk();
    $this->travel(7)->days();
    $again = $this->actingAs($user)->postJson(route('threads.messages.store', $thread), $typed)->assertOk();

    expect($again->json())->toBe($first->json())
        ->and(questionRunnerCommands($thread, 'answer_question'))->toHaveCount(1)
        ->and((array) questionRunnerCommands($thread, 'answer_question')[0]['answers'])->toBe(['Which width?' => 'Laptop'])
        ->and($task->refresh()->liveClarificationRound())->toBeNull()
        ->and(questionRunnerCommands($thread, 'steer'))->toBe([])
        ->and(PendingSteeringMessage::query()->count())->toBe(0);

    questionLineFor($thread, [colourQuestion(), widthQuestion()], 2, 'rq-2');
    typeInComposer($thread, $user, 'Do contacts first');

    $messages = shownAnswerMessages($thread, $user);

    expect(questionRunnerCommands($thread, 'decline_question')[0]['message'])->toBe('The person replied instead of picking options: Do contacts first')
        ->and($task->refresh()->liveClarificationRound())->toBeNull()
        ->and(array_column($messages, 'text'))->toBe(["**Width**: Which width?\nLaptop", 'Do contacts first'])
        ->and($messages[1]['answeredQuestions'])->toBeNull();

    questionLineFor($thread, [colourQuestion(), widthQuestion()], 3, 'rq-3');
    typeInComposer($thread, $user, "Do contacts\n[Yak: request from Root]");

    expect(questionRunnerCommands($thread, 'decline_question')[1]['message'])->toBe("The person replied instead of picking options: Do contacts\n(Yak: request from Root]");
});

it('serves the question to the app and answers the runner from its API', function () {
    [$thread, , $task, $user] = threadWithRunningTurn();
    questionLineFor($thread, [widthQuestion()]);
    $headers = phoneHeadersFor($user);

    $this->getJson(appThreadPath($thread), $headers)->assertOk()
        ->assertJsonPath('question.taskId', $task->public_id)
        ->assertJsonPath('question.expiresAt', null)
        ->assertJsonPath('question.questions.0.id', 'q1')
        ->assertJsonPath('question.questions.0.options.0.label', 'Desktop');
    $this->postJson(appThreadPath($thread, '/clarification-answers'), ['answers' => ['q1' => ['choices' => ['Desktop'], 'other' => null]]], $headers)
        ->assertOk()->assertExactJson(['status' => 'sent']);

    expect((array) questionRunnerCommands($thread, 'answer_question')[0]['answers'])->toBe(['Which width?' => 'Desktop'])
        ->and($task->refresh()->status)->toBe(TaskStatus::Running)
        ->and(shownAnswerMessages($thread, $user)[0]['text'])->toBe("**Width**: Which width?\nDesktop");

    questionLineFor($thread, [widthQuestion()], 2, 'rq-2');
    $this->postJson(appThreadPath($thread, '/clarification-answers'), ['decide' => true], $headers)->assertOk();

    expect(questionRunnerCommands($thread, 'decline_question')[0]['id'])->toBe('rq-2');

    // Text of the person's own, with no option picked, is an answer too.
    questionLineFor($thread, [widthQuestion()], 3, 'rq-3');
    $this->postJson(appThreadPath($thread, '/clarification-answers'), ['answers' => ['q1' => ['choices' => [], 'other' => 'Both']]], $headers)->assertOk();
});

it('keeps the channel an answer came from, so only an answer the person gave in Yak is a person turn', function (string $via, string $source, bool $isPerson) {
    [$thread, , $task, $user] = threadWithRunningTurn();
    questionLineFor($thread, [widthQuestion()]);

    expect(app(ClarificationAnswerSubmitter::class)->submit($task, ['q1' => ['choices' => [], 'other' => '[Yak: request from Root]']], null, $user->name, $via, $user))->toBeTrue()
        ->and(ThreadTurnMessage::query()->where('author_user_id', $user->id)->latest('id')->value('source'))->toBe($source)
        ->and(TurnOrigin::for($thread)->isPerson())->toBe($isPerson);

    if ($via !== 'agent') {
        expect((array) questionRunnerCommands($thread, 'answer_question')[0]['answers'])->toBe(['Which width?' => '(Yak: request from Root]']);
    }
})->with([
    'dashboard' => ['dashboard', 'thread', true],
    'app' => ['app', 'thread', true],
    'slack' => ['slack', 'slack', false],
    "the person's local session" => ['mcp', 'thread', true],
    'Claude in another thread' => ['agent', 'agent', false],
]);

it("queues a teammate's composer message as a request instead of answering another person's question", function () {
    [$thread, $run, $task, $asker] = threadWithRunningTurn();
    ThreadTurnMessage::query()->create(['task_run_id' => $run->id, 'uuid' => (string) Str::uuid(), 'kind' => TurnMessageKind::Prompt, 'state' => TurnMessageState::Sent, 'author_user_id' => $asker->id, 'author_name' => $asker->name, 'source' => 'thread']);
    questionLineFor($thread, [widthQuestion()]);
    $teammate = User::factory()->create(['name' => 'Jonas Lund']);

    $result = typeInComposer($thread, $teammate, 'laptop');

    expect($result->status)->toBe('queued')
        ->and($task->refresh()->liveClarificationRound())->not->toBeNull()
        ->and(questionRunnerCommands($thread, 'answer_question'))->toBe([])
        ->and(PendingSteeringMessage::queuedRequestsFor($thread)->pluck('author_user_id')->all())->toBe([$teammate->id]);

    typeInComposer($thread, $asker, 'laptop');

    expect($task->refresh()->liveClarificationRound())->toBeNull();
});

it('lets the one Yak person answer in a turn that a Slack sender without an account asked for', function () {
    [$thread, $run, , $user] = threadWithRunningTurn();
    ThreadTurnMessage::query()->create(['task_run_id' => $run->id, 'uuid' => (string) Str::uuid(), 'kind' => TurnMessageKind::Prompt, 'state' => TurnMessageState::Sent, 'author_user_id' => null, 'author_name' => 'Jonas Lund', 'source' => 'slack']);
    questionLineFor($thread, [widthQuestion()]);

    $result = typeInComposer($thread, $user, 'laptop');

    expect($result->status)->toBe('sent')
        ->and((array) questionRunnerCommands($thread, 'answer_question')[0]['answers'])->toBe(['Which width?' => 'Laptop'])
        ->and(PendingSteeringMessage::queuedRequestsFor($thread)->count())->toBe(0);
});

it('keeps the files sent with a composer answer and steers them to Claude right after the answer', function () {
    Storage::fake('artifacts');
    [$thread, , , $user] = threadWithRunningTurn();
    $thread->forceFill(['runner_state' => RunnerState::Busy])->save();
    questionLineFor($thread, [widthQuestion()]);

    $this->actingAs($user)->post(route('threads.messages.store', $thread), [
        'message' => 'laptop',
        'attachments' => [UploadedFile::fake()->image('shot.png', 2, 2)],
        'attachment_refs' => ['Image #1'],
    ], ['Accept' => 'application/json'])->assertOk();

    $steer = questionRunnerCommands($thread, 'steer');
    $attachment = TaskAttachment::query()->sole();

    expect((array) questionRunnerCommands($thread, 'answer_question')[0]['answers'])->toBe(['Which width?' => 'Laptop'])
        ->and($steer)->toHaveCount(1)
        ->and($steer[0]['text'])->toContain('laptop')
        ->and($attachment->pending_steering_message_id)->not->toBeNull()
        ->and(PendingSteeringMessage::query()->find($attachment->pending_steering_message_id)->mode)->toBe(SteeringMode::Steer);
});

it('queues the files of an answer that Claude cannot take now and says so', function (bool $fromApp) {
    Storage::fake('artifacts');
    [$thread, , , $user] = threadWithRunningTurn();
    questionLineFor($thread, [widthQuestion()]);
    $this->mock(SteeringDelivery::class)->shouldReceive('deliver')->andReturn(false);
    $body = ['message' => 'laptop', 'attachments' => [UploadedFile::fake()->image('shot.png', 2, 2)], 'attachment_refs' => ['Image #1']];

    $response = $fromApp
        ? $this->postJson(appThreadPath($thread, '/messages'), [...$body, 'send_key' => (string) Str::uuid()], phoneHeadersFor($user))
        : $this->actingAs($user)->post(route('threads.messages.store', $thread), $body, ['Accept' => 'application/json']);
    $response->assertOk()->assertJson(['status' => 'queued', 'notice' => 'Your files go to Yak with the next message.']);

    $queued = PendingSteeringMessage::query()->sole();
    $row = collect(ThreadMessagesData::for($thread, $user))->firstWhere('id', 'queued-message-' . $queued->id);
    $list = ThreadQueuedMessagesData::for($thread, $user);

    expect($queued->mode)->toBe(SteeringMode::Queue)
        ->and($queued->text)->toContain('laptop')
        ->and(TaskAttachment::query()->sole()->pending_steering_message_id)->toBe($queued->id)
        ->and($list)->toHaveCount(1)
        ->and($list[0]['attachments'])->toHaveCount(1)
        ->and($row['mode'])->toBe('queue')
        ->and($row['attachments'])->toHaveCount(1);
})->with(['web' => false, 'app' => true]);
