<?php

use App\DataTransferObjects\ConnectionAnswer;
use App\DataTransferObjects\StepGateResult;
use App\DataTransferObjects\ThreadMessageInput;
use App\DataTransferObjects\YakToolCall;
use App\Enums\AutomationRunReason;
use App\Enums\AutomationRunState;
use App\Enums\ClaudeAccountStatus;
use App\Enums\MessageDelivery;
use App\Enums\ThreadLockHolder;
use App\Enums\ThreadVisibility;
use App\Enums\TurnState;
use App\Events\TurnCompleted;
use App\Events\TurnFailed;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\ClaudeAccount;
use App\Models\Connection;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Services\Automations\AutomationCheck;
use App\Services\Automations\AutomationRunner;
use App\Services\Automations\AutomationStepGate;
use App\Services\Automations\BuiltInAutomations;
use App\Services\Connections\ConnectionCaller;
use App\Services\Connections\ConnectionCheckReader;
use App\Services\Threads\QueuedMessageRunner;
use App\Services\Threads\ThreadMessageSender;
use App\Services\Threads\ThreadTurns;
use App\Services\Threads\TurnRequester;
use App\Services\Threads\YakToolRouter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';

beforeEach(function () {
    Queue::fake();
    Mail::fake();
    Repository::factory()->create(['slug' => 'acme/app']);
    $this->jane = User::factory()->create(['name' => 'Jane Cooper']);
    $this->priya = User::factory()->create(['name' => 'Priya Shah']);
    $this->admin = User::factory()->admin()->create(['name' => 'Sam Lee']);
    $this->shared = ClaudeAccount::factory()->system()->create();
    $this->automation = Automation::factory()->active()->time()->create([
        'created_by_user_id' => $this->jane->id,
        'repository' => 'acme/app',
        'claude_account_id' => $this->shared->id,
        'daily_limit' => 48,
    ]);
});

it('tells the person the cause when their Claude account is not usable', function () {
    $this->shared->update(['status' => ClaudeAccountStatus::Invalid]);

    $run = app(AutomationRunner::class)->start($this->automation->refresh(), AutomationRunReason::Manual);

    expect($run->state)->toBe(AutomationRunState::Failed)->and($run->headline)->toContain('Claude account');
});

it('does not settle a run that waits behind the turn of an earlier run', function (string $event) {
    $first = app(AutomationRunner::class)->start($this->automation->refresh(), AutomationRunReason::Manual);
    $thread = Thread::query()->findOrFail($first->thread_id);
    $running = TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $thread->tasks()->first()->id, 'source' => 'automation']);
    $first->update(['state' => AutomationRunState::Result, 'finished_at' => now()]);

    $second = app(AutomationRunner::class)->start($this->automation->refresh(), AutomationRunReason::Manual);
    expect($second->thread_id)->toBe($thread->id)->and($second->state)->toBe(AutomationRunState::Running);

    event($event === 'completed' ? new TurnCompleted($running) : new TurnFailed($running));

    expect($second->refresh()->state)->toBe(AutomationRunState::Running);

    $task = $thread->tasks()->first();
    $next = TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $task->id, 'source' => 'automation']);
    PendingSteeringMessage::drain($task, PendingSteeringMessage::queuedRequestsFor($thread)->get(), $next);
    event(new TurnCompleted($next));

    expect($second->refresh()->state)->toBe(AutomationRunState::Result);
})->with(['completed', 'failed']);

it('keeps the turns of people apart from a run that waits behind them', function () {
    $runner = app(AutomationRunner::class);
    $first = $runner->start($this->automation->refresh(), AutomationRunReason::Manual);
    $first->update(['state' => AutomationRunState::Result, 'finished_at' => now()->subHour()]);
    $thread = Thread::query()->findOrFail($first->thread_id);
    TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $thread->headTask()->id, 'source' => 'automation', 'turn_state' => TurnState::Completed]);
    Connection::factory()->create(['slug' => 'analytics', 'tools' => [['name' => 'delete_report', 'description' => '', 'inputSchema' => []]]]);
    fakeTurnCollaborators()['commands']->shouldReceive('startRunner', 'turn')->andReturnNull();

    $says = fn (User $person, string $text) => app(ThreadMessageSender::class)->send($thread->refresh(), $person, new ThreadMessageInput($text, null, null, null, MessageDelivery::AfterTurn, null));
    $mayWrite = fn (): bool => ! str_contains(app(YakToolRouter::class)->handle($thread->refresh(), new YakToolCall((string) Str::uuid(), 'connection_call', ['connection' => 'analytics', 'tool' => 'delete_report', 'arguments' => []]))->content, 'was not allowed to do that');
    $endTurn = function () use ($thread): void {
        $turn = ThreadTurns::activeTurn($thread);
        $turn->update(['turn_state' => TurnState::Completed, 'finished_at' => now()]);
        $thread->refresh()->forceFill(['lock_holder' => ThreadLockHolder::None, 'lock_turn_id' => null])->save();
        event(new TurnCompleted($turn));
        app(QueuedMessageRunner::class)->afterTurn($turn);
    };

    $says($this->jane, 'Delete the old report.');
    $says($this->priya, 'And the one before it.');
    $second = app(AutomationRunner::class)->start($this->automation->refresh(), AutomationRunReason::Manual);

    expect($second->thread_id)->toBe($thread->id)->and($mayWrite())->toBeTrue();
    $endTurn();
    expect(TurnRequester::userIdOf(ThreadTurns::activeTurn($thread)))->toBe($this->priya->id)
        ->and($mayWrite())->toBeTrue()
        ->and(app(YakToolRouter::class)->handle($thread->refresh(), new YakToolCall('f0', 'finish_run', ['outcome' => 'nothing']))->isError)->toBeTrue();
    $endTurn();

    expect($second->refresh()->state)->toBe(AutomationRunState::Running)
        ->and(ThreadTurns::activeTurn($thread)->driver_user_id)->toBe($this->jane->id)
        ->and($mayWrite())->toBeFalse();
    app(YakToolRouter::class)->handle($thread->refresh(), new YakToolCall('f1', 'finish_run', ['outcome' => 'result', 'headline' => 'Two reports are old']));
    expect($mayWrite())->toBeFalse();
    $endTurn();
    expect($second->refresh()->headline)->toBe('Two reports are old');

    $says($this->jane, 'Delete them.');
    expect($mayWrite())->toBeTrue();
});

function readingsOf(array $numbers): void
{
    $answers = new ArrayIterator($numbers);
    app()->instance(ConnectionCaller::class, new class($answers) extends ConnectionCaller
    {
        public function __construct(public ArrayIterator $answers) {}

        public function call(Connection $connection, ?User $user, string $tool, array $arguments, ?int $threadId = null, ?string $callId = null, bool $isPrivate = false): ConnectionAnswer
        {
            $number = $this->answers->current();
            $this->answers->next();

            return new ConnectionAnswer((string) $number, false);
        }
    });
    app()->instance(ConnectionCheckReader::class, new class extends ConnectionCheckReader
    {
        public function number(string $text, string $path): ?float
        {
            return (float) $text;
        }
    });
}

function checkAutomation(Connection $connection, User $creator, ClaudeAccount $account): Automation
{
    return Automation::factory()->active()->check()->create([
        'created_by_user_id' => $creator->id,
        'repository' => 'acme/app',
        'claude_account_id' => $account->id,
        'check' => ['connectionId' => $connection->id, 'tool' => 'read_report', 'arguments' => [], 'path' => 'total', 'everyMinutes' => 60, 'rule' => ['kind' => 'above', 'value' => 100, 'window' => 3]],
        'daily_limit' => 48,
    ]);
}

it('tells an incident that began while the last run still worked once the run is over', function () {
    $connection = Connection::factory()->create(['tools' => [['name' => 'read_report', 'description' => '', 'inputSchema' => [], 'readOnly' => true]]]);
    $automation = checkAutomation($connection, $this->jane, $this->shared);
    readingsOf([150, 50, 150, 160, 170]);
    $check = app(AutomationCheck::class);

    $first = $check->run($automation->refresh());
    $check->run($automation->refresh());
    $skipped = $check->run($automation->refresh());

    expect($skipped->state)->toBe(AutomationRunState::Skipped);

    $first->update(['state' => AutomationRunState::Quiet, 'finished_at' => now()]);
    $check->run($automation->refresh());

    expect($automation->runs()->whereNotNull('thread_id')->count())->toBe(2);
});

it('keeps a sensitive reading of a check out of the sight of people who may not use the connection', function () {
    $connection = Connection::factory()->sensitive()->create(['access' => 'chosen', 'tools' => [['name' => 'read_report', 'description' => '', 'inputSchema' => [], 'readOnly' => true]]]);
    $connection->users()->attach($this->jane->id);
    $automation = checkAutomation($connection, $this->jane, $this->shared);
    readingsOf([98765]);

    $run = app(AutomationCheck::class)->run($automation->refresh());
    $thread = Thread::query()->withoutGlobalScopes()->findOrFail($run->thread_id);

    expect($thread->visibility)->toBe(ThreadVisibility::Private)
        ->and(DB::table('thread_connection_uses')->where('root_thread_id', $thread->id)->where('connection_id', $connection->id)->exists())->toBeTrue();
    $this->actingAs($this->priya)->get(route('threads.show', $thread->public_id))->assertForbidden();
});

it('keeps the thread of a connection_check step on a sensitive connection private, as a check would', function () {
    $connection = Connection::factory()->sensitive()->create(['access' => 'chosen', 'tools' => [['name' => 'read_report', 'description' => '', 'inputSchema' => [], 'readOnly' => true]]]);
    $connection->users()->attach($this->jane->id);
    $automation = Automation::factory()->active()->time()->create([
        'created_by_user_id' => $this->jane->id, 'repository' => 'acme/app', 'claude_account_id' => $this->shared->id,
        'steps' => [['step' => 'connection_check', 'settings' => ['connection_id' => $connection->id, 'tool' => 'read_report', 'path' => 'total', 'above' => 100]]],
    ]);
    $gate = Mockery::mock(AutomationStepGate::class);
    $gate->shouldReceive('run')->andReturn(new StepGateResult(true, 'The report reads 98765', ''));
    app()->instance(AutomationStepGate::class, $gate);

    $run = app(AutomationRunner::class)->start($automation->refresh(), AutomationRunReason::Time);

    expect(Thread::query()->withoutGlobalScopes()->findOrFail($run->thread_id)->visibility)->toBe(ThreadVisibility::Private);
});

it('guards every sensitive connection a run reads, from its check and its steps', function () {
    $tools = ['tools' => [['name' => 'read_report', 'description' => '', 'inputSchema' => [], 'readOnly' => true]], 'access' => 'chosen'];
    $checked = Connection::factory()->sensitive()->create($tools);
    $stepped = Connection::factory()->sensitive()->create($tools);
    $checked->users()->attach($this->jane->id);
    $stepped->users()->attach($this->jane->id);
    $automation = checkAutomation($checked, $this->jane, $this->shared);
    $automation->update(['steps' => [['step' => 'connection_check', 'settings' => ['connection_id' => $stepped->id, 'tool' => 'read_report', 'path' => 'total']]]]);
    $gate = Mockery::mock(AutomationStepGate::class);
    $gate->shouldReceive('run')->andReturn(new StepGateResult(true, 'Both read', ''));
    app()->instance(AutomationStepGate::class, $gate);

    $run = app(AutomationRunner::class)->start($automation->refresh(), AutomationRunReason::Manual);

    expect(DB::table('thread_connection_uses')->where('root_thread_id', $run->thread_id)->pluck('connection_id')->sort()->values()->all())->toBe([$checked->id, $stepped->id]);
});

it('does not let an admin run instructions that the person it acts for never agreed to', function () {
    $this->actingAs($this->admin)->patch(route('automations.update', $this->automation), ['prompt' => 'Do something else'])->assertRedirect();
    expect($this->automation->refresh()->is_active)->toBeFalse();

    $this->actingAs($this->admin)->post(route('automations.run-now', $this->automation), ['revision' => $this->automation->revision()])->assertSessionHasErrors('automation');

    expect($this->automation->runs()->count())->toBe(0);
});

it('shows an admin only the name and the switch of a private automation', function () {
    $personal = ClaudeAccount::factory()->create(['owner_user_id' => $this->jane->id]);
    $this->automation->update(['is_private' => true, 'claude_account_id' => $personal->id, 'prompt' => 'My private prompt', 'name' => 'Weekly numbers', 'paused_reason' => 'Analytics needs somebody to sign in again.']);

    $this->actingAs($this->admin)->get(route('automations.index'))
        ->assertInertia(fn (Assert $page) => $page->has('automations', 1, fn (Assert $row) => $row->where('id', $this->automation->public_id)->where('name', 'Weekly numbers')->where('isActive', true)->where('createdBy', $this->jane->name)->where('isNameOnly', true)));
    $this->actingAs($this->jane)->get(route('automations.index'))
        ->assertInertia(fn (Assert $page) => $page->has('automations', 1, fn (Assert $row) => $row->where('prompt', 'My private prompt')->where('canEdit', true)->etc()));
});

it('says what Try it now did, and why a run did not happen', function () {
    $this->actingAs($this->jane);

    $this->post(route('automations.run-now', $this->automation), ['revision' => $this->automation->refresh()->revision()])->assertSessionHas('success', 'It started a run.');
    $run = $this->automation->runs()->sole();
    expect(session('flashLink'))->toBe(['label' => 'Open the thread', 'href' => route('threads.show', $run->thread)]);

    $this->post(route('automations.run-now', $this->automation), ['revision' => $this->automation->refresh()->revision()])->assertSessionHas('error', 'The last run is still working.');
    $this->getJson(route('automations.runs', $this->automation))->assertJsonPath('runs.0.headline', 'The last run is still working.');
    $this->actingAs($this->priya)->getJson(route('automations.runs', $this->automation))->assertJsonPath('runs.0.headline', 'The last run is still working.');
});

it('loads the page with the same number of queries for one automation as for many', function () {
    $queries = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($this->jane)->get(route('automations.index'))->assertOk();

        return count(DB::getQueryLog());
    };
    $connection = Connection::factory()->create(['access' => 'chosen']);
    $connection->users()->attach($this->jane->id);
    $read = fn (Automation $automation) => AutomationRun::factory()->count(2)->create(['automation_id' => $automation->id, 'state' => AutomationRunState::Quiet, ...$automation->readingColumns(80)]);
    $read(checkAutomation($connection, $this->jane, $this->shared));
    // The rows of the built-in jobs are made once, on first use; the count is of a page that finds them.
    app(BuiltInAutomations::class)->ensureRows();
    $one = $queries();
    Automation::factory()->count(5)->active()->time()->create(['created_by_user_id' => $this->jane->id, 'claude_account_id' => $this->shared->id]);
    Automation::factory()->count(3)->active()->time()->sequence(['repository' => 'acme/app'], ['repository' => 'acme/docs'], ['repository' => null])->create(['created_by_user_id' => $this->priya->id]);
    collect([1, 2, 3])->each(fn () => $read(checkAutomation($connection, $this->jane, $this->shared)));

    expect($queries())->toBe($one);
});
