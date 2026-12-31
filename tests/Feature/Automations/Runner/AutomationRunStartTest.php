<?php

use App\DataTransferObjects\StepGateResult;
use App\Enums\AutomationRunReason;
use App\Enums\AutomationRunState;
use App\Enums\BuiltInAutomation;
use App\Enums\ClaudeAccountStatus;
use App\Enums\RepositoryMode;
use App\Enums\RepositoryPermission;
use App\Enums\ThreadSource;
use App\Enums\ThreadTitleSource;
use App\Enums\ThreadVisibility;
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
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Automations\AutomationRunner;
use App\Services\Automations\AutomationStepGate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../Access/Scenarios.php';

beforeEach(function () {
    Queue::fake();
    $this->person = User::factory()->create();
    Repository::factory()->create(['slug' => 'acme/app']);
    $this->shared = ClaudeAccount::factory()->system()->create();
    $this->automation = Automation::factory()->active()->time()->create([
        'created_by_user_id' => $this->person->id,
        'repository' => 'acme/app',
        'claude_account_id' => $this->shared->id,
        'name' => 'Weekly report',
        'daily_limit' => 48,
    ]);
    $this->start = fn (AutomationRunReason $reason = AutomationRunReason::Time): AutomationRun => app(AutomationRunner::class)->start($this->automation->refresh(), $reason);
    $this->settle = fn (AutomationRun $run) => $run->update(['state' => AutomationRunState::Result, 'finished_at' => now()]);
    $this->threadOf = fn (AutomationRun $run): Thread => Thread::query()->withoutGlobalScopes()->findOrFail($run->thread_id);
});

it('starts, continues or skips a run by what the automation and its thread are now', function () {
    accessAreaScenarios([
        'starts a thread on the chosen account for the person who turned it on' => function (): void {
            $run = ($this->start)();
            $thread = ($this->threadOf)($run);

            expect($run->state)->toBe(AutomationRunState::Running)
                ->and($thread->source)->toBe(ThreadSource::Automation)
                ->and($thread->owner_user_id)->toBe($this->person->id)
                ->and($thread->created_by_user_id)->toBe($this->person->id)
                ->and($thread->claude_account_id)->toBe($this->shared->id)
                ->and($thread->title)->toBe('Weekly report')
                ->and($thread->title_source)->toBe(ThreadTitleSource::Typed)
                ->and($thread->automation_run_id)->toBe($run->id)
                ->and($thread->visibility)->toBe(ThreadVisibility::Team)
                ->and($thread->tasks()->first()->description)->toContain('Look at the weekly report');
        },
        'makes a private thread on the account of its person for a private automation' => function (): void {
            $personal = ClaudeAccount::factory()->create(['owner_user_id' => $this->person->id]);
            $this->automation->update(['is_private' => true, 'claude_account_id' => $personal->id]);

            expect(($this->threadOf)(($this->start)()))
                ->visibility->toBe(ThreadVisibility::Private)
                ->claude_account_id->toBe($personal->id);
        },
        'keeps 16384 characters of what came from outside' => function (): void {
            $run = app(AutomationRunner::class)->start($this->automation, AutomationRunReason::Call, str_repeat('é', 16385));

            expect(mb_strlen($run->payload))->toBe(16384);
        },
        'does not start while the last run works' => function (): void {
            ($this->start)();
            $second = ($this->start)();

            expect($second->state)->toBe(AutomationRunState::Skipped)
                ->and($second->headline)->toBe('The last run is still working.')
                ->and($second->finished_at)->not->toBeNull()
                ->and(Thread::query()->where('source', ThreadSource::Automation->value)->count())->toBe(1);
        },
        ...accessAreaRows('says why a run is skipped, up to the moment the reason ends', [
            'a built-in' => [fn ($run, Automation $automation) => $automation->update(['built_in' => BuiltInAutomation::SentryIssues->value]), 'A built-in runs on its own triggers.'],
            'it is off' => [fn ($run, Automation $automation) => $automation->update(['is_active' => false]), 'The automation is off.'],
            'it is off and a person runs it' => [fn ($run, Automation $automation) => $automation->update(['is_active' => false]), null, AutomationRunReason::Manual],
            'a question of just under seven days ago' => [fn ($run) => $run(['asked_at' => now()->subDays(7)->addMinute(), 'started_at' => now()->subDays(8)]), 'The last run waits for your answer.'],
            'a question of over seven days ago' => [fn ($run) => $run(['asked_at' => now()->subDays(7)->subMinute(), 'started_at' => now()->subDays(8)]), null],
            'a run that works for under six hours' => [fn ($run) => $run(['started_at' => now()->subHours(6)->addMinute()]), 'The last run is still working.'],
            'a run that works for over six hours' => [fn ($run) => $run(['started_at' => now()->subHours(6)->subMinute()]), null],
            'a run that works in a closed thread' => [fn ($run) => $run(['thread_id' => Thread::factory()->create(['status' => 'closed'])->id]), null],
            'a run that works in another repository' => [fn ($run) => $run(['repository' => 'acme/web']), null, AutomationRunReason::Time, 'acme/app'],
            'a run from before runs had a repository' => [fn ($run) => $run(['repository' => null]), 'The last run is still working.', AutomationRunReason::Time, 'acme/app'],
            'the limit of a day is used' => [function ($run, Automation $automation) {
                $automation->update(['daily_limit' => 2]);
                $run(['state' => AutomationRunState::Quiet, 'created_at' => now()->subDay()->addMinute()]);
                $run(['state' => AutomationRunState::Failed]);
            }, 'The limit of 2 runs a day is used.'],
            'runs that do not count toward the limit' => [function ($run, Automation $automation) {
                $automation->update(['daily_limit' => 2]);
                $run(['state' => AutomationRunState::Quiet]);
                $run(['state' => AutomationRunState::Quiet, 'created_at' => now()->subDay()->subMinute()]);
                $run(['state' => AutomationRunState::Skipped]);
                $run(['state' => AutomationRunState::Quiet, 'thread_id' => null]);
            }, null],
        ], function (Closure $given, ?string $reason, AutomationRunReason $why = AutomationRunReason::Time, ?string $repository = null): void {
            $thread = Thread::factory()->create();
            $run = fn (array $attributes = []) => AutomationRun::factory()->create(['automation_id' => $this->automation->id, 'thread_id' => $thread->id, ...$attributes]);
            $given($run, $this->automation);

            expect(app(AutomationRunner::class)->skipReason($this->automation->refresh(), $why, $repository))->toBe($reason);
        }),
        ...accessAreaRows('does not run for a card that changed after the person or the check saw it', [AutomationRunReason::Manual, AutomationRunReason::Check], function (AutomationRunReason $reason): void {
            $seen = $this->automation->refresh();
            Automation::query()->findOrFail($seen->id)->update(['prompt' => 'Something else']);

            $run = app(AutomationRunner::class)->start($seen, $reason, reading: 5.0);

            expect($run->state)->toBe(AutomationRunState::Skipped)
                ->and($run->headline)->toBe('It changed a moment ago.')
                ->and($run->reading)->toBeNull();
        }),
        'continues in the open thread of the same problem' => function (): void {
            $first = ($this->start)();
            ($this->settle)($first);

            $second = ($this->start)();

            expect($second->thread_id)->toBe($first->thread_id)
                ->and($second->state)->toBe(AutomationRunState::Running)
                ->and(Thread::query()->where('source', ThreadSource::Automation->value)->count())->toBe(1);
        },
        ...accessAreaRows('gets a thread of its own when the open one no longer fits', [
            'it changes hands' => [fn (Automation $automation) => $automation->forceFill(['created_by_user_id' => User::factory()->create()->id])->save()],
            'it becomes private' => [fn (Automation $automation) => $automation->update(['is_private' => true])],
            'it was private before' => [fn (Automation $automation, Thread $thread) => $thread->update(['visibility' => ThreadVisibility::Private])],
            'it works in another repository now' => [function (Automation $automation) {
                Repository::factory()->create(['slug' => 'acme/web']);
                $automation->update(['repository' => 'acme/web']);
            }],
            'the open thread runs on the account of a person' => [fn (Automation $automation, Thread $thread) => $thread->update(['claude_account_id' => ClaudeAccount::factory()->create(['owner_user_id' => $automation->created_by_user_id])->id])],
            'the thread is closed' => [fn (Automation $automation, Thread $thread) => $thread->update(['status' => 'closed'])],
        ], function (Closure $change): void {
            $first = ($this->start)();
            ($this->settle)($first);

            $change($this->automation->refresh(), ($this->threadOf)($first));
            $second = ($this->start)();

            expect($second->state)->toBe(AutomationRunState::Running)
                ->and($second->thread_id)->not->toBe($first->thread_id)
                ->and(($this->threadOf)($second)->owner_user_id)->toBe($this->automation->refresh()->created_by_user_id)
                ->and(($this->threadOf)($second)->isPrivate())->toBe($this->automation->is_private);
        }),
        'works in one repository of the list when the card says one' => function (): void {
            $this->automation->update(['repository_mode' => RepositoryMode::One, 'repositories' => ['acme/web', 'acme/app']]);

            expect(app(AutomationRunner::class)->tryRepository($this->automation))->toBe('acme/web');
        },
        'pauses the automation when the person who turned it on is gone' => function (): void {
            $this->automation->update(['created_by_user_id' => null]);

            $run = ($this->start)();

            expect($run->state)->toBe(AutomationRunState::Skipped)
                ->and($this->automation->refresh()->is_active)->toBeFalse()
                ->and($this->automation->paused_reason)->toBe('The person who turned it on is no longer here.')
                ->and($this->automation->next_run_at)->toBeNull();
        },
        'tells the person the cause when their Claude account is not usable' => function (): void {
            $this->shared->update(['status' => ClaudeAccountStatus::Invalid]);

            $run = ($this->start)(AutomationRunReason::Manual);

            expect($run->state)->toBe(AutomationRunState::Failed)->and($run->headline)->toContain('Claude account');
        },
        ...accessAreaRows('does not settle a run that waits behind the turn of an earlier run', [TurnCompleted::class, TurnFailed::class], function (string $event): void {
            $first = ($this->start)(AutomationRunReason::Manual);
            $thread = ($this->threadOf)($first);
            $task = $thread->tasks()->first();
            $running = TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $task->id, 'source' => 'automation']);
            ($this->settle)($first);

            $second = ($this->start)(AutomationRunReason::Manual);
            expect($second->thread_id)->toBe($thread->id)->and($second->state)->toBe(AutomationRunState::Running);

            event(new $event($running));
            expect($second->refresh()->state)->toBe(AutomationRunState::Running);

            $next = TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $task->id, 'source' => 'automation']);
            PendingSteeringMessage::drain($task, PendingSteeringMessage::queuedRequestsFor($thread)->get(), $next);
            event(new TurnCompleted($next));

            expect($second->refresh()->state)->toBe(AutomationRunState::Result);
        }),
        ...accessAreaRows('keeps the thread private and guarded for every sensitive connection that the check and the steps read', ['a step only' => false, 'a check and a step' => true], function (bool $hasCheck): void {
            $tools = ['tools' => [['name' => 'read_report', 'description' => '', 'inputSchema' => [], 'readOnly' => true]], 'access' => 'chosen'];
            $checked = Connection::factory()->sensitive()->create($tools);
            $stepped = Connection::factory()->sensitive()->create($tools);
            $checked->users()->attach($this->person->id);
            $stepped->users()->attach($this->person->id);
            $this->automation->update([
                'steps' => [['step' => 'connection_check', 'settings' => ['connection_id' => $stepped->id, 'tool' => 'read_report', 'path' => 'total']]],
                'check' => $hasCheck ? ['connectionId' => $checked->id, 'tool' => 'read_report', 'arguments' => [], 'path' => 'total', 'everyMinutes' => 60, 'rule' => ['kind' => 'above', 'value' => 1]] : null,
            ]);
            $this->mock(AutomationStepGate::class)->shouldReceive('run')->andReturn(new StepGateResult(true, 'The report reads 98765', ''));

            $run = ($this->start)(AutomationRunReason::Manual);

            expect(($this->threadOf)($run)->visibility)->toBe(ThreadVisibility::Private)
                ->and(DB::table('thread_connection_uses')->where('root_thread_id', $run->thread_id)->orderBy('connection_id')->pluck('connection_id')->all())
                ->toBe($hasCheck ? [$checked->id, $stepped->id] : [$stepped->id]);
        }),
    ], [$this->person, $this->shared, $this->automation], fn () => app()->forgetInstance(AutomationStepGate::class));
});

it('gets a thread of its own when its person cannot open all repositories of the open one', function () {
    $first = ($this->start)();
    ($this->settle)($first);
    askGitHubWhoOpensRepositories();
    letOpen(Repository::query()->where('slug', 'acme/app')->sole(), RepositoryPermission::Write, $this->person);
    $secret = Repository::factory()->create(['slug' => 'acme/secret']);
    ThreadRepository::factory()->context()->create(['thread_id' => $first->thread_id, 'repo' => $secret->slug]);

    $second = ($this->start)();

    expect($second->state)->toBe(AutomationRunState::Running)
        ->and($second->thread_id)->not->toBe($first->thread_id);
});
