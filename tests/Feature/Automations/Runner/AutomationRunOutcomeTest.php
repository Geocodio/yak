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

require_once __DIR__ . '/../Access/Scenarios.php';

beforeEach(function () {
    Queue::fake();
    $this->sent = new ArrayObject;
    Mail::shouldReceive('raw')->andReturnUsing(function (string $text): void {
        $this->sent[] = $text;
    });
    $this->person = User::factory()->create();
    $this->colleague = User::factory()->create();
    Repository::factory()->create(['slug' => 'acme/app']);
    $this->automation = Automation::factory()->active()->time()->create([
        'name' => 'Weekly report',
        'created_by_user_id' => $this->person->id,
        'repository' => 'acme/app',
        'claude_account_id' => ClaudeAccount::factory()->system()->create()->id,
        'tell_user_ids' => [$this->person->id, $this->colleague->id],
        'daily_limit' => 48,
    ]);
    $this->start = function (): array {
        $run = app(AutomationRunner::class)->start($this->automation->refresh(), AutomationRunReason::Time);

        return [$run, Thread::query()->withoutGlobalScopes()->findOrFail($run->thread_id)];
    };
    $this->finish = fn (Thread $thread, array $input) => app(YakToolRouter::class)->handle($thread, new YakToolCall('f1', 'finish_run', $input));
    $this->turnOf = fn (Thread $thread): TaskRun => TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $thread->tasks()->first()->id, 'source' => 'automation']);
    $this->endTurn = function (Thread $thread): void {
        $turn = $thread->runs()->latest('id')->first() ?? ($this->turnOf)($thread);
        $turn->update(['turn_state' => TurnState::Completed, 'finished_at' => now()]);
        event(new TurnCompleted($turn));
    };
    $this->runIn = fn (?string $repository = 'acme/app'): AutomationRun => AutomationRun::factory()->create(['automation_id' => $this->automation->id, 'repository' => $repository]);
    $this->fail = fn (?string $repository = 'acme/app') => app(AutomationOutcomes::class)->failed(($this->runIn)($repository), 'Broke');
});

it('settles a run by how it ended and pauses an automation that keeps failing', function () {
    accessAreaScenarios([
        'closes and hides the thread of a run with nothing to report, and tells nobody' => function (): void {
            $this->mock(ThreadPush::class)->shouldNotReceive('send');
            [$run, $thread] = ($this->start)();
            expect(ThreadList::for($this->person, ThreadListFilter::Mine)['threads'])->toHaveCount(1);

            ($this->finish)($thread, ['outcome' => 'nothing']);
            ($this->endTurn)($thread);

            expect($run->refresh()->state)->toBe(AutomationRunState::Quiet)
                ->and($thread->refresh()->status)->toBe(ThreadStatus::Closed)
                ->and($thread->close_reason)->toBe('automation_quiet')
                ->and(ThreadList::for($this->person, ThreadListFilter::Mine)['threads'])->toBe([])
                ->and(ThreadList::for($this->person, ThreadListFilter::Closed)['threads'])->toBe([])
                ->and($this->sent)->toHaveCount(0);
        },
        'tells each person in Tell about a result once and keeps the thread open' => function (): void {
            $this->mock(ThreadPush::class)->shouldReceive('send')->twice();
            [$run, $thread] = ($this->start)();

            ($this->finish)($thread, ['outcome' => 'result', 'headline' => 'Invites fell by a fifth']);
            ($this->finish)($thread, ['outcome' => 'result', 'headline' => 'Invites fell by a fifth']);
            ($this->endTurn)($thread);

            expect($this->sent)->toHaveCount(2)
                ->and($this->sent[0])->toBe('Weekly report: Invites fell by a fifth')
                ->and($run->refresh()->state)->toBe(AutomationRunState::Result)
                ->and($run->headline)->toBe('Invites fell by a fifth')
                ->and($run->finished_at)->not->toBeNull()
                ->and($thread->refresh()->status)->toBe(ThreadStatus::Open);
        },
        'tells only the people who can open a private thread, without its text' => function (): void {
            $personal = ClaudeAccount::factory()->create(['owner_user_id' => $this->person->id]);
            $this->automation->update(['is_private' => true, 'claude_account_id' => $personal->id]);
            [, $thread] = ($this->start)();

            ($this->finish)($thread, ['outcome' => 'result', 'headline' => 'Secret numbers']);

            expect($this->sent)->toHaveCount(1)->and($this->sent[0])->not->toContain('Secret numbers');
        },
        ...accessAreaRows('gives a result without a headline one of its own', [
            'a result' => ['result', 'Something came up.', true],
            'the work is finished' => ['finished', 'The work is done.', false],
        ], function (string $outcome, string $headline, bool $isStillOn): void {
            [$run, $thread] = ($this->start)();

            ($this->finish)($thread, ['outcome' => $outcome, 'headline' => '  ']);

            expect($run->refresh()->state)->toBe(AutomationRunState::Result)
                ->and($run->headline)->toBe($headline)
                ->and($this->automation->refresh()->is_active)->toBe($isStillOn)
                ->and($this->automation->paused_reason)->toBe($isStillOn ? null : $headline)
                // Finishing for good pauses without a second message.
                ->and($this->sent)->toHaveCount(2);
        }),
        'tells a run that ends without a report as a result' => function (): void {
            [$run, $thread] = ($this->start)();

            ($this->endTurn)($thread);

            expect($run->refresh()->state)->toBe(AutomationRunState::Result)
                ->and($run->headline)->toBe('The run ended without a report.')
                ->and($this->sent)->toHaveCount(2);
        },
        'keeps a run waiting when its turn ends with a question, and tells its person once' => function (): void {
            [$run, $thread] = ($this->start)();
            $thread->update(['open_questions' => [['id' => 'q1', 'userId' => null, 'runId' => null, 'questions' => [['text' => 'Which one?', 'options' => []]]]]]);

            ($this->endTurn)($thread);
            ($this->endTurn)($thread);

            expect($run->refresh()->state)->toBe(AutomationRunState::Running)
                ->and($run->asked_at)->not->toBeNull()
                ->and($this->sent->getArrayCopy())->toBe(['Weekly report: is waiting for your answer. Open its thread to answer.']);
        },
        ...accessAreaRows('skips a run whose thread goes away, and never counts that as a failure', [
            'it worked' => [false, 'Closed before it finished.'],
            'it waited for an answer' => [true, 'Closed without an answer.'],
        ], function (bool $hasAsked, string $headline): void {
            [$run, $thread] = ($this->start)();
            $hasAsked && $run->update(['asked_at' => now()]);

            app(AutomationOutcomes::class)->threadGoesAway($thread);

            expect($run->refresh()->state)->toBe(AutomationRunState::Skipped)
                ->and($run->headline)->toBe($headline)
                ->and($run->asked_at)->toBeNull()
                ->and($this->automation->refresh()->is_active)->toBeTrue();
        }),
        'names nobody for a removed run when nobody removed it' => function (): void {
            $run = ($this->runIn)();

            app(AutomationOutcomes::class)->removed($run, null);

            expect($run->refresh()->headline)->toBe('Removed')->and($run->state)->toBe(AutomationRunState::Skipped);
        },
        'pauses after two failed turns in a row and tells the person' => function (): void {
            foreach ([true, false] as $isStillOn) {
                [$run, $thread] = ($this->start)();
                event(new TurnFailed(($this->turnOf)($thread)));

                expect($run->refresh()->state)->toBe(AutomationRunState::Failed)
                    ->and($run->headline)->toBe('The run failed.')
                    ->and($this->automation->refresh()->is_active)->toBe($isStillOn);
            }

            expect($this->automation->paused_reason)->toBe('Two runs in a row failed.')
                ->and($this->automation->next_run_at)->toBeNull()
                ->and($this->sent->getArrayCopy())->toBe(['Weekly report: paused. Two runs in a row failed.']);
        },
        ...accessAreaRows('pauses after as many failed runs in a row as its guardrail says', [
            'one' => [1, 'A run failed.'],
            'three' => [3, '3 runs in a row failed.'],
        ], function (int $limit, string $reason): void {
            $this->automation->forceFill(['guardrails' => ['failure_pause' => $limit]])->save();

            foreach (range(1, $limit) as $failure) {
                expect($this->automation->refresh()->is_active)->toBeTrue();
                ($this->fail)();
            }

            expect($this->automation->refresh())->is_active->toBeFalse()->paused_reason->toBe($reason);
        }),
        'counts only failures since it was turned back on, and a run that worked breaks the row' => function (): void {
            ($this->fail)();
            $this->travel(1)->minutes();
            $this->automation->forceFill(['resumed_at' => now()])->save();
            ($this->fail)();
            expect($this->automation->refresh()->is_active)->toBeTrue();

            ($this->runIn)()->update(['state' => AutomationRunState::Quiet]);
            ($this->fail)();
            expect($this->automation->refresh()->is_active)->toBeTrue();

            ($this->fail)();
            expect($this->automation->refresh()->is_active)->toBeFalse();
        },
        'counts failures in a row for each repository' => function (): void {
            ($this->fail)('acme/app');
            ($this->fail)('acme/api');
            ($this->fail)(null);
            expect($this->automation->refresh()->is_active)->toBeTrue();

            ($this->fail)('acme/api');
            expect($this->automation->refresh()->is_active)->toBeFalse();
        },
        'says that there is nothing to finish outside a run' => function (): void {
            $result = ($this->finish)(Thread::factory()->create(), ['outcome' => 'nothing']);

            expect($result->isError)->toBeTrue()
                ->and($result->content)->toBe('This thread is not a run of an automation, so there is nothing to finish.');
        },
    ], [$this->person, $this->colleague, $this->automation], function (): void {
        app()->forgetInstance(ThreadPush::class);
        $this->sent->exchangeArray([]);
    });
});
