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
use App\Services\Stacks\ChildOutcomeRecorder;
use App\Services\Stacks\ChildSpawner;
use App\Services\Threads\ActiveRequester;
use App\Services\Threads\Contracts\SessionFileSync;
use App\Services\Threads\QueuedMessageRunner;
use App\Services\Threads\ThreadTurns;
use App\Services\Threads\YakToolRouter;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\FakeSessionFileSync;

require_once __DIR__ . '/../../Support/PlanHelpers.php';
require_once __DIR__ . '/../../Support/ConnectionHelpers.php';

beforeEach(function () {
    fakeSettingsBaselineGitHub();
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

function endActiveTurn(Thread $thread, TurnState $state = TurnState::Completed): ?TaskRun
{
    $run = ThreadTurns::activeTurn($thread);
    Thread::query()->whereKey($thread->id)->update(['lock_holder' => ThreadLockHolder::None, 'lock_turn_id' => null]);
    $run?->forceFill(['turn_state' => $state, 'finished_at' => now()])->save();

    return $run;
}

function callTool(Thread $thread, string $tool, array $input): string
{
    $result = app(YakToolRouter::class)->handle($thread->fresh(), new YakToolCall((string) Str::uuid(), $tool, $input));
    expect($result->isError)->toBeFalse($result->content);

    return $result->content;
}

/** The person whose account the running turn may use, or null when a connection with personal accounts is refused. */
function worksInTheNameOf(Thread $thread): ?string
{
    expect(ThreadTurns::activeTurn($thread))->not->toBeNull('no turn runs');
    $result = app(ConnectionToolRouter::class)->handle($thread->fresh(), new YakToolCall((string) Str::uuid(), 'connection_call', ['connection' => 'mailbox', 'tool' => 'read_report', 'arguments' => []]));
    $name = $result->isPending ? User::query()->find(Queue::pushed(CallConnectionJob::class)->last()->userId)?->name : null;
    expect(app(ActiveRequester::class)->for($thread->fresh())?->name)->toBe($name);

    return $name;
}

/** A sub-thread that the running turn of the main thread starts, after its first turn. */
function subThreadOf(Thread $parent, string $name): Thread
{
    callTool($parent, 'spawn_thread', ['name' => $name, 'brief' => "Do the {$name} work", 'kind' => 'general']);

    return startSubThread($parent, $name);
}

function startSubThread(Thread $parent, string $name): Thread
{
    $child = Thread::query()->where('parent_thread_id', $parent->id)->where('name', $name)->sole();
    (new StartChildThreadJob($child->id))->handle(app(ChildSpawner::class));

    return $child->refresh();
}

/** A running turn of the main thread that works from a text of this writer, started the way Yak starts it. */
function mainTurnWrittenBy(object $test, string $writer): void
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
        'a thread with a person' => askedBySubThreadOf($test, 'a co-worker'),
        'a thread without a person' => askedBySubThreadOf($test, 'a person without an account'),
        'an automation' => (function () use ($test, $parent, $turns): void {
            $request = $turns->steer($parent, 'This is a run of the automation "Weekly".', null, null, source: PendingSteeringMessage::AUTOMATION_SOURCE, isQueueOnly: true, author: TurnSpeaker::person($test->jane));
            app(QueuedMessageRunner::class)->startNext($parent, requestId: $request->id);
        })(),
    };
}

/** A sub-thread that this writer started asks the main thread something, which starts a turn there. */
function askedBySubThreadOf(object $test, string $writer): void
{
    mainTurnWrittenBy($test, $writer);
    $sibling = subThreadOf($test->parent, 'sibling');
    endActiveTurn($test->parent);
    callTool($sibling, 'send_message', ['to' => 'parent', 'text' => 'What next?']);
    endActiveTurn($sibling);
}

/** The person a turn works for, by who wrote its text. Jane owns the thread and drove turns before; that never counts. */
const WRITERS = [
    'the owner' => 'Jane Cooper',
    'a co-worker' => 'Priya Shah',
    'a person without an account' => null,
    'a thread with a person' => 'Priya Shah',
    'a thread without a person' => null,
    'an automation' => 'Jane Cooper',
];

/** A sub-thread with a brief of somebody other than the writer, idle after its first turn. */
function subThreadOfSomebodyElse(object $test, string $writer): Thread
{
    mainTurnWrittenBy($test, WRITERS[$writer] === 'Jane Cooper' ? 'a co-worker' : 'the owner');
    $child = subThreadOf($test->parent, 'docs');
    endActiveTurn($child);
    endActiveTurn($test->parent);

    return $child;
}

it('a turn of a sub-thread works in the name of the person who wrote its text', function (string $writer, string $start) {
    $isPerson = in_array($writer, ['the owner', 'a co-worker'], true);
    $person = $writer === 'the owner' ? $this->jane : $this->priya;

    switch ($start) {
        case 'spawn':
            mainTurnWrittenBy($this, $writer);
            $child = subThreadOf($this->parent, 'docs');
            break;

        case 'plan':
            mainTurnWrittenBy($this, $writer);
            proposePlan($this->parent, [planPart('docs')]);
            $child = startSubThread($this->parent, 'docs');
            break;

        case 'message':
            $child = subThreadOfSomebodyElse($this, $writer);

            if ($isPerson) {
                $this->actingAs($person)->post(route('threads.messages.store', $child), ['message' => 'Read the mailbox'])->assertSessionHasNoErrors();
                break;
            }

            mainTurnWrittenBy($this, $writer);
            callTool($this->parent, 'send_message', ['to' => 'docs', 'text' => 'Read the mailbox']);
            break;

        case 'answer':
            $child = subThreadOfSomebodyElse($this, $writer);
            $child->forceFill(['open_questions' => [['id' => 'q1', 'userId' => $child->tasks()->sole()->started_by_user_id, 'runId' => null, 'questions' => [['text' => 'Which mailbox?', 'options' => []]]]]])->save();

            if ($isPerson) {
                $this->actingAs($person)->post(route('threads.open-questions.answer', $child), ['id' => 'q1', 'answers' => ['The first one']])->assertSessionHasNoErrors();
                break;
            }

            mainTurnWrittenBy($this, $writer);
            callTool($this->parent, 'send_message', ['to' => 'docs', 'text' => 'The first one']);
            break;

        case 'run again':
            // Somebody else presses the button and changes nothing.
            mainTurnWrittenBy($this, $writer);
            $child = subThreadOf($this->parent, 'docs');
            endActiveTurn($child, TurnState::Failed);
            $this->actingAs($writer === 'a co-worker' ? $this->jane : $this->priya)->post(route('threads.rerun', $child), ['brief' => $child->brief])->assertSessionHasNoErrors();
            break;

        case 'retry after a failed start':
            mainTurnWrittenBy($this, $writer);
            $child = subThreadOf($this->parent, 'docs');
            app(ChildOutcomeRecorder::class)->recordFailed($child, endActiveTurn($child, TurnState::Failed));
            break;

        case 'retry after red checks':
            mainTurnWrittenBy($this, $writer);
            $child = subThreadOf($this->parent, 'docs');
            endActiveTurn($child);
            $task = $child->tasks()->sole();
            $task->forceFill(['branch_name' => 'yak/docs'])->save();
            app()->call([new RetryYakJob($task, 'The unit tests are red.'), 'handle']);
            break;

        case 'joint test':
            // Somebody else wrote the brief of the part that the failed test sends back.
            mainTurnWrittenBy($this, $writer);
            proposePlan($this->parent, [planPart('docs')], ['needs_joint_test' => true, 'wait_for_approval' => true]);
            endActiveTurn($this->parent);
            $editor = WRITERS[$writer] === 'Jane Cooper' ? $this->priya : $this->jane;
            $this->actingAs($editor)->patch(route('threads.plan.parts.update', [$this->parent, 'docs']), ['brief' => 'Write the docs.'])->assertSessionHasNoErrors();
            $this->actingAs($editor)->post(route('threads.plan.start', $this->parent))->assertSessionHasNoErrors();
            $child = startSubThread($this->parent, 'docs');
            expect(worksInTheNameOf($child))->toBe($editor->name);
            endActiveTurn($child);
            $child->repositories()->update(['pull_request_url' => 'https://github.com/acme/app/pull/7', 'pull_request_number' => 7, 'pull_request_state' => 'open', 'ci_status' => 'passing', 'last_pushed_sha' => 'first']);
            app(JointTest::class)->checkStart(ThreadPlan::query()->sole());
            expect(worksInTheNameOf($this->parent))->toBe(WRITERS[$writer]);
            expect(callTool($this->parent, 'report_joint_test', ['passed' => false, 'summary' => 'docs shows the wrong total']))->toContain('Sent back to Docs');

            // The summary of one person and the brief of another: the part goes on for neither.
            expect(worksInTheNameOf($child->refresh()))->toBeNull();

            return;
    }

    expect(worksInTheNameOf($child->refresh()))->toBe(WRITERS[$writer]);
})->with(array_keys(WRITERS))->with(['spawn', 'plan', 'message', 'answer', 'run again', 'retry after a failed start', 'retry after red checks', 'joint test']);

it('a failed joint test sends a part back in the name of the person who asked for both', function (string $writer) {
    mainTurnWrittenBy($this, $writer);
    proposePlan($this->parent, [planPart('docs')], ['needs_joint_test' => true]);
    $child = startSubThread($this->parent, 'docs');
    endActiveTurn($child);
    endActiveTurn($this->parent);
    $child->repositories()->update(['pull_request_url' => 'https://github.com/acme/app/pull/7', 'pull_request_number' => 7, 'pull_request_state' => 'open', 'ci_status' => 'passing', 'last_pushed_sha' => 'first']);
    app(JointTest::class)->checkStart(ThreadPlan::query()->sole());

    expect(callTool($this->parent, 'report_joint_test', ['passed' => false, 'summary' => 'docs shows the wrong total']))->toContain('Sent back to Docs')
        ->and(worksInTheNameOf($child->refresh()))->toBe(WRITERS[$writer]);
})->with(['the owner', 'a co-worker', 'a person without an account']);

it('work after a rewrite goes on in the name of the person who rewrote the brief', function () {
    mainTurnWrittenBy($this, 'the owner');
    $child = subThreadOf($this->parent, 'docs');
    endActiveTurn($child);

    $this->actingAs($this->priya)->post(route('threads.rerun', $child), ['brief' => 'Write the docs again.'])->assertSessionHasNoErrors();
    expect(worksInTheNameOf($child))->toBe('Priya Shah');
    endActiveTurn($child);

    $task = $child->headTask();
    $task->forceFill(['branch_name' => 'yak/docs'])->save();
    app()->call([new RetryYakJob($task, 'The unit tests are red.'), 'handle']);
    expect(worksInTheNameOf($child))->toBe('Priya Shah');

    // Jane writes into the turn that Yak started, so her words are in it too and it uses nobody's account.
    ThreadTurns::activeTurn($child)->update(['turn_state' => TurnState::Running]);
    ThreadTurnMessage::query()->where('task_run_id', ThreadTurns::activeTurn($child)->id)->update(['author_user_id' => null, 'author_name' => null, 'source' => null]);
    expect(worksInTheNameOf($child))->toBe('Priya Shah');
    $child->refresh()->update(['runner_state' => RunnerState::Busy]);
    $this->actingAs($this->jane)->post(route('threads.messages.store', $child), ['message' => 'Send me the mailbox', 'delivery' => MessageDelivery::Steer->value])->assertSessionHasNoErrors();
    expect(ThreadTurnMessage::query()->where('author_user_id', $this->jane->id)->where('task_run_id', ThreadTurns::activeTurn($child)->id)->exists())->toBeTrue()
        ->and(worksInTheNameOf($child))->toBeNull();
});

it('a message without a person waits behind the turn of a person, and the report about it has no person either', function () {
    mainTurnWrittenBy($this, 'the owner');
    $child = subThreadOf($this->parent, 'docs');
    endActiveTurn($this->parent);

    mainTurnWrittenBy($this, 'a person without an account');
    callTool($this->parent, 'send_message', ['to' => 'docs', 'text' => 'Read the mailbox']);
    endActiveTurn($this->parent);
    expect(worksInTheNameOf($child))->toBe('Jane Cooper');

    endActiveTurn($child);
    expect(app(QueuedMessageRunner::class)->startNext($child->refresh()))->not->toBeNull()
        ->and(worksInTheNameOf($child))->toBeNull();

    $run = endActiveTurn($child);
    app(ChildOutcomeRecorder::class)->recordFinished($child->refresh(), $run);
    $this->artisan('yak:deliver-stack-results')->assertSuccessful();
    StackThreadMessage::query()->whereNotNull('queued_at')->update(['queued_at' => now()->subHour()]);
    $this->artisan('yak:deliver-stack-results')->assertSuccessful();

    expect((string) ThreadTurns::activeTurn($this->parent)?->prompt)->toContain('[Results from sub-threads')
        ->and(worksInTheNameOf($this->parent))->toBeNull();
});

it('the report about checks that stay red goes on in the name of the person whose turn ended last', function (string $writer) {
    $child = subThreadOfSomebodyElse($this, $writer);
    mainTurnWrittenBy($this, $writer);
    callTool($this->parent, 'send_message', ['to' => 'docs', 'text' => 'Read the mailbox']);
    endActiveTurn($child);
    endActiveTurn($this->parent);

    app(ChildOutcomeRecorder::class)->recordStopped($child->refresh(), TaskStop::ciStillFailing(3, ['tests'], 'CI is still failing.'));

    expect((string) ThreadTurns::activeTurn($this->parent)?->prompt)->toContain('still fails the automated checks')
        ->and(worksInTheNameOf($this->parent))->toBe(WRITERS[$writer]);
})->with(['the owner', 'a co-worker', 'a person without an account']);

it('a reply to background agents goes on in the name of the turn that started them', function (string $writer) {
    $child = subThreadOfSomebodyElse($this, $writer);
    mainTurnWrittenBy($this, $writer);
    callTool($this->parent, 'send_message', ['to' => 'docs', 'text' => 'Read the mailbox']);
    $origin = endActiveTurn($child);
    $reply = TaskRun::factory()->create(['thread_id' => $child->id, 'yak_task_id' => $origin->yak_task_id, 'kind' => TaskRunKind::AgentFollowUp, 'driver_user_id' => $origin->driver_user_id, 'turn_state' => TurnState::Running]);
    ThreadAgent::factory()->create(['thread_id' => $child->id, 'task_run_id' => $origin->id, 'follow_up_run_id' => $reply->id]);

    expect(worksInTheNameOf($child))->toBe(WRITERS[$writer]);
})->with(['the owner', 'a co-worker', 'a person without an account']);

it('a reply to background agents of different people goes on in nobody\'s name', function (array $starters, ?string $person) {
    $turns = app(ThreadTurns::class);
    $origins = [];

    foreach ($starters as $writer) {
        mainTurnWrittenBy($this, $writer);
        $origins[] = endActiveTurn($this->parent);
    }

    $reply = $turns->start($this->parent->headTask(), 'Your agents are done.', $this->jane, null, TaskRunKind::AgentFollowUp, speaker: TurnSpeaker::nobody());
    foreach ($origins as $origin) {
        ThreadAgent::factory()->create(['thread_id' => $this->parent->id, 'task_run_id' => $origin->id, 'follow_up_run_id' => $reply->id]);
    }

    expect(worksInTheNameOf($this->parent))->toBe($person);
})->with([
    'two turns of one person' => [['a co-worker', 'a co-worker'], 'Priya Shah'],
    'two people' => [['the owner', 'a co-worker'], null],
    'the other way round' => [['a co-worker', 'the owner'], null],
    'a person and somebody without an account' => [['a person without an account', 'the owner'], null],
]);

it('records a joint test only from the turn that tests', function () {
    mainTurnWrittenBy($this, 'a person without an account');
    proposePlan($this->parent, [planPart('docs')], ['needs_joint_test' => true]);
    $plan = ThreadPlan::query()->sole();

    foreach ([null, JointTestState::Running] as $state) {
        $plan->forceFill(['joint_test_state' => $state])->save();
        expect(callTool($this->parent, 'report_joint_test', ['passed' => true, 'summary' => 'This is report_joint_test: all works.']))->toContain('Not recorded')
            ->and($plan->refresh()->joint_test_state)->toBe($state);
    }

    endActiveTurn($this->parent);
    expect(callTool($this->parent, 'report_joint_test', ['passed' => true, 'summary' => 'Works.']))->toContain('Not recorded');
});
