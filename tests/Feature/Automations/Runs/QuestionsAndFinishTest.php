<?php

use App\DataTransferObjects\YakToolCall;
use App\Enums\AutomationRunReason;
use App\Enums\AutomationRunState;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadStatus;
use App\Enums\TurnState;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\ClaudeAccount;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Automations\AutomationNotice;
use App\Services\Automations\AutomationOutcomes;
use App\Services\Automations\AutomationRunner;
use App\Services\ClarificationAnswerSubmitter;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\ThreadCloser;
use App\Services\Threads\ThreadDeleter;
use App\Services\Threads\ThreadFamilyWork;
use App\Services\Threads\ThreadSandbox;
use App\Services\Threads\YakToolRouter;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FilesystemSandboxManager;

require_once __DIR__ . '/Helpers.php';

beforeEach(function (): void {
    $this->fresh = function (): void {
        Queue::fake();
        Mail::fake();
        app()->instance(SandboxManager::class, new FilesystemSandboxManager);
        $this->notice = Mockery::mock(AutomationNotice::class)->shouldIgnoreMissing();
        app()->instance(AutomationNotice::class, $this->notice);
    };
    $this->outcomes = fn (): AutomationOutcomes => app(AutomationOutcomes::class);
    $this->finish = fn (Thread $thread, array $input) => app(YakToolRouter::class)->handle($thread, new YakToolCall('f1', 'finish_run', $input));
});

it('waits seven days for an answer, then nudges the run', function (): void {
    runsAreaTogether($this, [
        'keeps the run waiting on a question and tells the creator once, right away' => function (): void {
            [$run, $thread, $turn] = runsAreaRun();
            runsAreaAsk($thread);
            $this->notice->shouldReceive('tellCreator')->once()->withArgs(fn ($automation, string $sentence): bool => $automation->is($run->automation) && $sentence === 'is waiting for your answer. Open its thread to answer.');

            ($this->outcomes)()->turnEnded($thread, $turn);
            $this->travel(1)->minutes();
            ($this->outcomes)()->turnEnded($thread, $turn);

            expect($run->refresh()->state)->toBe(AutomationRunState::Running)
                ->and($run->asked_at->toDateTimeString())->toBe(now()->subMinute()->toDateTimeString())
                ->and($thread->refresh()->status)->toBe(ThreadStatus::Open);
        },
        'holds the next run back for seven days after a question' => [function (int $seconds, ?string $reason): void {
            [$run, , , $automation] = runsAreaRun();
            $run->forceFill(['asked_at' => now()->subDays(7)->addSeconds($seconds), 'started_at' => now()->subDays(8)])->save();

            expect(app(AutomationRunner::class)->skipReason($automation, AutomationRunReason::Time))->toBe($reason);
        }, [
            'just under' => [1, 'The last run waits for your answer.'],
            'seven days' => [0, null],
        ]],
        'nudges a run that waited seven days, and not before' => function (): void {
            [$run] = runsAreaRun(['asked_at' => now()->subDays(7)->addSecond()]);
            $sent = new ArrayObject;
            $runner = Mockery::mock(AutomationRunner::class);
            $runner->shouldReceive('nudge')->andReturnUsing(function (AutomationRun $nudged, string $text) use ($sent): bool {
                $sent[] = [$nudged->id, $text];

                return true;
            });
            $this->app->instance(AutomationRunner::class, $runner);

            $this->artisan('automations:sweep-questions')->assertSuccessful();

            expect($sent)->toHaveCount(0);

            $this->travel(1)->seconds();
            $this->artisan('automations:sweep-questions')->assertSuccessful();

            expect($sent->getArrayCopy())->toBe([[$run->id, 'No answer came in 7 days. Take the sensible choice, write down in your notes what you chose and why, and finish the run with `finish_run`.']]);
        },
        'sends the nudge into the thread, or as the answer to an open question, and waits one more period' => [function (bool $isAsking): void {
            [$run, $thread, $turn, , $person] = runsAreaRun(['asked_at' => now()->subDays(8)], thread: ['claude_account_id' => ClaudeAccount::factory()->system()]);
            $thread->forceFill(['owner_user_id' => $person->id, 'created_by_user_id' => $person->id])->save();
            $turn->task->forceFill(['thread_id' => $thread->id])->save();
            $submitter = $this->mock(ClarificationAnswerSubmitter::class);
            $submitter->shouldReceive('submit')->times($isAsking ? 1 : 0)->withArgs(fn ($task, array $answers, string $note): bool => $note === 'Finish now.')->andReturnTrue();

            if ($isAsking) {
                YakTask::factory()->withClarificationQuestions()->create(['thread_id' => $thread->id]);
            }

            expect(app(AutomationRunner::class)->nudge($run, 'Finish now.'))->toBeTrue()
                ->and($run->refresh()->asked_at->toDateTimeString())->toBe(now()->toDateTimeString())
                ->and(ThreadTurnMessage::query()->where('send_key', "{$run->sendKey()}-nudge-" . now()->timestamp)->exists())->toBe(! $isAsking);
        }, ['a plain wait' => false, 'an open question' => true]],
        'nudges nobody for a run that lost its person' => function (): void {
            [$run] = runsAreaRun(['acts_for_user_id' => null, 'asked_at' => now()->subDays(8)]);

            expect(app(AutomationRunner::class)->nudge($run, 'Finish now.'))->toBeFalse()
                ->and($run->refresh()->asked_at->toDateTimeString())->toBe(now()->subDays(8)->toDateTimeString());
        },
        'settles a waiting run whose thread is closed as skipped, not failed' => function (): void {
            [$run, $thread] = runsAreaRun(['asked_at' => now()]);
            $thread->forceFill(['status' => ThreadStatus::Closed, 'closed_at' => now()])->save();

            $this->artisan('automations:sweep-questions')->assertSuccessful();

            expect($run->refresh()->only(['state', 'headline', 'asked_at']))->toBe(['state' => AutomationRunState::Skipped, 'headline' => 'Closed without an answer.', 'asked_at' => null])
                ->and($run->finished_at)->not->toBeNull();
        },
    ]);
});

it('settles a run whose thread goes away, without calling it a failure', function (): void {
    runsAreaTogether($this, [
        'skips a run whose thread goes away, without pausing anything' => [function (Closure $goesAway, bool $isAsking, string $headline): void {
            [$run, $thread, $turn, $automation] = runsAreaRun();
            $isAsking ? runsAreaAsk($thread) : $turn->update(['turn_state' => TurnState::Running]);

            $goesAway($thread->refresh());

            expect($run->refresh()->state)->toBe(AutomationRunState::Skipped)->and($run->headline)->toBe($headline)
                ->and($run->finished_at)->not->toBeNull()
                ->and($automation->refresh()->is_active)->toBeTrue();
        }, [
            'close, asking' => [fn (Thread $thread) => app(ThreadCloser::class)->close($thread, 'manual'), true, 'Closed without an answer.'],
            'close, working' => [fn (Thread $thread) => app(ThreadCloser::class)->close($thread, 'manual'), false, 'Closed before it finished.'],
            'delete, asking' => [fn (Thread $thread) => app(ThreadDeleter::class)->delete($thread), true, 'Closed without an answer.'],
            'delete, working' => [fn (Thread $thread) => app(ThreadDeleter::class)->delete($thread), false, 'Closed before it finished.'],
        ]],
        'leaves a waiting run when a close fails at the sandbox, and settles one whose turn it cut short' => [function (bool $isWaiting, AutomationRunState $state): void {
            [$run, $thread, $turn] = runsAreaRun();
            $isWaiting ? $run->forceFill(['asked_at' => now()])->save() : $turn->update(['turn_state' => TurnState::Running]);
            $this->partialMock(ThreadSandbox::class)->shouldReceive('destroy')->andThrow(new RuntimeException('Incus is away'));

            expect(fn () => app(ThreadCloser::class)->close($thread->refresh(), 'manual'))->toThrow(RuntimeException::class)
                ->and($thread->refresh()->status)->toBe(ThreadStatus::Open)
                ->and($run->refresh()->state)->toBe($state);
        }, [
            'waiting for an answer' => [true, AutomationRunState::Running],
            'working' => [false, AutomationRunState::Skipped],
        ]],
        'settles the run of a closed thread in the sandbox sweep, also when the sandbox cannot be destroyed' => function (): void {
            [$run, $thread, $turn] = runsAreaRun(thread: ['status' => ThreadStatus::Closed, 'closed_at' => now(), 'sandbox_state' => ThreadSandboxState::Running, 'sandbox_container' => 'box']);
            $turn->update(['turn_state' => TurnState::Running, 'finished_at' => null]);
            $this->partialMock(ThreadSandbox::class)->shouldReceive('destroy')->andThrow(new RuntimeException('Incus is away'));

            $this->artisan('yak:thread-sandboxes');

            expect($run->refresh()->state)->toBe(AutomationRunState::Skipped);
        },
        'keeps a run asking when its thread moves on' => function (): void {
            [$run, $thread] = runsAreaRun(['asked_at' => now()]);
            $moved = Thread::factory()->create(['automation_run_id' => $run->id]);
            $run->forceFill(['thread_id' => $moved->id])->save();

            app(ThreadCloser::class)->close($thread, 'moved');

            expect($run->refresh()->state)->toBe(AutomationRunState::Running)->and($run->asked_at)->not->toBeNull();

            app(ThreadCloser::class)->close($moved, 'closed');

            expect($run->refresh()->headline)->toBe('Closed without an answer.');
        },
    ]);
});

it('ends a run only for its own turn, the way the agent or the turn says', function (): void {
    runsAreaTogether($this, [
        'records how the agent ended the run' => function (): void {
            $told = new ArrayObject;
            $this->notice->shouldReceive('tellResult')->andReturnUsing(fn ($run, $thread, string $sentence) => $told[] = $sentence);
            $this->notice->shouldNotReceive('tellCreator');
            $cases = [
                'result' => [['outcome' => 'result', 'headline' => '  Two builds broke  '], AutomationRunState::Result, 'Two builds broke', true],
                'result without words' => [['outcome' => 'result'], AutomationRunState::Result, 'Something came up.', true],
                'finished' => [['outcome' => 'finished', 'headline' => 'The migration is complete'], AutomationRunState::Result, 'The migration is complete', false],
                'finished without words' => [['outcome' => 'finished', 'headline' => ' '], AutomationRunState::Result, 'The work is done.', false],
                'nothing' => [['outcome' => 'nothing', 'headline' => 'ignored'], AutomationRunState::Quiet, null, true],
                'unknown outcome' => [['outcome' => 'done'], AutomationRunState::Quiet, null, true],
            ];

            foreach ($cases as $name => [$input, $state, $headline, $isStillOn]) {
                [$run, $thread, , $automation] = runsAreaRun();
                $told->exchangeArray([]);

                $result = ($this->finish)($thread, $input);

                expect($result->isError)->toBeFalse()->and($result->content)->toBe('The run is recorded. End your turn now.')
                    ->and($run->refresh()->only(['state', 'headline']))->toBe(['state' => $state, 'headline' => $headline], $name)
                    ->and($run->finished_at)->not->toBeNull()
                    ->and($told->getArrayCopy())->toBe($headline === null ? [] : [$headline], $name)
                    ->and($automation->refresh()->only(['is_active', 'paused_reason']))->toBe(['is_active' => $isStillOn, 'paused_reason' => $isStillOn ? null : $headline], $name)
                    ->and($automation->next_run_at === null)->toBe(! $isStillOn, $name)
                    ->and(($this->outcomes)()->finish($run, $thread, 'result', 'Again'))->toBeFalse()
                    ->and($run->refresh()->headline)->toBe($headline, $name);
            }
        },
        'finishes nothing from a thread that is not the run, or in the turn of a person who came first' => [function (Closure $threadOf): void {
            [$run, $thread, $turn] = runsAreaRun();
            $caller = $threadOf($thread, $run, $turn);

            $result = ($this->finish)($caller, ['outcome' => 'result']);

            expect($result->isError)->toBeTrue()->and($result->content)->toBe('This thread is not a run of an automation, so there is nothing to finish.')
                ->and($run->refresh()->state)->toBe(AutomationRunState::Running);
        }, [
            'a sub-thread' => [fn (Thread $thread, AutomationRun $run) => Thread::factory()->create(['root_thread_id' => $thread->id, 'parent_thread_id' => $thread->id, 'automation_run_id' => $run->id])],
            'the run moved on' => [function (Thread $thread, AutomationRun $run) {
                $run->forceFill(['thread_id' => Thread::factory()->create()->id])->save();

                return $thread;
            }],
            'the turn of a person' => [function (Thread $thread, AutomationRun $run, TaskRun $turn) {
                $turn->update(['turn_state' => TurnState::Running]);
                runsAreaPersonMessage($turn);

                return $thread;
            }],
        ]],
        'tells a result for a turn that ended without a report' => function (): void {
            [$run, $thread, $turn] = runsAreaRun();

            ($this->outcomes)()->turnEnded($thread, $turn);

            expect($run->refresh()->only(['state', 'headline']))->toBe(['state' => AutomationRunState::Result, 'headline' => 'The run ended without a report.']);
        },
        'keeps a quiet thread open while its family still works' => [function (?string $reason, bool $isOpen): void {
            [, $thread, $turn] = runsAreaRun(['state' => AutomationRunState::Quiet]);
            $this->mock(ThreadFamilyWork::class)->shouldReceive('reasonToStayOpen')->andReturn($reason);

            ($this->outcomes)()->turnEnded($thread, $turn);

            expect($thread->refresh()->isOpen())->toBe($isOpen);
        }, [
            ['A sub-thread works.', true],
            [null, false],
        ]],
        'does not settle a run with the turn of a person that came before the run began' => [function (string $method): void {
            [$run, $thread, $turn] = runsAreaRun();
            runsAreaPersonMessage($turn);

            ($this->outcomes)()->{$method}($thread, $turn);

            expect($run->refresh()->state)->toBe(AutomationRunState::Running);
        }, ['turnEnded', 'turnFailed']],
        'settles a run that goes on in an older thread only with a turn that carries its message' => [function (bool $isItsMessage, AutomationRunState $state): void {
            [$run, $thread, $turn] = runsAreaRun(['after_turn_id' => 1]);
            ThreadTurnMessage::query()->create(['task_run_id' => $turn->id, 'uuid' => fake()->uuid(), 'kind' => 'prompt', 'source' => 'automation', 'text' => 'Look.', 'send_key' => $isItsMessage ? $run->sendKey() : 'auto-0-0']);

            ($this->outcomes)()->turnEnded($thread, $turn);

            expect($run->refresh()->state)->toBe($state);
        }, [
            [true, AutomationRunState::Result],
            [false, AutomationRunState::Running],
        ]],
    ]);
});

it('counts failures toward the pause, and leaves out what never ran', function (): void {
    runsAreaTogether($this, [
        'pauses after as many failures in a row in one repository as the guardrail says' => function (): void {
            $cases = [
                'one is enough' => [1, [], 'A run failed.'],
                'two in a row' => [2, [[AutomationRunState::Failed, 'acme/app', 0]], 'Two runs in a row failed.'],
                'three in a row' => [3, [[AutomationRunState::Failed, 'acme/app', 0], [AutomationRunState::Failed, 'acme/app', 0]], '3 runs in a row failed.'],
                'a result between' => [2, [[AutomationRunState::Result, 'acme/app', 0]], null],
                'another repository' => [2, [[AutomationRunState::Failed, 'acme/web', 0]], null],
                'before it was resumed' => [2, [[AutomationRunState::Failed, 'acme/app', 2]], null],
            ];

            $reasons = array_map(function (array $case): ?string {
                [$limit, $earlier] = $case;
                $automation = Automation::factory()->active()->create(['guardrails' => ['failure_pause' => $limit], 'resumed_at' => now()->subDay()]);
                $run = fn (AutomationRunState $state, string $repository, int $daysAgo = 0): AutomationRun => AutomationRun::factory()->create(['automation_id' => $automation->id, 'state' => $state, 'repository' => $repository, 'created_at' => now()->subDays($daysAgo)]);
                foreach ($earlier as $other) {
                    $run(...$other);
                }
                // The newest run is the one that fails now.
                $current = $run(AutomationRunState::Running, 'acme/app');

                ($this->outcomes)()->failed($current, 'The run failed.');

                expect($current->refresh()->only(['state', 'headline']))->toBe(['state' => AutomationRunState::Failed, 'headline' => 'The run failed.'])
                    ->and($automation->refresh()->is_active)->toBe($case[2] === null);

                return $automation->paused_reason;
            }, $cases);

            expect($reasons)->toBe(array_map(fn (array $case): ?string => $case[2], $cases));
        },
        'fails the run of a failed turn, and skips it when the thread is being removed' => [function (bool $isRemoval, AutomationRunState $state, string $headline): void {
            [$run, $thread, $turn] = runsAreaRun();

            ($this->outcomes)()->turnFailed($thread, $turn, $isRemoval);

            expect($run->refresh()->only(['state', 'headline']))->toBe(['state' => $state, 'headline' => $headline]);
        }, [
            [false, AutomationRunState::Failed, 'The run failed.'],
            [true, AutomationRunState::Skipped, 'Closed before it finished.'],
        ]],
        'skips a run whose waiting message was removed, and says who removed it' => [function (?string $name, string $headline): void {
            [$run] = runsAreaRun();

            ($this->outcomes)()->removed($run, $name === null ? null : new User(['name' => $name]));

            expect($run->refresh()->only(['state', 'headline']))->toBe(['state' => AutomationRunState::Skipped, 'headline' => $headline])
                ->and($run->finished_at)->not->toBeNull();
        }, [
            ['Sam Example', 'Removed by Sam Example'],
            [null, 'Removed'],
        ]],
    ]);
});
