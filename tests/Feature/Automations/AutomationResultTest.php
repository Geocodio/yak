<?php

use App\DataTransferObjects\YakToolCall;
use App\Enums\AutomationRunReason;
use App\Enums\AutomationRunState;
use App\Enums\ThreadListFilter;
use App\Enums\ThreadStatus;
use App\Enums\TurnState;
use App\Events\TurnCompleted;
use App\Events\TurnFailed;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\ClaudeAccount;
use App\Models\Connection;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Services\Automations\AutomationOutcomes;
use App\Services\Automations\AutomationRunner;
use App\Services\Push\ThreadPush;
use App\Services\Threads\ThreadList;
use App\Services\Threads\YakToolRouter;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    $this->person = User::factory()->create();
    $this->colleague = User::factory()->create();
    Repository::factory()->create(['slug' => 'acme/app']);
    $this->automation = Automation::factory()->active()->time()->create([
        'created_by_user_id' => $this->person->id,
        'repository' => 'acme/app',
        'claude_account_id' => ClaudeAccount::factory()->system()->create()->id,
        'tell_user_ids' => [$this->person->id, $this->colleague->id],
        'daily_limit' => 48,
    ]);
    $this->start = fn () => app(AutomationRunner::class)->start($this->automation->refresh(), AutomationRunReason::Time);
    $this->finish = fn (Thread $thread, array $input) => app(YakToolRouter::class)->handle($thread, new YakToolCall('f1', 'finish_run', $input));
    $this->endTurn = function (Thread $thread): void {
        $turn = $thread->runs()->latest('id')->first() ?? TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $thread->tasks()->first()->id, 'source' => 'automation']);
        $turn->update(['turn_state' => TurnState::Completed, 'finished_at' => now()]);
        event(new TurnCompleted($turn));
    };
});

it('nothing closes the thread, hides it and sends nothing', function () {
    $pushes = Mockery::mock(ThreadPush::class);
    $pushes->shouldNotReceive('send');
    app()->instance(ThreadPush::class, $pushes);
    Mail::shouldReceive('raw')->never();

    $run = ($this->start)();
    $thread = Thread::query()->findOrFail($run->thread_id);

    expect(ThreadList::for($this->person, ThreadListFilter::Mine)['threads'])->toHaveCount(1);

    ($this->finish)($thread, ['outcome' => 'nothing']);
    ($this->endTurn)($thread);

    $thread->refresh();

    expect($run->refresh()->state)->toBe(AutomationRunState::Quiet)
        ->and($thread->status)->toBe(ThreadStatus::Closed)
        ->and($thread->close_reason)->toBe('automation_quiet')
        ->and(ThreadList::for($this->person, ThreadListFilter::Mine)['threads'])->toBe([])
        ->and(ThreadList::for($this->person, ThreadListFilter::Closed)['threads'])->toBe([]);
});

it('result sends one message to the people in Tell', function () {
    $sent = [];
    Mail::shouldReceive('raw')->andReturnUsing(function (string $text) use (&$sent): void {
        $sent[] = $text;
    });

    $run = ($this->start)();
    $thread = Thread::query()->findOrFail($run->thread_id);

    ($this->finish)($thread, ['outcome' => 'result', 'headline' => 'Invites fell by a fifth']);
    ($this->finish)($thread, ['outcome' => 'result', 'headline' => 'Invites fell by a fifth']);
    ($this->endTurn)($thread);

    expect($sent)->toHaveCount(2)
        ->and($sent[0])->toContain('Invites fell by a fifth')
        ->and($run->refresh()->state)->toBe(AutomationRunState::Result)
        ->and($run->headline)->toBe('Invites fell by a fifth')
        ->and($thread->refresh()->status)->toBe(ThreadStatus::Open);
});

it('a private thread tells only the people who can open it, without its text', function () {
    $personal = ClaudeAccount::factory()->create(['owner_user_id' => $this->person->id]);
    $this->automation->update(['is_private' => true, 'claude_account_id' => $personal->id]);
    $sent = [];
    Mail::shouldReceive('raw')->andReturnUsing(function (string $text, $callback) use (&$sent): void {
        $sent[] = $text;
    });

    $thread = Thread::query()->withoutGlobalScopes()->findOrFail(($this->start)()->thread_id);
    ($this->finish)($thread, ['outcome' => 'result', 'headline' => 'Secret numbers']);

    expect($sent)->toHaveCount(1)->and($sent[0])->not->toContain('Secret numbers');
});

it('a run that ends without a report is told as a result', function () {
    Mail::shouldReceive('raw')->twice();

    $run = ($this->start)();
    ($this->endTurn)(Thread::query()->findOrFail($run->thread_id));

    expect($run->refresh()->state)->toBe(AutomationRunState::Result)->and($run->headline)->toBe('The run ended without a report.');
});

it('a run that fails twice pauses and tells the person', function () {
    $sent = [];
    Mail::shouldReceive('raw')->andReturnUsing(function (string $text) use (&$sent): void {
        $sent[] = $text;
    });

    foreach ([1, 2] as $unused) {
        $run = ($this->start)();
        $thread = Thread::query()->findOrFail($run->thread_id);
        event(new TurnFailed(TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $thread->tasks()->first()->id, 'source' => 'automation'])));
        expect($run->refresh()->state)->toBe(AutomationRunState::Failed);
    }

    $automation = $this->automation->refresh();

    expect($automation->is_active)->toBeFalse()
        ->and($automation->paused_reason)->toBe('Two runs in a row failed.')
        ->and($automation->next_run_at)->toBeNull()
        ->and($sent)->toHaveCount(1)
        ->and($sent[0])->toContain('paused');
});

it('pauses after as many failed runs in a row as its guardrail says, counting only runs since it was turned back on', function () {
    Mail::shouldReceive('raw');
    $this->automation->forceFill(['guardrails' => ['failure_pause' => 3]])->save();
    $fail = function (): void {
        $run = ($this->start)();
        $thread = Thread::query()->findOrFail($run->thread_id);
        event(new TurnFailed(TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $thread->tasks()->first()->id, 'source' => 'automation'])));
        $run->automation->runs()->whereKey($run->id)->update(['state' => AutomationRunState::Failed]);
    };

    $fail();
    $fail();
    expect($this->automation->refresh()->is_active)->toBeTrue();

    $this->automation->forceFill(['resumed_at' => now()->addSecond()])->save();
    $this->travel(2)->seconds();
    $fail();
    expect($this->automation->refresh()->is_active)->toBeTrue();

    $fail();
    $fail();
    expect($this->automation->refresh())->is_active->toBeFalse()->paused_reason->toBe('3 runs in a row failed.');
});

it('one failed run does not pause the automation', function () {
    $run = ($this->start)();
    $thread = Thread::query()->findOrFail($run->thread_id);
    event(new TurnFailed(TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $thread->tasks()->first()->id, 'source' => 'automation'])));

    expect($this->automation->refresh()->is_active)->toBeTrue();
});

it('a connection tool that writes is refused unless it was allowed at turn-on', function () {
    Connection::factory()->create(['slug' => 'analytics', 'name' => 'Analytics', 'tools' => [
        ['name' => 'read_report', 'description' => '', 'inputSchema' => [], 'annotations' => ['readOnlyHint' => true]],
        ['name' => 'delete_report', 'description' => '', 'inputSchema' => []],
    ]]);
    $thread = Thread::query()->findOrFail(($this->start)()->thread_id);
    $call = fn (string $tool) => app(YakToolRouter::class)->handle($thread, new YakToolCall('c-' . $tool, 'connection_call', ['connection' => 'analytics', 'tool' => $tool, 'arguments' => []]));

    $refused = $call('delete_report');
    $read = $call('read_report');

    expect($refused->isError)->toBeTrue()
        ->and($refused->content)->toContain('not allowed')
        ->and($read->content)->not->toContain('not allowed');

    $this->automation->update(['allowed_writes' => ['analytics.delete_report']]);
    AutomationRun::query()->update(['state' => AutomationRunState::Quiet]);
    $thread = Thread::query()->findOrFail(($this->start)()->thread_id);
    $call = fn (string $tool) => app(YakToolRouter::class)->handle($thread, new YakToolCall('c-' . $tool, 'connection_call', ['connection' => 'analytics', 'tool' => $tool, 'arguments' => []]));

    expect($call('delete_report')->content)->not->toContain('not allowed');
});

it('finish_run outside an automation run says so', function () {
    $result = app(YakToolRouter::class)->handle(Thread::factory()->create(), new YakToolCall('f1', 'finish_run', ['outcome' => 'nothing']));

    expect($result->isError)->toBeTrue();
});

it('counts failures in a row per repository, so one failed tick in two repositories does not pause it', function () {
    $automation = $this->automation->refresh();
    $outcomes = app(AutomationOutcomes::class);
    $runIn = fn (string $repository): AutomationRun => AutomationRun::factory()->create(['automation_id' => $automation->id, 'repository' => $repository, 'state' => AutomationRunState::Running]);

    $outcomes->failed($runIn('acme/app'), 'Broke');
    $outcomes->failed($runIn('acme/api'), 'Broke');
    expect($automation->refresh()->is_active)->toBeTrue();

    $outcomes->failed($runIn('acme/api'), 'Broke again');
    expect($automation->refresh()->is_active)->toBeFalse();
});
