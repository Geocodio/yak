<?php

use App\DataTransferObjects\ClarificationQuestion;
use App\Enums\TaskRunKind;
use App\Enums\TaskStatus;
use App\Enums\ThreadListFilter;
use App\Events\ThreadEventBroadcast;
use App\Http\Resources\ThreadQuestionData;
use App\Jobs\Concerns\AsksClarifyingQuestions;
use App\Jobs\Concerns\GuardsTerminalTaskStatus;
use App\Models\Artifact;
use App\Models\ClaudeAccount;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\ClarificationAnswerSubmitter;
use App\Services\ThreadBuilder;
use App\Services\Threads\ThreadEventProjector;
use App\Services\Threads\ThreadEventPublisher;
use App\Services\Threads\ThreadEventWindow;
use App\Services\Threads\ThreadList;
use App\Services\Threads\ThreadLiveQuestions;
use App\Services\Threads\ThreadTurns;
use App\YakPromptBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\InMemoryThreadEventWindow;

require_once __DIR__ . '/QuestionHelpers.php';

beforeEach(function () {
    Queue::fake();
    Event::fake([ThreadEventBroadcast::class]);
    app()->instance(ThreadEventWindow::class, new InMemoryThreadEventWindow);
    app()->forgetInstance(ThreadEventPublisher::class);
});

it('shows a parked question on the thread page until it is answered, then its answer card', function () {
    $this->withoutVite();
    $thread = Thread::factory()->create();
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'status' => TaskStatus::Running]);
    $task->recordClarificationRound([failedRowQuestion()], 'I need one decision.');
    $job = new class($task)
    {
        use AsksClarifyingQuestions, GuardsTerminalTaskStatus;

        public function __construct(public YakTask $task) {}

        public function park(): void
        {
            $this->parkedForQuestions = true;
            $this->finishParkingForQuestions();
        }
    };
    $job->park();
    $task->refresh()->update(['clarification_expires_at' => Carbon::parse('2026-11-16 12:00:00', 'UTC')]);
    $this->actingAs(User::factory()->create());

    expect(shownQuestionEvents($thread))->toBe([['open' => true]])
        ->and(ThreadQuestionData::for($thread))->toBe([
            'taskId' => $task->public_id,
            'expiresAt' => '2026-11-16T12:00:00+00:00',
            'questions' => [[
                'id' => 'on_failure',
                'header' => 'On failure',
                'question' => 'What should happen to the row?',
                'multiSelect' => false,
                'context' => [],
                'options' => [
                    ['label' => 'Mark failed', 'description' => 'Keep going.', 'attachments' => [], 'previewHtml' => null],
                    ['label' => 'Fail the batch', 'description' => 'Stop.', 'attachments' => [], 'previewHtml' => null],
                ],
            ]],
        ]);
    $this->get("/threads/{$thread->public_id}")->assertInertia(fn (Assert $page) => $page
        ->where('question.taskId', $task->public_id)
        ->where('question.questions.0.id', 'on_failure')
        ->where('question.questions.0.multiSelect', false)
        ->has('question.questions.0.options', 2));

    $submitted = app(ClarificationAnswerSubmitter::class)->submit($task->fresh(), ['on_failure' => ['choices' => ['Mark failed'], 'other' => null]], 'Keep an eye on it', 'Ana', 'dashboard');

    $this->get("/threads/{$thread->public_id}")->assertInertia(fn (Assert $page) => $page->where('question', null));
    $answered = ThreadBuilder::answeredQuestions($task->fresh()->clarificationAnswersAwaitingResume());

    expect($submitted)->toBeTrue()
        ->and(shownQuestionEvents($thread))->toBe([['open' => true], ['open' => false]])
        ->and(YakPromptBuilder::clarificationAnswersShownText($task->fresh()))->toBe("**On failure**: Mark failed\n\nKeep an eye on it")
        ->and($answered['questions'][0]['options'])->toBe([
            ['label' => 'Mark failed', 'description' => 'Keep going.', 'chosen' => true],
            ['label' => 'Fail the batch', 'description' => 'Stop.', 'chosen' => false],
        ])
        ->and($answered['note'])->toBe('Keep an eye on it')
        ->and($answered['leftToClaude'])->toBeFalse();
});

it('has no question once the round is answered or for a thread without tasks', function () {
    [$thread, $task] = parkedQuestionThread();
    $task->recordClarificationAnswers(['on_failure' => ['choices' => ['Fail the batch'], 'other' => null]], null, 'Test person');

    expect(ThreadQuestionData::for($thread))->toBeNull()
        ->and(ThreadQuestionData::for(Thread::factory()->create()))->toBeNull();
});

it('keeps a question open past its expiry and closes it after the commit when the task is cancelled', function () {
    [$thread, $task] = parkedQuestionThread(Thread::factory()->private()->create());
    $task->update(['clarification_expires_at' => now()->subMinute()]);

    $this->artisan('yak:cleanup')->assertSuccessful();

    expect(shownQuestionEvents($thread))->toBe([])
        ->and(ThreadQuestionData::for($thread))->not->toBeNull();

    // A signed-in person who cannot see the thread still gets the close stored.
    $this->actingAs(User::factory()->create());
    DB::transaction(function () use ($task, $thread): void {
        $task->update(['status' => TaskStatus::Cancelled]);
        expect(shownQuestionEvents($thread))->toBe([]);
    });

    expect(shownQuestionEvents($thread))->toBe([['open' => false]]);
});

it('emits nothing for an older task or a task without a thread', function () {
    [$thread, $older] = parkedQuestionThread();
    YakTask::factory()->create(['thread_id' => $thread->id, 'status' => TaskStatus::Running]);
    $loose = YakTask::factory()->create(['thread_id' => null, 'status' => TaskStatus::AwaitingClarification]);

    expect(ThreadQuestionData::for($thread))->toBeNull();

    $older->update(['status' => TaskStatus::Pending]);
    $loose->update(['status' => TaskStatus::Cancelled]);

    expect(DB::table('thread_events')->where('type', 'question')->count())->toBe(0);
});

it('closes the question when the person answers in the composer', function () {
    [$thread, $task] = parkedQuestionThread();
    $thread->update(['claude_account_id' => ClaudeAccount::factory()->create()->id]);
    $person = User::factory()->create(['name' => 'Test person']);
    $task->update(['clarification_reminder_at' => now()->addDay()]);
    $needsYou = fn () => collect(ThreadList::for($person, ThreadListFilter::Everyone)['needsYou'])->firstWhere('id', $thread->public_id);

    expect($needsYou())->not->toBeNull();

    typeInComposer($thread, $person, 'Use the staging bucket');
    $task->refresh();

    expect($task->status)->toBe(TaskStatus::Running)
        ->and($task->clarification_expires_at)->toBeNull()
        ->and($task->clarification_reminder_at)->toBeNull()
        ->and($task->clarificationAnswersAwaitingResume())->toBeNull()
        ->and($task->clarificationRounds()[0]['note'])->toBe('Use the staging bucket')
        ->and($task->clarificationRounds()[0]['answered_by'])->toBe('Test person')
        ->and($needsYou())->toBeNull()
        ->and(ThreadQuestionData::for($thread))->toBeNull()
        ->and(shownQuestionEvents($thread)[0])->toBe(['open' => false]);
});

it('keeps the question open when an automated turn starts', function () {
    [$thread, $task] = parkedQuestionThread();
    $thread->update(['claude_account_id' => ClaudeAccount::factory()->create()->id]);

    app(ThreadTurns::class)->start($task, 'Continue.', User::factory()->create(), null, TaskRunKind::RepositoryEvent);

    expect($task->refresh()->status)->toBe(TaskStatus::AwaitingClarification)
        ->and(shownQuestionEvents($thread))->toBe([])
        ->and(ThreadQuestionData::for($thread))->not->toBeNull();
});

it('keeps answering when the event cannot be stored', function () {
    [, $task] = parkedQuestionThread();
    $this->mock(ThreadEventPublisher::class, fn ($publisher) => $publisher->shouldReceive('append')->andThrow(new RuntimeException('window down')));
    Exceptions::fake();

    $submitted = app(ClarificationAnswerSubmitter::class)->submit($task, ['on_failure' => ['choices' => ['Fail the batch'], 'other' => null]], null, 'Test person', 'dashboard');

    expect($submitted)->toBeTrue()
        ->and($task->fresh()->status)->toBe(TaskStatus::Pending);
    Exceptions::assertReported(RuntimeException::class);
});

it('strips the clarification block from a message only when it parses as questions', function () {
    $json = '{"questions":[{"id":"a","header":"H","question":"Q?","options":[{"label":"One","description":"d"},{"label":"Two","description":"d"}],"multi_select":false}]}';
    $projector = new ThreadEventProjector;

    $asked = $projector->withHtml(['role' => 'assistant', 'blocks' => [['type' => 'text', 'text' => "I need a decision.\n\n```clarification\n{$json}\n```"]]]);
    $plain = $projector->withHtml(['role' => 'assistant', 'blocks' => [['type' => 'text', 'text' => "Config:\n\n```json\n{$json}\n```\n\n```clarification\nnot json\n```"]]]);

    expect($asked['blocks'][0]['html'])->toContain('I need a decision.')->not->toContain('clarification')->not->toContain('One')
        ->and($asked['blocks'][0]['text'])->toBe('I need a decision.')
        ->and($plain['blocks'][0]['html'])->toContain('language-json', 'language-clarification');
});

it('attaches the newest shared file of each referenced name and takes the references out of the text', function () {
    $thread = Thread::factory()->create();
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'status' => TaskStatus::AwaitingClarification]);
    $asked = "How should 3DS work?\n\n![Flow today](flow.png) ![Missing](missing.png)";
    $task->recordClarificationRound([ClarificationQuestion::fromArray([
        'id' => 'q1',
        'header' => '3DS',
        'question' => $asked,
        'options' => [
            ['label' => 'Mirror', 'description' => 'Same as owned.', 'preview' => "![Inline mockup](.yak-artifacts/shared/inline.html)\n\nApplies the plan."],
            ['label' => 'Split', 'description' => '', 'preview' => '![Desktop](desktop.png) ![Phone](phone.png)'],
            ['label' => 'Strict', 'description' => 'Refuse.'],
        ],
    ])], '');
    $file = fn (string $name): Artifact => Artifact::factory()->shared($name)->create(['yak_task_id' => $task->id]);
    $file('flow.png');
    $flow = $file('flow.png');
    $inline = $file('inline.html');
    $file('desktop.png');
    $file('phone.png');

    $question = ThreadQuestionData::for($thread)['questions'][0];
    [$mirror, $split, $strict] = $question['options'];

    expect($question['question'])->toBe('How should 3DS work?')
        ->and($question['context'])->toBe([[
            'id' => $flow->public_id,
            'name' => 'flow.png',
            'alt' => 'Flow today',
            'kind' => 'image',
            'url' => route('shared-files.show', ['publicId' => $flow->public_id]),
            'rawUrl' => route('shared-files.raw', ['publicId' => $flow->public_id]),
        ]])
        ->and($mirror['attachments'][0]['id'])->toBe($inline->public_id)
        ->and($mirror['attachments'][0]['kind'])->toBe('report')
        ->and($mirror['previewHtml'])->toContain('Applies the plan.')->not->toContain('inline.html')
        ->and(array_column($split['attachments'], 'alt'))->toBe(['Desktop', 'Phone'])
        ->and($split['previewHtml'])->toBeNull()
        ->and($strict['attachments'])->toBe([])
        ->and($strict['previewHtml'])->toBeNull()
        ->and(array_keys(ThreadLiveQuestions::answerTexts($task->clarificationRounds()[0], [])))->toBe([$asked])
        ->and(ThreadBuilder::answerItems($task->clarificationRounds()[0])[0]['question'])->toBe('How should 3DS work?');
});

function failedRowQuestion(): ClarificationQuestion
{
    return ClarificationQuestion::fromArray([
        'id' => 'on_failure',
        'header' => 'On failure',
        'question' => 'What should happen to the row?',
        'options' => [['label' => 'Mark failed', 'description' => 'Keep going.'], ['label' => 'Fail the batch', 'description' => 'Stop.']],
        'multi_select' => false,
    ]);
}

/**
 * @return array{0: Thread, 1: YakTask}
 */
function parkedQuestionThread(?Thread $thread = null): array
{
    $thread ??= Thread::factory()->create();
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'status' => TaskStatus::AwaitingClarification]);
    $task->recordClarificationRound([failedRowQuestion()], 'I need one decision.');

    return [$thread, $task];
}
