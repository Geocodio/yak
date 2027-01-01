<?php

use App\DataTransferObjects\TaskStop;
use App\DataTransferObjects\TurnSpeaker;
use App\DataTransferObjects\YakToolCall;
use App\Enums\ConnectionAuth;
use App\Enums\JointTestState;
use App\Enums\MessageDelivery;
use App\Enums\RunnerState;
use App\Enums\TaskRunKind;
use App\Enums\ThreadLockHolder;
use App\Enums\ThreadSandboxState;
use App\Enums\TurnState;
use App\Jobs\Connections\CallConnectionJob;
use App\Jobs\RetryYakJob;
use App\Jobs\StartChildThreadJob;
use App\Models\Connection;
use App\Models\ConnectionCredential;
use App\Models\PendingSteeringMessage;
use App\Models\StackThreadMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadAgent;
use App\Models\ThreadPlan;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Connections\ConnectionToolRouter;
use App\Services\Plans\JointTest;
use App\Services\PullRequestDescription\DescriptionSections;
use App\Services\Stacks\ChildOutcomeRecorder;
use App\Services\Stacks\ChildSpawner;
use App\Services\Threads\ActiveRequester;
use App\Services\Threads\Contracts\SessionFileSync;
use App\Services\Threads\QueuedMessageRunner;
use App\Services\Threads\ThreadTurns;
use App\Services\Threads\YakToolRouter;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\FakeSessionFileSync;

require_once __DIR__ . '/../../Support/PlanHelpers.php';
require_once __DIR__ . '/../../Support/ConnectionHelpers.php';

beforeEach(function () {
    fakeSettingsBaselineGitHub();
    Http::fake(['api.github.com/repos/*/git/trees/*' => Http::response(['tree' => [], 'truncated' => false])]);
    resolveHostsPublicly();
    app()->instance(SessionFileSync::class, new FakeSessionFileSync);
    $this->parent = planParent(['sandbox_container' => 'yak-thread-parent', 'sandbox_state' => ThreadSandboxState::Running]);

    $connection = Connection::factory()->personal()->create(['slug' => 'mailbox', 'name' => 'Mailbox', 'auth' => ConnectionAuth::Token]);
    foreach (['jane' => 'Jane Cooper', 'priya' => 'Priya Shah'] as $key => $name) {
        $this->{$key} = User::factory()->create(['name' => $name]);
        ConnectionCredential::factory()->create(['connection_id' => $connection->id, 'user_id' => $this->{$key}->id, 'secret' => ['token' => "{$key}-token"]]);
    }

    // Jane started the thread and drove its first turn.
    $this->parent->update(['owner_user_id' => $this->jane->id, 'created_by_user_id' => $this->jane->id]);
    $this->parent->headTask()->update(['source' => 'dashboard', 'started_by_user_id' => $this->jane->id]);
    TaskRun::factory()->create(['thread_id' => $this->parent->id, 'yak_task_id' => $this->parent->headTask()->id, 'turn_state' => TurnState::Completed, 'driver_user_id' => $this->jane->id]);
});

function stackNewsEndTurn(Thread $thread, TurnState $state = TurnState::Completed): ?TaskRun
{
    $run = ThreadTurns::activeTurn($thread);
    Thread::query()->whereKey($thread->id)->update(['lock_holder' => ThreadLockHolder::None, 'lock_turn_id' => null]);
    $run?->forceFill(['turn_state' => $state, 'finished_at' => now()])->save();

    return $run;
}

function stackNewsTool(Thread $thread, string $tool, array $input): string
{
    $result = app(YakToolRouter::class)->handle($thread->fresh(), new YakToolCall((string) Str::uuid(), $tool, $input));
    expect($result->isError)->toBeFalse($result->content);

    return $result->content;
}

/** The person whose account the running turn may use, or null when a connection with personal accounts is refused. */
function stackNewsWorksFor(Thread $thread): ?string
{
    expect(ThreadTurns::activeTurn($thread))->not->toBeNull('no turn runs');
    $result = app(ConnectionToolRouter::class)->handle($thread->fresh(), new YakToolCall((string) Str::uuid(), 'connection_call', ['connection' => 'mailbox', 'tool' => 'read_report', 'arguments' => []]));
    $name = $result->isPending ? User::query()->find(Queue::pushed(CallConnectionJob::class)->last()->userId)?->name : null;
    expect(app(ActiveRequester::class)->for($thread->fresh())?->name)->toBe($name);

    return $name;
}

/** A sub-thread that the running turn of the main thread starts, after its first turn. */
function stackNewsSubThread(Thread $parent, string $name): Thread
{
    stackNewsTool($parent, 'spawn_thread', ['name' => $name, 'brief' => "Do the {$name} work", 'kind' => 'general']);

    return stackNewsStartSubThread($parent, $name);
}

function stackNewsStartSubThread(Thread $parent, string $name): Thread
{
    $child = Thread::query()->where('parent_thread_id', $parent->id)->where('name', $name)->sole();
    (new StartChildThreadJob($child->id))->handle(app(ChildSpawner::class));

    return $child->refresh();
}

/** A running turn of the main thread that works from a text of this writer, started the way Yak starts it. */
function stackNewsMainTurn(object $test, string $writer): void
{
    $parent = $test->parent->refresh();
    $turns = app(ThreadTurns::class);

    match ($writer) {
        'the owner' => $turns->start($parent->headTask(), 'Do it', $test->jane, null),
        'a co-worker' => $turns->start($parent->headTask(), 'Do it', $test->priya, null),
        // Sam Lee has no Yak account and replies in Slack. The follow-up keeps Jane as its starter, and she is the driver of the turn.
        'a person without an account' => (function () use ($test, $parent, $turns): void {
            $head = $parent->headTask();
            $followUp = YakTask::factory()->success()->create(['thread_id' => $parent->id, 'parent_task_id' => $head->id, 'source' => 'slack', 'author_name' => 'Sam Lee', 'started_by_user_id' => $test->jane->id, 'repo' => $parent->repo]);
            $turns->start($followUp, 'Read the mailbox', $test->jane, null, speaker: TurnSpeaker::forTask($followUp));
        })(),
        'a thread with a person' => stackNewsAskedBySubThread($test, 'a co-worker'),
        'a thread without a person' => stackNewsAskedBySubThread($test, 'a person without an account'),
        'an automation' => (function () use ($test, $parent, $turns): void {
            $request = $turns->steer($parent, 'This is a run of the automation "Weekly".', null, null, source: PendingSteeringMessage::AUTOMATION_SOURCE, isQueueOnly: true, author: TurnSpeaker::person($test->jane));
            app(QueuedMessageRunner::class)->startNext($parent, requestId: $request->id);
        })(),
    };
}

/** A sub-thread that this writer started asks the main thread something, which starts a turn there. */
function stackNewsAskedBySubThread(object $test, string $writer): void
{
    stackNewsMainTurn($test, $writer);
    $sibling = stackNewsSubThread($test->parent, 'sibling');
    stackNewsEndTurn($test->parent);
    stackNewsTool($sibling, 'send_message', ['to' => 'parent', 'text' => 'What next?']);
    stackNewsEndTurn($sibling);
}

/** The person a turn works for, by who wrote its text. Jane owns the thread and drove turns before; that never counts. */
const STACK_NEWS_WRITERS = [
    'the owner' => 'Jane Cooper',
    'a co-worker' => 'Priya Shah',
    'a person without an account' => null,
    'a thread with a person' => 'Priya Shah',
    'a thread without a person' => null,
    'an automation' => 'Jane Cooper',
];

/** A sub-thread with a brief of somebody other than the writer, idle after its first turn. */
function stackNewsSubThreadOfSomebodyElse(object $test, string $writer): Thread
{
    stackNewsMainTurn($test, STACK_NEWS_WRITERS[$writer] === 'Jane Cooper' ? 'a co-worker' : 'the owner');
    $child = stackNewsSubThread($test->parent, 'docs');
    stackNewsEndTurn($child);
    stackNewsEndTurn($test->parent);

    return $child;
}

it('a turn of a sub-thread works in the name of the person who wrote its text', function (string $writer, string $start) {
    $isPerson = in_array($writer, ['the owner', 'a co-worker'], true);
    $person = $writer === 'the owner' ? $this->jane : $this->priya;

    switch ($start) {
        case 'spawn':
            stackNewsMainTurn($this, $writer);
            $child = stackNewsSubThread($this->parent, 'docs');
            break;

        case 'plan':
            stackNewsMainTurn($this, $writer);
            proposePlan($this->parent, [planPart('docs')]);
            $child = stackNewsStartSubThread($this->parent, 'docs');
            break;

        case 'message':
            $child = stackNewsSubThreadOfSomebodyElse($this, $writer);

            if ($isPerson) {
                $this->actingAs($person)->post(route('threads.messages.store', $child), ['message' => 'Read the mailbox'])->assertSessionHasNoErrors();
                break;
            }

            stackNewsMainTurn($this, $writer);
            stackNewsTool($this->parent, 'send_message', ['to' => 'docs', 'text' => 'Read the mailbox']);
            break;

        case 'answer':
            $child = stackNewsSubThreadOfSomebodyElse($this, $writer);
            $child->forceFill(['open_questions' => [['id' => 'q1', 'userId' => $child->tasks()->sole()->started_by_user_id, 'runId' => null, 'questions' => [['text' => 'Which mailbox?', 'options' => []]]]]])->save();

            if ($isPerson) {
                $this->actingAs($person)->post(route('threads.open-questions.answer', $child), ['id' => 'q1', 'answers' => ['The first one']])->assertSessionHasNoErrors();
                break;
            }

            stackNewsMainTurn($this, $writer);
            stackNewsTool($this->parent, 'send_message', ['to' => 'docs', 'text' => 'The first one']);
            break;

        case 'run again':
            // Somebody else presses the button and changes nothing.
            stackNewsMainTurn($this, $writer);
            $child = stackNewsSubThread($this->parent, 'docs');
            stackNewsEndTurn($child, TurnState::Failed);
            $this->actingAs($writer === 'a co-worker' ? $this->jane : $this->priya)->post(route('threads.rerun', $child), ['brief' => $child->brief])->assertSessionHasNoErrors();
            break;

        case 'retry after a failed start':
            stackNewsMainTurn($this, $writer);
            $child = stackNewsSubThread($this->parent, 'docs');
            app(ChildOutcomeRecorder::class)->recordFailed($child, stackNewsEndTurn($child, TurnState::Failed));
            break;

        case 'retry after red checks':
            stackNewsMainTurn($this, $writer);
            $child = stackNewsSubThread($this->parent, 'docs');
            stackNewsEndTurn($child);
            $task = $child->tasks()->sole();
            $task->forceFill(['branch_name' => 'yak/docs'])->save();
            app()->call([new RetryYakJob($task, 'The unit tests are red.'), 'handle']);
            break;

        case 'joint test':
            // Somebody else wrote the brief of the part that the failed test sends back.
            stackNewsMainTurn($this, $writer);
            proposePlan($this->parent, [planPart('docs')], ['needs_joint_test' => true, 'wait_for_approval' => true]);
            stackNewsEndTurn($this->parent);
            $editor = STACK_NEWS_WRITERS[$writer] === 'Jane Cooper' ? $this->priya : $this->jane;
            $this->actingAs($editor)->patch(route('threads.plan.parts.update', [$this->parent, 'docs']), ['brief' => 'Write the docs.'])->assertSessionHasNoErrors();
            $this->actingAs($editor)->post(route('threads.plan.start', $this->parent))->assertSessionHasNoErrors();
            $child = stackNewsStartSubThread($this->parent, 'docs');
            expect(stackNewsWorksFor($child))->toBe($editor->name);
            stackNewsEndTurn($child);
            $child->repositories()->update(['pull_request_url' => 'https://github.com/acme/app/pull/7', 'pull_request_number' => 7, 'pull_request_state' => 'open', 'ci_status' => 'passing', 'last_pushed_sha' => 'first']);
            app(JointTest::class)->checkStart(ThreadPlan::query()->sole());
            expect(stackNewsWorksFor($this->parent))->toBe(STACK_NEWS_WRITERS[$writer]);
            expect(stackNewsTool($this->parent, 'report_joint_test', ['passed' => false, 'summary' => 'docs shows the wrong total']))->toContain('Sent back to Docs');

            // The summary of one person and the brief of another: the part goes on for neither.
            expect(stackNewsWorksFor($child->refresh()))->toBeNull();

            return;
    }

    expect(stackNewsWorksFor($child->refresh()))->toBe(STACK_NEWS_WRITERS[$writer]);
})->with(function (): iterable {
    // Every writer on the first path; on the others a person who is not the owner and a writer without a person.
    $paths = [
        'spawn' => ['the owner', 'a co-worker', 'a person without an account', 'a thread with a person', 'a thread without a person', 'an automation'],
        'plan' => ['a co-worker', 'a person without an account', 'an automation'],
        'message' => ['a co-worker', 'a thread with a person', 'a person without an account', 'an automation'],
        'answer' => ['a co-worker', 'a person without an account'],
        'run again' => ['a co-worker', 'a person without an account'],
        'retry after a failed start' => ['a co-worker', 'a person without an account'],
        'retry after red checks' => ['a co-worker', 'a person without an account'],
        'joint test' => ['a co-worker', 'a person without an account'],
    ];

    foreach ($paths as $start => $writers) {
        foreach ($writers as $writer) {
            yield "{$start}, {$writer}" => [$writer, $start];
        }
    }
});

it('a failed joint test sends a part back in the name of the person who asked for both', function (string $writer) {
    stackNewsMainTurn($this, $writer);
    proposePlan($this->parent, [planPart('docs')], ['needs_joint_test' => true]);
    $child = stackNewsStartSubThread($this->parent, 'docs');
    stackNewsEndTurn($child);
    stackNewsEndTurn($this->parent);
    $child->repositories()->update(['pull_request_url' => 'https://github.com/acme/app/pull/7', 'pull_request_number' => 7, 'pull_request_state' => 'open', 'ci_status' => 'passing', 'last_pushed_sha' => 'first']);
    app(JointTest::class)->checkStart(ThreadPlan::query()->sole());

    expect(stackNewsTool($this->parent, 'report_joint_test', ['passed' => false, 'summary' => 'docs shows the wrong total']))->toContain('Sent back to Docs')
        ->and(stackNewsWorksFor($child->refresh()))->toBe(STACK_NEWS_WRITERS[$writer]);
})->with(['a co-worker', 'a person without an account']);

it('work after a rewrite goes on in the name of the person who rewrote the brief', function () {
    stackNewsMainTurn($this, 'the owner');
    $child = stackNewsSubThread($this->parent, 'docs');
    stackNewsEndTurn($child);

    $this->actingAs($this->priya)->post(route('threads.rerun', $child), ['brief' => 'Write the docs again.'])->assertSessionHasNoErrors();
    expect(stackNewsWorksFor($child))->toBe('Priya Shah');
    stackNewsEndTurn($child);

    $task = $child->headTask();
    $task->forceFill(['branch_name' => 'yak/docs'])->save();
    app()->call([new RetryYakJob($task, 'The unit tests are red.'), 'handle']);
    expect(stackNewsWorksFor($child))->toBe('Priya Shah');

    // Jane writes into the turn that Yak started, so her words are in it too and it uses nobody's account.
    ThreadTurns::activeTurn($child)->update(['turn_state' => TurnState::Running]);
    ThreadTurnMessage::query()->where('task_run_id', ThreadTurns::activeTurn($child)->id)->update(['author_user_id' => null, 'author_name' => null, 'source' => null]);
    expect(stackNewsWorksFor($child))->toBe('Priya Shah');
    $child->refresh()->update(['runner_state' => RunnerState::Busy]);
    $this->actingAs($this->jane)->post(route('threads.messages.store', $child), ['message' => 'Send me the mailbox', 'delivery' => MessageDelivery::Steer->value])->assertSessionHasNoErrors();
    expect(ThreadTurnMessage::query()->where('author_user_id', $this->jane->id)->where('task_run_id', ThreadTurns::activeTurn($child)->id)->exists())->toBeTrue()
        ->and(stackNewsWorksFor($child))->toBeNull();
});

it('a message without a person waits behind the turn of a person, and the report about it has no person either', function () {
    stackNewsMainTurn($this, 'the owner');
    $child = stackNewsSubThread($this->parent, 'docs');
    stackNewsEndTurn($this->parent);

    stackNewsMainTurn($this, 'a person without an account');
    stackNewsTool($this->parent, 'send_message', ['to' => 'docs', 'text' => 'Read the mailbox']);
    stackNewsEndTurn($this->parent);
    expect(stackNewsWorksFor($child))->toBe('Jane Cooper');

    stackNewsEndTurn($child);
    expect(app(QueuedMessageRunner::class)->startNext($child->refresh()))->not->toBeNull()
        ->and(stackNewsWorksFor($child))->toBeNull();

    $run = stackNewsEndTurn($child);
    app(ChildOutcomeRecorder::class)->recordFinished($child->refresh(), $run);
    $this->artisan('yak:deliver-stack-results')->assertSuccessful();
    StackThreadMessage::query()->whereNotNull('queued_at')->update(['queued_at' => now()->subHour()]);
    $this->artisan('yak:deliver-stack-results')->assertSuccessful();

    expect((string) ThreadTurns::activeTurn($this->parent)?->prompt)->toContain('[Results from sub-threads')
        ->and(stackNewsWorksFor($this->parent))->toBeNull();
});

it('the report about checks that stay red goes on in the name of the person whose turn ended last', function (string $writer) {
    $child = stackNewsSubThreadOfSomebodyElse($this, $writer);
    stackNewsMainTurn($this, $writer);
    stackNewsTool($this->parent, 'send_message', ['to' => 'docs', 'text' => 'Read the mailbox']);
    stackNewsEndTurn($child);
    stackNewsEndTurn($this->parent);

    app(ChildOutcomeRecorder::class)->recordStopped($child->refresh(), TaskStop::ciStillFailing(3, ['tests'], 'CI is still failing.'));

    expect((string) ThreadTurns::activeTurn($this->parent)?->prompt)->toContain('still fails CI')
        ->and(stackNewsWorksFor($this->parent))->toBe(STACK_NEWS_WRITERS[$writer]);
})->with(['a co-worker', 'a person without an account']);

it('a reply to background agents goes on in the name of the turn that started them', function (string $writer) {
    $child = stackNewsSubThreadOfSomebodyElse($this, $writer);
    stackNewsMainTurn($this, $writer);
    stackNewsTool($this->parent, 'send_message', ['to' => 'docs', 'text' => 'Read the mailbox']);
    $origin = stackNewsEndTurn($child);
    $reply = TaskRun::factory()->create(['thread_id' => $child->id, 'yak_task_id' => $origin->yak_task_id, 'kind' => TaskRunKind::AgentFollowUp, 'driver_user_id' => $origin->driver_user_id, 'turn_state' => TurnState::Running]);
    ThreadAgent::factory()->create(['thread_id' => $child->id, 'task_run_id' => $origin->id, 'follow_up_run_id' => $reply->id]);

    expect(stackNewsWorksFor($child))->toBe(STACK_NEWS_WRITERS[$writer]);
})->with(['a co-worker', 'a person without an account']);

it('a reply to background agents of different people goes on in nobody\'s name', function (array $starters, ?string $person) {
    $turns = app(ThreadTurns::class);
    $origins = [];

    foreach ($starters as $writer) {
        stackNewsMainTurn($this, $writer);
        $origins[] = stackNewsEndTurn($this->parent);
    }

    $reply = $turns->start($this->parent->headTask(), 'Your agents are done.', $this->jane, null, TaskRunKind::AgentFollowUp, speaker: TurnSpeaker::nobody());
    foreach ($origins as $origin) {
        ThreadAgent::factory()->create(['thread_id' => $this->parent->id, 'task_run_id' => $origin->id, 'follow_up_run_id' => $reply->id]);
    }

    expect(stackNewsWorksFor($this->parent))->toBe($person);
})->with([
    'two turns of one person' => [['a co-worker', 'a co-worker'], 'Priya Shah'],
    'two people' => [['the owner', 'a co-worker'], null],
    'the other way round' => [['a co-worker', 'the owner'], null],
    'a person and somebody without an account' => [['a person without an account', 'the owner'], null],
]);

it('records a joint test only from the turn that tests', function () {
    stackNewsMainTurn($this, 'a person without an account');
    proposePlan($this->parent, [planPart('docs')], ['needs_joint_test' => true]);
    $plan = ThreadPlan::query()->sole();

    foreach ([null, JointTestState::Running] as $state) {
        $plan->forceFill(['joint_test_state' => $state])->save();
        expect(stackNewsTool($this->parent, 'report_joint_test', ['passed' => true, 'summary' => 'This is report_joint_test: all works.']))->toContain('Not recorded')
            ->and($plan->refresh()->joint_test_state)->toBe($state);
    }

    stackNewsEndTurn($this->parent);
    expect(stackNewsTool($this->parent, 'report_joint_test', ['passed' => true, 'summary' => 'Works.']))->toContain('Not recorded');
});

it('records the person of the running turn on a sub-thread that it starts, and names them on its pull request', function (): void {
    stackNewsMainTurn($this, 'a co-worker');
    $run = ThreadTurns::activeTurn($this->parent);

    $child = stackNewsSubThread($this->parent, 'docs');
    $task = $child->tasks()->sole();

    expect($task->started_by_user_id)->toBe($this->priya->id)
        ->and($child->spawned_by_task_run_id)->toBe($run->id)
        ->and($child->created_by_user_id)->toBe($this->jane->id)
        ->and(app(ActiveRequester::class)->for($this->parent)?->id)->toBe($this->priya->id)
        ->and(DescriptionSections::header($task->refresh()))->toContain('Requested by **Priya Shah**.');
});
