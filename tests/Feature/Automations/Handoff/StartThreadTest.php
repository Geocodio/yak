<?php

use App\Enums\AutomationDraftState;
use App\Enums\AutomationEffectKind;
use App\Enums\AutomationRunState;
use App\Enums\StartMode;
use App\Enums\TaskMode;
use App\Enums\ThreadSource;
use App\Enums\ThreadStatus;
use App\Enums\ThreadTitleSource;
use App\Enums\ThreadVisibility;
use App\Enums\TurnState;
use App\Models\Automation;
use App\Models\AutomationDraft;
use App\Models\AutomationRun;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\AgentJobDispatcher;
use App\Services\Automations\AutomationAccess;
use App\Services\Automations\AutomationHandOff;
use App\Services\Automations\AutomationNotice;
use App\Services\Automations\Tools\StartThreadHandler;
use App\Services\Threads\ThreadNotificationGuard;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    $this->setUpScenario = function (): void {
        Queue::fake();
        Mail::fake();
        $this->person = User::factory()->create();
        $this->repository = Repository::factory()->create(['slug' => 'acme/app']);
        $this->other = Repository::factory()->create(['slug' => 'acme/api']);
        $this->shared = ClaudeAccount::factory()->system()->create();
        $this->automation = Automation::factory()->active()->time()->create([
            'created_by_user_id' => $this->person->id, 'repository' => 'acme/app', 'claude_account_id' => $this->shared->id, 'start_mode' => StartMode::ByItself,
        ]);
        $this->run = handoffAreaRun($this->automation);
    };
    ($this->setUpScenario)();

    // Each scenario of a test starts from the same empty state, without the cost of another app start.
    $this->nextScenario = function (): void {
        DB::rollBack();
        DB::beginTransaction();
        Cache::flush();
        auth()->forgetGuards();
        session()->flush();
        foreach ([AgentJobDispatcher::class, AutomationNotice::class, AutomationAccess::class] as $class) {
            app()->forgetInstance($class);
        }
        freezeTestClock();
        ($this->setUpScenario)();
    };
});

function handoffAreaRun(Automation $automation, array $attributes = []): AutomationRun
{
    $run = AutomationRun::factory()->create(['automation_id' => $automation->id, 'repository' => 'acme/app', ...$attributes]);
    $run->update(['thread_id' => Thread::factory()->create(['repo' => 'acme/app', 'automation_run_id' => $run->id])->id]);

    return $run;
}

function handoffAreaStart(AutomationRun $run, array $input = []): object
{
    return app(StartThreadHandler::class)->handle(Thread::query()->findOrFail($run->thread_id), ['title' => 'Fix the flaky test', 'what' => 'Make it stable.', 'kind' => 'fix', 'key' => 'flaky-1', ...$input]);
}

function handoffAreaStarted(string $key = 'flaky-1'): Thread
{
    return Thread::query()->withoutGlobalScopes()->where('automation_key', $key)->sole();
}

it('starts a top-level thread for the person it acts for, private when the automation or run is', function (): void {
    (function (): void {
        $linkedBeforeDispatch = null;
        $this->mock(AgentJobDispatcher::class)->shouldReceive('dispatch')->once()->andReturnUsing(function (YakTask $task) use (&$linkedBeforeDispatch): void {
            $linkedBeforeDispatch = Thread::query()->whereKey($task->thread_id)->value('started_by_run_id');
        });

        $result = handoffAreaStart($this->run, ['title' => ' Fix the flaky test ']);

        $thread = handoffAreaStarted();
        expect($result->isError)->toBeFalse()
            ->and($result->content)->toBe("Started thread {$thread->public_id}: \"Fix the flaky test\". It works on its own now; do not start it again.")
            ->and($linkedBeforeDispatch)->toBe($this->run->id)
            ->and($thread)->started_by_run_id->toBe($this->run->id)->automation_run_id->toBeNull()->parent_thread_id->toBeNull()
            ->owner_user_id->toBe($this->person->id)->claude_account_id->toBe($this->shared->id)
            ->visibility->toBe(ThreadVisibility::Team)->source->toBe(ThreadSource::Automation)
            ->title->toBe('Fix the flaky test')->title_source->toBe(ThreadTitleSource::Typed)->repo->toBe('acme/app')
            ->and(YakTask::query()->where('thread_id', $thread->id)->sole()->mode)->toBe(TaskMode::Fix)
            ->and($this->run->effects()->sole()->kind)->toBe(AutomationEffectKind::ThreadStarted);
    })->call($this);

    ($this->nextScenario)();
    (function (): void {
        handoffAreaStart($this->run, ['title' => str_repeat('t', 121), 'key' => str_repeat('k', 101)]);

        expect(handoffAreaStarted(str_repeat('k', 100))->title)->toBe(str_repeat('t', 120));
    })->call($this);

    foreach (['private automation' => true, 'private run thread' => false] as $row) {
        ($this->nextScenario)();
        (function (bool $isPrivateAutomation): void {
            if ($isPrivateAutomation) {
                $this->automation->update(['is_private' => true, 'claude_account_id' => ClaudeAccount::factory()->create(['owner_user_id' => $this->person->id])->id]);
            } else {
                Thread::query()->whereKey($this->run->thread_id)->update(['visibility' => ThreadVisibility::Private, 'owner_user_id' => $this->person->id]);
            }

            handoffAreaStart($this->run->fresh());

            expect(handoffAreaStarted()->visibility)->toBe(ThreadVisibility::Private);
        })->call($this, ...array_values(is_array($row) ? $row : [$row]));
    }
});

it('keeps the rules of a sensitive connection that the run read, also when a person starts its draft', function (): void {
    foreach ([StartMode::ByItself, StartMode::Draft] as $index => $mode) {
        $index === 0 || ($this->nextScenario)();
        $this->automation->update(['start_mode' => $mode]);
        $runThread = Thread::query()->findOrFail($this->run->thread_id);
        $runThread->forceFill(['visibility' => ThreadVisibility::Private, 'owner_user_id' => $this->person->id])->save();
        readsSensitiveConnection($runThread);

        app(StartThreadHandler::class)->handle($runThread, ['title' => 'Fix the flaky test', 'what' => 'Make it stable.', 'key' => 'flaky-1', 'kind' => 'fix']);

        if ($mode === StartMode::Draft) {
            $this->actingAs($this->person);
            app(AutomationHandOff::class)->startDraft($this->automation->drafts()->sole(), $this->person);
        }

        $thread = Thread::query()->withoutGlobalScopes()->where('automation_key', 'flaky-1')->sole();
        expect($thread->visibility)->toBe(ThreadVisibility::Private)
            ->and(app(ThreadNotificationGuard::class)->hidesContent($thread))->toBeTrue();
    }
});

it('saves a draft instead, or refuses when it never starts threads, the input is incomplete or no run is working', function (): void {
    (function (): void {
        $this->automation->update(['start_mode' => StartMode::Draft]);
        $this->mock(AutomationNotice::class)->shouldReceive('tellResult')->once()->withArgs(fn (AutomationRun $run, Thread $thread, string $headline): bool => $headline === 'A draft waits for you to start it: Fix the flaky test');

        $result = handoffAreaStart($this->run->fresh(), ['kind' => 'research']);

        expect($result->isError)->toBeFalse()
            ->and(AutomationDraft::query()->sole())->state->toBe(AutomationDraftState::Waiting)->key->toBe('flaky-1')->kind->toBe('research')->title->toBe('Fix the flaky test')
            ->automation_run_id->toBe($this->run->id)->payload->toBe(['what' => 'Make it stable.', 'repo' => 'acme/app'])
            ->and(AutomationDraft::query()->sole()->expires_at->equalTo(now()->addDays(7)->startOfSecond()))->toBeTrue()
            ->and(Thread::query()->where('automation_key', 'flaky-1')->exists())->toBeFalse()
            ->and($this->run->effects()->sole()->kind)->toBe(AutomationEffectKind::DraftCreated);
    })->call($this);

    foreach ([
        'start mode' => [['start_mode' => StartMode::Never]],
        'outcome level for threads' => [['start_mode' => StartMode::ByItself, 'outcomes' => ['threads' => 'never']]],
    ] as $row) {
        ($this->nextScenario)();
        (function (array $card): void {
            $this->automation->update($card);

            $result = handoffAreaStart($this->run->fresh());

            expect($result->isError)->toBeTrue()->and($result->content)->toContain('may not start threads')->toContain('suggest_change');
        })->call($this, ...array_values(is_array($row) ? $row : [$row]));
    }

    ($this->nextScenario)();
    (function (): void {
        foreach (['mockup' => ['kind' => 'mockup'], 'no title' => ['title' => ' '], 'nothing to do' => ['what' => ''], 'no key' => ['key' => '']] as $case => $input) {
            expect(str_contains(handoffAreaStart($this->run, $input)->content, 'needs a title'))->toBeTrue($case);
        }

        expect(Thread::query()->where('started_by_run_id', $this->run->id)->exists())->toBeFalse();
    })->call($this);

    ($this->nextScenario)();
    (function (): void {
        $outside = app(StartThreadHandler::class)->handle(Thread::factory()->create(), ['title' => 't', 'what' => 'w', 'kind' => 'fix', 'key' => 'k']);
        TaskRun::factory()->create(['thread_id' => $this->run->thread_id, 'turn_state' => TurnState::Running]);
        $this->run->update(['after_turn_id' => 999999]);
        $later = handoffAreaStart($this->run);
        $this->run->update(['after_turn_id' => 0, 'state' => AutomationRunState::Result]);
        $ended = handoffAreaStart($this->run);

        expect($outside->isError)->toBeTrue()->and($outside->content)->toBe('start_thread is only for a run of an automation.')
            ->and($later->isError)->toBeTrue()->and($later->content)->toContain('still going')
            ->and($ended->isError)->toBeTrue()->and($ended->content)->toContain('still going')
            ->and(Thread::query()->whereNotNull('started_by_run_id')->exists())->toBeFalse();
    })->call($this);
});

it('refuses past the limits of threads per run, open threads and the pull request budget', function (): void {
    (function (): void {
        $this->automation->update(['guardrails' => ['threads_per_run' => 2]]);

        expect(handoffAreaStart($this->run->fresh(), ['key' => 'a'])->isError)->toBeFalse();
        AutomationDraft::factory()->create(['automation_id' => $this->automation->id, 'automation_run_id' => $this->run->id]);
        $result = handoffAreaStart($this->run->fresh(), ['key' => 'b']);

        expect($result->isError)->toBeTrue()->and($result->content)->toContain('This run has started 2 threads already, and a run may start 2.');
    })->call($this);

    ($this->nextScenario)();
    (function (): void {
        $this->automation->update(['guardrails' => ['open_at_once' => 1]]);
        AutomationDraft::factory()->count(3)->create(['automation_id' => $this->automation->id]);

        expect(handoffAreaStart($this->run->fresh(), ['key' => 'a'])->isError)->toBeFalse();
        $result = handoffAreaStart(handoffAreaRun($this->automation), ['key' => 'b']);

        expect($result->isError)->toBeTrue()->and($result->content)->toContain('1 may be open at once');
    })->call($this);

    ($this->nextScenario)();
    (function (): void {
        $this->automation->update(['repository_mode' => 'list', 'repositories' => ['acme/app', 'acme/api'], 'guardrails' => ['open_at_once' => 5, 'repositories' => ['acme/app' => ['open_at_once' => 1]]]]);
        $run = $this->run->fresh();
        expect(handoffAreaStart($run, ['key' => 'a'])->isError)->toBeFalse();

        $refused = handoffAreaStart($run, ['key' => 'b']);
        $elsewhere = handoffAreaStart($run, ['key' => 'c', 'repo' => 'acme/api']);

        expect($refused->isError)->toBeTrue()->and($refused->content)->toContain('in acme/app are still open, and 1 may be open there at once')
            ->and($elsewhere->isError)->toBeFalse()
            ->and(handoffAreaStarted('c')->repo)->toBe('acme/api');
    })->call($this);

    ($this->nextScenario)();
    (function (): void {
        $this->repository->update(['automation_pr_budget' => 0]);

        $fix = handoffAreaStart($this->run);
        $research = handoffAreaStart($this->run, ['kind' => 'research', 'key' => 'look']);

        expect($fix->isError)->toBeTrue()->and($fix->content)->toContain('may not open pull requests in acme/app')
            ->and($research->isError)->toBeFalse()
            ->and(YakTask::query()->where('thread_id', handoffAreaStarted('look')->id)->sole()->mode)->toBe(TaskMode::Research);
    })->call($this);

    ($this->nextScenario)();
    (function (): void {
        $this->repository->update(['automation_pr_budget' => 1]);
        $started = Thread::factory()->create(['repo' => 'acme/app', 'started_by_run_id' => AutomationRun::factory()->create()->id]);
        ThreadRepository::factory()->withPullRequest()->create(['thread_id' => $started->id, 'repo' => 'acme/app']);

        $result = handoffAreaStart($this->run);

        expect($result->isError)->toBeTrue()->and($result->content)->toContain('already have 1 pull requests open');
    })->call($this);
});

it('refuses the same work again until it is free', function (): void {
    (function (): void {
        expect(handoffAreaStart($this->run)->isError)->toBeFalse();
        $thread = handoffAreaStarted();

        expect(handoffAreaStart($this->run)->content)->toContain('still open');

        $thread->update(['status' => ThreadStatus::Closed]);
        $row = ThreadRepository::factory()->withPullRequest(2, 'closed')->create(['thread_id' => $thread->id, 'repo' => 'acme/api', 'pull_request_closed_at' => now()->subDays(29)]);
        expect(handoffAreaStart($this->run)->content)->toContain('closed without a merge in the last 30 days');

        $row->update(['pull_request_closed_at' => now()->subDays(31)]);
        expect(handoffAreaStart($this->run)->isError)->toBeFalse();

        $row->update(['pull_request_state' => 'merged', 'pull_request_closed_at' => now()]);
        Thread::query()->where('automation_key', 'flaky-1')->update(['status' => ThreadStatus::Closed]);
        expect(handoffAreaStart($this->run)->isError)->toBeFalse();
    })->call($this);

    ($this->nextScenario)();
    (function (): void {
        AutomationDraft::factory()->create(['automation_id' => $this->automation->id, 'key' => 'flaky-1']);

        expect(handoffAreaStart($this->run)->content)->toContain('still open');
    })->call($this);
});

it('starts in another repository or while another start holds the lock only when it is safe', function (): void {
    foreach ([
        'not on the card' => [fn () => null, 'acme/other', 'acme/other is not one of the repositories'],
        'not active' => [fn () => null, 'acme/off', 'acme/off is not an active repository'],
        'public target from a private run' => [fn ($test) => $test->other->update(['github_visibility' => 'public']), 'acme/api', 'acme/api is public'],
        'run in a public repository' => [fn ($test) => $test->repository->update(['github_visibility' => 'public']), 'acme/api', 'This run works in a public repository, so it may only start threads in acme/app.'],
        'the person cannot open it' => [function (): void {
            $access = Mockery::mock(AutomationAccess::class)->shouldIgnoreMissing();
            $access->shouldReceive('actorCanOpen')->andReturnFalse();
            app()->instance(AutomationAccess::class, $access);
        }, 'acme/api', 'cannot open acme/api'],
    ] as $row) {
        ($this->nextScenario)();
        (function (Closure $arrange, string $repository, string $reason): void {
            $this->automation->update(['repository_mode' => 'list', 'repositories' => ['acme/app', 'acme/api', 'acme/off']]);
            Repository::factory()->create(['slug' => 'acme/off', 'is_active' => false]);
            Repository::factory()->create(['slug' => 'acme/other']);
            $arrange($this);

            $result = handoffAreaStart($this->run->fresh(), ['repo' => $repository]);

            expect($result->isError)->toBeTrue()->and($result->content)->toContain($reason)
                ->and(Thread::query()->where('repo', $repository)->exists())->toBeFalse();
        })->call($this, ...array_values(is_array($row) ? $row : [$row]));
    }

    ($this->nextScenario)();
    (function (): void {
        $this->repository->update(['github_visibility' => 'public']);

        expect(handoffAreaStart($this->run, ['repo' => 'acme/app'])->isError)->toBeFalse();
    })->call($this);

    ($this->nextScenario)();
    (function (): void {
        $lock = Mockery::mock(Lock::class);
        $lock->shouldReceive('block')->andThrow(new LockTimeoutException);
        Cache::shouldReceive('lock')->with('automation-start-thread', 60)->andReturn($lock);

        $result = handoffAreaStart($this->run);

        expect($result->isError)->toBeTrue()->and($result->content)->toContain('Try again')
            ->and(Thread::query()->where('started_by_run_id', $this->run->id)->exists())->toBeFalse();
    })->call($this);
});
