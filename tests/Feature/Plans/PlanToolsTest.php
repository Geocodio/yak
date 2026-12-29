<?php

use App\DataTransferObjects\YakToolCall;
use App\DataTransferObjects\YakToolResult;
use App\Enums\DecisionPick;
use App\Enums\DecisionState;
use App\Enums\RepositoryRole;
use App\Enums\TaskRunKind;
use App\Enums\ThreadSandboxState;
use App\Enums\TurnState;
use App\Events\ThreadEventBroadcast;
use App\Http\Resources\ThreadDecisionData;
use App\Jobs\OfferChoiceJob;
use App\Jobs\RecordThreadStatesJob;
use App\Models\Artifact;
use App\Models\PendingSteeringMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadDecision;
use App\Models\ThreadEvent;
use App\Models\ThreadPlan;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Decisions\DecisionText;
use App\Services\Threads\Decisions\ThreadDecisions;
use App\Services\Threads\Holds\StepHolds;
use App\Services\Threads\QueuedMessageRunner;
use App\Services\Threads\Reviews\ReviewAddressFlow;
use App\Services\Threads\ThreadTurns;
use App\Services\Threads\YakToolRouter;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

require_once __DIR__ . '/../../Support/PlanHelpers.php';
require_once __DIR__ . '/../../Support/ThreadTurnHelpers.php';
require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';

function planToolCall(Thread $thread, string $tool, array $input, string $callId = 'c1'): YakToolResult
{
    return app(YakToolRouter::class)->handle($thread, new YakToolCall($callId, $tool, $input));
}

it('replaces the steps, cleans them and tells the open thread lists only about a change', function () {
    $thread = Thread::factory()->create(['steps' => [['title' => 'Old', 'state' => 'done']]]);
    // Creating the thread already queued a pass, which holds the unique lock.
    $lock = Cache::lock('laravel_unique_job:' . RecordThreadStatesJob::class . ':' . $thread->id);
    $lock->forceRelease();
    Bus::fake([RecordThreadStatesJob::class]);
    $input = ['steps' => [
        ['title' => 'Read the code', 'state' => 'done'],
        ['title' => ' ' . str_repeat('x', 200), 'state' => 'active'],
        ['title' => 'Test it', 'state' => 'unheard of'],
        ['title' => '  ', 'state' => 'done'],
        'not a step',
    ]];

    $result = planToolCall($thread, 'update_steps', $input);
    $lock->forceRelease();
    planToolCall($thread, 'update_steps', $input, 'c2');

    expect($result->isError)->toBeFalse()
        ->and($result->content)->toBe('Steps updated.')
        ->and($thread->fresh()->steps)->toBe([
            ['title' => 'Read the code', 'state' => 'done'],
            ['title' => str_repeat('x', 160), 'state' => 'active'],
            ['title' => 'Test it', 'state' => 'pending'],
        ])
        ->and($thread->fresh()->page_revision)->toBe(1);
    Bus::assertDispatchedTimes(RecordThreadStatesJob::class, 1);

    planToolCall($thread, 'update_steps', ['steps' => array_map(fn (int $number): array => ['title' => "Step {$number}"], range(1, 40))]);
    $refused = planToolCall($thread, 'update_steps', ['steps' => 'nope']);

    expect($refused->isError)->toBeTrue()->and($thread->fresh()->steps)->toHaveCount(30);

    planToolCall($thread, 'update_steps', ['steps' => []]);

    expect($thread->fresh()->steps)->toBeNull();
});

it('drops the steps for a new request and keeps them for an answer to a held step and for a retry', function (array $start, bool $isNewRequest) {
    fakeTurnCollaborators()['commands']->shouldReceive('startRunner', 'turn')->andReturnNull()->byDefault();
    [$thread, $task] = threadWithTask();
    TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $task->id, 'turn_state' => TurnState::Completed]);
    $steps = [['title' => 'Write the export', 'state' => 'done']];
    $thread->forceFill(['steps' => $steps])->save();

    app(ThreadTurns::class)->start($task, ...['driver' => User::factory()->create(), 'model' => null, ...$start]);

    expect($thread->fresh()->steps)->toBe($isNewRequest ? null : $steps);
})->with([
    'an answer' => [['prompt' => 'The new one.', 'answersQuestion' => true], true],
    'messages from the queue' => [['prompt' => '', 'shownText' => ''], true],
    'an event on the pull request' => [['prompt' => 'This pull request has merge conflicts.', 'kind' => TaskRunKind::RepositoryEvent], true],
    'review feedback' => [['prompt' => 'Fix the feedback.', 'intent' => ReviewAddressFlow::INTENT_ADDRESS], true],
    'an answer to a held step' => [['prompt' => 'Allowed.', 'intent' => StepHolds::ANSWER_INTENT], false],
    'a retry' => [['prompt' => 'Try again.', 'kind' => TaskRunKind::Retry], false],
]);

it('keeps three checklist items and refuses an item without a text or a known target', function () {
    $thread = planParent();
    $items = array_map(fn (int $number): array => ['text' => "Check {$number}", 'target' => 'files'], range(1, 5));

    expect(planToolCall($thread, 'set_checklist', ['items' => $items])->content)->toBe('Checklist saved with 3 items. A person ticks them off.')
        ->and(array_column(ThreadPlan::query()->sole()->checklist, 'text'))->toBe(['Check 1', 'Check 2', 'Check 3'])
        ->and(planToolCall($thread, 'set_checklist', ['items' => [['text' => 'Nope', 'target' => 'nowhere']]])->isError)->toBeTrue()
        ->and(planToolCall($thread, 'set_checklist', ['items' => [['text' => ' ', 'target' => 'files']]])->isError)->toBeTrue()
        ->and(ThreadPlan::query()->sole()->checklist)->toHaveCount(3)
        ->and(planToolCall($thread, 'set_checklist', ['items' => [['text' => str_repeat('y', 200), 'target' => 'files', 'repo' => '  ']]])->content)->toBe('Checklist saved with 1 item. A person ticks them off.')
        ->and(ThreadPlan::query()->sole()->checklist[0])->toMatchArray(['text' => str_repeat('y', 160), 'repo' => null])
        ->and(planToolCall($thread, 'set_checklist', ['items' => []])->content)->toBe('The checklist is empty.')
        ->and(ThreadPlan::query()->sole()->checklist)->toBeNull()
        ->and(planToolCall(Thread::factory()->child($thread)->create(), 'set_checklist', ['items' => $items])->content)->toContain('Only the main thread sets the checklist.');
});

it('stores what is still to do on the main thread only', function () {
    $thread = planParent();

    expect(planToolCall($thread, 'set_remaining_work', ['text' => "  Publish   the\npackage "])->content)->toStartWith('Saved.')
        ->and($thread->fresh()->remaining_work)->toBe('Publish the package')
        ->and($thread->fresh()->page_revision)->toBe(1)
        ->and(planToolCall($thread, 'set_remaining_work', [])->isError)->toBeTrue()
        ->and(planToolCall($thread, 'set_remaining_work', ['text' => ''])->content)->toStartWith('Nothing is left.')
        ->and($thread->fresh()->remaining_work)->toBeNull()
        ->and(planToolCall(Thread::factory()->child($thread)->create(), 'set_remaining_work', ['text' => 'x'])->isError)->toBeTrue();
});

function sharedPage(Thread $thread, string $name): Artifact
{
    return Artifact::factory()->shared()->create(['yak_task_id' => $thread->headTask()->id, 'filename' => $name]);
}

it('offers a choice of two shared pages once, without holding the thread, and sends the pick as the person\'s message', function () {
    $thread = planParent();
    foreach (['board-grouped.html', 'board-columns.html', 'other.html'] as $page) {
        sharedPage($thread, $page);
    }
    $input = ['question' => 'Which board do you want?', 'first' => ['title' => 'Grouped', 'path' => 'board-grouped.html'], 'second' => ['title' => 'Columns', 'path' => 'board-columns.html']];
    Event::fake([ThreadEventBroadcast::class]);

    $result = planToolCall($thread, 'offer_choice', $input);
    $repeat = planToolCall($thread, 'offer_choice', $input, 'c2');
    $decision = ThreadDecision::query()->sole();

    expect($result->isError)->toBeFalse()->and($repeat->isError)->toBeFalse()
        ->and($decision->kind)->toBe('choice')
        ->and($decision->state)->toBe(DecisionState::Variants)
        ->and($decision->reason)->toBe('Which board do you want?')
        ->and($thread->refresh()->queue_paused_reason)->toBeNull()
        ->and(ThreadDecisionData::for($thread, $decision))->toMatchArray(['kind' => 'choice', 'titles' => ['a' => 'Grouped', 'b' => 'Columns'], 'variants' => ['a' => 'board-grouped.html', 'b' => 'board-columns.html']])
        ->and(ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'decision')->exists())->toBeTrue()
        ->and(planToolCall($thread, 'offer_choice', [...$input, 'second' => ['title' => 'Other', 'path' => 'other.html']], 'c3')->content)->toContain('A choice is open already');
    Event::assertDispatched(ThreadEventBroadcast::class, fn (ThreadEventBroadcast $event): bool => $event->type === 'decision');

    $priya = User::factory()->create(['name' => 'Priya Shah']);
    $runner = Mockery::mock(QueuedMessageRunner::class);
    $runner->shouldReceive('startNext')->once();
    app()->instance(QueuedMessageRunner::class, $runner);

    $settled = app(ThreadDecisions::class)->pick($thread, $decision, $priya, DecisionPick::B, null);
    $message = PendingSteeringMessage::query()->where('author_user_id', $priya->id)->sole();

    expect($settled->state)->toBe(DecisionState::Settled)
        ->and($settled->pick)->toBe(DecisionPick::B)
        ->and($message->text)->toBe('Use Columns.')
        ->and($message->decision)->toMatchArray(['role' => 'pick', 'pick' => 'b', 'kind' => 'choice', 'variantB' => 'board-columns.html'])
        ->and(DecisionText::forClaude($message->decision))->toContain('picked Columns (board-columns.html)');
});

it('refuses a choice without a question or without two different pages with titles', function (array $change) {
    $thread = planParent();
    sharedPage($thread, 'a.html');
    sharedPage($thread, 'b.html');

    $result = planToolCall($thread, 'offer_choice', [...['question' => 'Which?', 'first' => ['title' => 'A', 'path' => 'a.html'], 'second' => ['title' => 'B', 'path' => 'b.html']], ...$change]);

    expect($result->isError)->toBeTrue()
        ->and($result->content)->toStartWith('offer_choice needs a question')
        ->and(ThreadDecision::query()->count())->toBe(0);
})->with([
    'no question' => [['question' => ' ']],
    'no second page' => [['second' => null]],
    'no title' => [['first' => ['title' => '', 'path' => 'a.html']]],
    'the same page twice' => [['second' => ['title' => 'B', 'path' => 'a.html']]],
]);

/**
 * A running turn that has just written the given pages and calls offer_choice on them in the same message.
 *
 * @param  array<string, string|null>  $pages  path to content; null when the file is not in the sandbox
 */
function offerFreshPages(array $pages): Thread
{
    planParent();
    Storage::fake('artifacts');
    [$thread] = runningTurnFor();
    $thread->forceFill(['sandbox_state' => ThreadSandboxState::Running, 'sandbox_container' => 'yak-test'])->save();
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/app', 'role' => RepositoryRole::Primary]);
    YakTask::factory()->create(['thread_id' => $thread->id]);
    $sandboxes = app(SandboxManager::class);

    foreach ($pages as $content) {
        $sandboxes->queueExecResult($content === null ? Process::result(exitCode: 1) : Process::result(strlen($content) . "\n/tmp/yak-pull.test"));
        $content === null || $sandboxes->queueExecResult(Process::result(base64_encode($content)));
        $content === null || $sandboxes->queueExecResult(Process::result());
    }

    [$first, $second] = array_keys($pages);
    pushRunnerLine($thread, 1, ['type' => 'yak.tool_call', 'call_id' => '11111111-1111-4111-8111-111111111111', 'tool' => 'offer_choice', 'input' => ['question' => 'Which?', 'first' => ['title' => 'Grouped', 'path' => $first], 'second' => ['title' => 'Columns', 'path' => $second]]]);
    Queue::assertPushed(OfferChoiceJob::class, function (OfferChoiceJob $job): bool {
        app()->call([$job, 'handle']);
        // A second delivery of the job finds the call answered.
        app()->call([$job, 'handle']);

        return true;
    });

    return $thread;
}

/** @return list<array<string, mixed>> */
function choiceAnswers(Thread $thread): array
{
    return array_values(array_filter(app(BrokerStreams::class)->commands("threads:{$thread->id}"), fn (array $command): bool => $command['type'] === 'tool_result'));
}

it('collects pages that Claude has only just written, named by file or by path', function () {
    $thread = offerFreshPages(['.yak-artifacts/shared/a.html' => '<h1>Grouped</h1>', '/workspace/.yak-artifacts/shared/b.html' => '<h1>Columns</h1>']);

    expect(ThreadDecision::query()->sole()->choice_options)->toMatchArray(['a' => ['title' => 'Grouped', 'path' => 'a.html'], 'b' => ['title' => 'Columns', 'path' => 'b.html']])
        ->and(Artifact::query()->shared()->pluck('filename')->sort()->values()->all())->toBe(['a.html', 'b.html'])
        ->and(choiceAnswers($thread))->toHaveCount(1)
        ->and(choiceAnswers($thread)[0]['is_error'])->toBeFalse();
});

it('names the page that is not in the sandbox either', function () {
    $thread = offerFreshPages(['a.html' => '<h1>Grouped</h1>', 'b.html' => null]);

    expect(ThreadDecision::query()->count())->toBe(0)
        ->and(choiceAnswers($thread))->toHaveCount(1)
        ->and(choiceAnswers($thread)[0]['is_error'])->toBeTrue()
        ->and(choiceAnswers($thread)[0]['content'])->toContain('Not found in .yak-artifacts/shared/: b.html.');
});
