<?php

use App\DataTransferObjects\ThreadMessageInput;
use App\DataTransferObjects\TurnSpeaker;
use App\DataTransferObjects\YakToolCall;
use App\DataTransferObjects\YakToolResult;
use App\Enums\AutomationRunReason;
use App\Enums\AutomationRunState;
use App\Enums\MessageDelivery;
use App\Enums\RunnerState;
use App\Enums\TaskRunKind;
use App\Enums\ThreadLockHolder;
use App\Enums\TurnMessageKind;
use App\Enums\TurnState;
use App\Events\TurnCompleted;
use App\Http\Resources\ThreadMessagesData;
use App\Http\Resources\ThreadQueuedMessagesData;
use App\Jobs\Threads\CloseThreadJob;
use App\Listeners\PushTurnFinished;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\ClaudeAccount;
use App\Models\Connection;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Automations\AutomationRunner;
use App\Services\ClaudeAccounts\AccountConcurrency;
use App\Services\ClaudeAccounts\ClaudeAccountResolver;
use App\Services\Push\ThreadPush;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\QueuedMessageRunner;
use App\Services\Threads\RunawayGuard;
use App\Services\Threads\ThreadCommands;
use App\Services\Threads\ThreadFactory;
use App\Services\Threads\ThreadMessageSender;
use App\Services\Threads\ThreadRecovery;
use App\Services\Threads\ThreadSandbox;
use App\Services\Threads\ThreadTurns;
use App\Services\Threads\TurnRequester;
use App\Services\Threads\YakToolRouter;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\FilesystemSandboxManager;

require_once __DIR__ . '/../Access/Scenarios.php';

require_once __DIR__ . '/../../../Support/ThreadTurnsHelpers.php';

beforeEach(function () {
    fakeSettingsBaselineGitHub();
    Http::fake(['api.github.com/repos/*/git/trees/*' => Http::response(['truncated' => false, 'tree' => []])]);
    Queue::fake();
    Mail::fake();
    $this->app->instance(SandboxManager::class, new FilesystemSandboxManager);
    Repository::factory()->create(['slug' => 'acme/app']);
    Repository::factory()->create(['slug' => 'acme/website']);
    $this->jane = User::factory()->create(['name' => 'Jane Cooper']);
    $this->priya = User::factory()->create(['name' => 'Priya Shah']);
    $this->automation = Automation::factory()->active()->time()->create([
        'name' => 'Old reports',
        'created_by_user_id' => $this->jane->id,
        'repository' => 'acme/app',
        'claude_account_id' => ClaudeAccount::factory()->system()->create(['is_default' => true])->id,
        'daily_limit' => 48,
    ]);
    Connection::factory()->create(['slug' => 'analytics', 'name' => 'Analytics', 'tools' => [
        ['name' => 'delete_report', 'description' => '', 'inputSchema' => []],
        ['name' => 'read_report', 'description' => '', 'inputSchema' => [], 'annotations' => ['readOnlyHint' => true]],
    ]]);

    $this->run = fn (): AutomationRun => app(AutomationRunner::class)->start($this->automation->refresh(), AutomationRunReason::Manual);
    $this->useFakeRunner = function (): void {
        $fakes = fakeTurnCollaborators();
        $fakes['sandbox']->shouldReceive('destroy');
        $fakes['commands']->shouldReceive('startRunner', 'turn', 'interrupt', 'steer', 'setModel', 'setEffort')->andReturnNull();
        app()->forgetInstance(ClaudeAccountResolver::class);
    };
    // The same call that the job of a task's first turn makes.
    $this->startFirstTurn = function (Thread $thread): TaskRun {
        $task = $thread->refresh()->headTask();

        return app(ThreadTurns::class)->start($task, 'Look at the old reports.', $this->jane, null, speaker: TurnSpeaker::forTask($task));
    };
    $this->says = fn (User $person, Thread $thread, string $text, MessageDelivery $delivery = MessageDelivery::AfterTurn) => app(ThreadMessageSender::class)->send($thread->refresh(), $person, new ThreadMessageInput($text, null, null, null, $delivery, null));
    $this->mayWrite = fn (Thread $thread): bool => ! str_contains(app(YakToolRouter::class)->handle($thread->refresh(), new YakToolCall((string) Str::uuid(), 'connection_call', ['connection' => 'analytics', 'tool' => 'delete_report', 'arguments' => []]))->content, 'was not allowed to do that');
    $this->call = fn (Thread $thread, string $tool, array $input): YakToolResult => app(YakToolRouter::class)->handle($thread->refresh(), new YakToolCall((string) Str::uuid(), $tool, $input));
    $this->finish = fn (Thread $thread, string $headline): bool => ! app(YakToolRouter::class)->handle($thread->refresh(), new YakToolCall((string) Str::uuid(), 'finish_run', ['outcome' => 'result', 'headline' => $headline]))->isError;
    $this->endTurn = function (Thread $thread): void {
        $turn = ThreadTurns::activeTurn($thread);
        $turn->update(['turn_state' => TurnState::Completed, 'finished_at' => now()]);
        $thread->refresh()->forceFill(['lock_holder' => ThreadLockHolder::None, 'lock_turn_id' => null])->save();
        event(new TurnCompleted($turn->refresh()));
        app(QueuedMessageRunner::class)->afterTurn($turn);
    };
    // A thread in which one run of the automation has ended with a result.
    $this->threadWithResult = function (): Thread {
        $thread = Thread::query()->findOrFail(($this->run)()->thread_id);
        ($this->useFakeRunner)();
        ($this->startFirstTurn)($thread);
        ($this->finish)($thread, 'Two reports are old');
        ($this->endTurn)($thread);

        return $thread->refresh();
    };
});

it('keeps the limits of an automation on every turn of a run that no person asked for', function () {
    accessAreaScenarios([
        'refuses a write in the thread of a run until the card allows it by name, and always lets it read' => function (): void {
            $thread = Thread::query()->findOrFail(($this->run)()->thread_id);
            $call = fn (Thread $thread, string $tool) => ($this->call)($thread, 'connection_call', ['connection' => 'analytics', 'tool' => $tool, 'arguments' => []]);

            $refused = $call($thread, 'delete_report');

            expect($refused->isError)->toBeTrue()
                ->and($refused->content)->toBe('delete_report changes something in Analytics. This automation was not allowed to do that.')
                ->and($call($thread, 'read_report')->content)->not->toContain('was not allowed to do that');

            $this->automation->update(['allowed_writes' => ['analytics.delete_report']]);
            AutomationRun::query()->update(['state' => AutomationRunState::Quiet]);
            $thread = Thread::query()->findOrFail(($this->run)()->thread_id);

            expect(($this->mayWrite)($thread))->toBeTrue();
        },
        'refuses writes in a sub-thread of a run and does not let it finish the run' => function (): void {
            $run = ($this->run)();
            $child = Thread::factory()->child(Thread::query()->findOrFail($run->thread_id))->create();

            expect(($this->mayWrite)($child))->toBeFalse()
                ->and(($this->finish)($child, 'Done'))->toBeFalse()
                ->and($run->refresh()->state)->toBe(AutomationRunState::Running);
        },
        'a person may ask for a write in the thread after the run, and the run itself may not' => function (): void {
            $run = ($this->run)();
            $thread = Thread::query()->findOrFail($run->thread_id);
            $finishedAt = now()->subHour();
            // Minutes from the end of the run to the start of the turn (null: the run has not ended), who wrote, whether it is refused.
            $cases = [
                'a person writes while a later run waits' => [null, 'thread', false],
                'the run has not ended' => [null, 'automation', true, null],
                'a person writes after the run ended' => [5, 'thread', false],
                'the turn of the run goes on after finish_run' => [-5, 'automation', true, null],
                'the brief of work that Yak wrote for the person' => [5, 'thread', true, null],
                'a person asks through a channel' => [5, 'slack', false, null],
                'a late report of a sub-thread' => [5, 'stack', true],
                'a later message of the automation' => [5, 'automation', true],
            ];

            foreach ($cases as $case => $row) {
                [$minutes, $source, $isRefused, $text] = [...$row, 'Delete the old report.'];
                $run->forceFill($minutes === null ? ['state' => AutomationRunState::Running, 'finished_at' => null] : ['state' => AutomationRunState::Result, 'finished_at' => $finishedAt])->save();
                $thread->runs()->update(['turn_state' => TurnState::Completed]);
                $turn = TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $thread->headTask()->id, 'turn_state' => TurnState::Running, 'started_at' => $finishedAt->copy()->addMinutes($minutes ?? 1)]);
                ThreadTurnMessage::factory()->create(['task_run_id' => $turn->id, 'kind' => TurnMessageKind::Prompt, 'text' => $text, 'author_user_id' => $this->jane->id, 'source' => $source]);

                expect(($this->mayWrite)($thread))->toBe(! $isRefused, $case);
            }
        },
        'keeps the turns of people apart from a run that waits behind them' => function (): void {
            $first = ($this->run)();
            $first->update(['state' => AutomationRunState::Result, 'finished_at' => now()->subHour()]);
            $thread = Thread::query()->findOrFail($first->thread_id);
            TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $thread->headTask()->id, 'source' => 'automation', 'turn_state' => TurnState::Completed]);
            fakeTurnCollaborators()['commands']->shouldReceive('startRunner', 'turn')->andReturnNull();
            $endTurn = fn () => ($this->endTurn)($thread);

            ($this->says)($this->jane, $thread, 'Delete the old report.');
            ($this->says)($this->priya, $thread, 'And the one before it.');
            $second = ($this->run)();

            expect($second->thread_id)->toBe($thread->id)->and(($this->mayWrite)($thread))->toBeTrue();
            $endTurn();
            expect(TurnRequester::userIdOf(ThreadTurns::activeTurn($thread)))->toBe($this->priya->id)
                ->and(($this->mayWrite)($thread))->toBeTrue()
                ->and(($this->call)($thread, 'finish_run', ['outcome' => 'nothing'])->isError)->toBeTrue();
            $endTurn();

            expect($second->refresh()->state)->toBe(AutomationRunState::Running)
                ->and(ThreadTurns::activeTurn($thread)->driver_user_id)->toBe($this->jane->id)
                ->and(($this->mayWrite)($thread))->toBeFalse();
            ($this->finish)($thread, 'Two reports are old');
            expect(($this->mayWrite)($thread))->toBeFalse();
            $endTurn();
            expect($second->refresh()->headline)->toBe('Two reports are old');

            ($this->says)($this->jane, $thread, 'Delete them.');
            expect(($this->mayWrite)($thread))->toBeTrue();
        },
        'keeps the limits on every turn that no person wrote, also when a person writes into it' => function (): void {
            $thread = Thread::query()->findOrFail(($this->run)()->thread_id);
            ($this->useFakeRunner)();

            $first = ($this->startFirstTurn)($thread);
            expect(ThreadTurnMessage::query()->where('task_run_id', $first->id)->value('source'))->toBe('automation')
                ->and(($this->mayWrite)($thread))->toBeFalse();
            ($this->finish)($thread, 'Two reports are old');
            ($this->endTurn)($thread);

            // Yak's own text starts a turn, and Jane writes into it.
            $report = app(ThreadTurns::class)->start($thread->headTask(), 'A sub-thread reports.', null, null, shownText: '');
            $report->update(['turn_state' => TurnState::Running]);
            $thread->refresh()->update(['runner_state' => RunnerState::Busy]);
            ($this->says)($this->jane, $thread, 'Good. Look at the third one too.', MessageDelivery::Steer);
            expect(ThreadTurnMessage::query()->where('task_run_id', $report->id)->where('author_user_id', $this->jane->id)->exists())->toBeTrue()
                ->and(($this->mayWrite)($thread))->toBeFalse();
            ($this->endTurn)($thread);

            ($this->says)($this->jane, $thread, 'Delete the old report.');
            expect(($this->mayWrite)($thread))->toBeTrue();
        },
    ], [$this->jane, $this->priya, $this->automation], function (): void {
        foreach ([ThreadPush::class, ThreadCommands::class, AccountConcurrency::class, ThreadSandbox::class, ClaudeAccountResolver::class] as $faked) {
            app()->forgetInstance($faked);
        }
    });
});

it('keeps the limits when a person continues a run, and lets a run write only what is still allowed', function () {
    accessAreaScenarios([
        'keeps the limits when a person presses Keep going on a turn of the automation, and not on a turn of a person' => function (): void {
            $thread = Thread::query()->findOrFail(($this->run)()->thread_id);
            ($this->useFakeRunner)();
            $stop = function () use ($thread): void {
                ThreadTurns::activeTurn($thread)->update(['turn_state' => TurnState::StoppedByGuard, 'finished_at' => now()]);
                $thread->refresh()->forceFill(['lock_holder' => ThreadLockHolder::None, 'lock_turn_id' => null])->save();
                app(ThreadRecovery::class)->continueTurn($thread->refresh(), $this->jane);
            };

            $shown = fn (): array => array_map(fn (array $message): array => [$message['text'], $message['authorName']], ThreadMessagesData::for($thread->refresh(), $this->jane));
            expect($shown())->toBe([['Run of the automation “Old reports”', 'Yak']]);

            ($this->startFirstTurn)($thread);
            $stop();
            expect(($this->mayWrite)($thread))->toBeFalse()
                ->and($shown())->toBe([['Run of the automation “Old reports”', 'Yak'], ['Continue.', 'Jane Cooper']]);
            ($this->endTurn)($thread);

            ($this->says)($this->jane, $thread, 'Delete the old report.');
            $stop();
            expect(($this->mayWrite)($thread))->toBeTrue();
        },
        'a run writes only what was allowed when it started and is still allowed' => function (): void {
            $admin = User::factory()->admin()->create();
            $allow = fn (array $tools) => $this->actingAs($admin)->patch(route('automations.update', $this->automation), ['allowedWrites' => $tools])->assertSessionHasNoErrors();
            $thread = Thread::query()->findOrFail(($this->run)()->thread_id);
            ($this->useFakeRunner)();
            ($this->startFirstTurn)($thread);

            $allow(['analytics.delete_report']);
            expect(($this->mayWrite)($thread))->toBeFalse();
            ($this->finish)($thread, 'Two reports are old');
            ($this->endTurn)($thread);

            $run = ($this->run)();
            $thread = Thread::query()->findOrFail($run->thread_id);
            expect(($this->mayWrite)($thread))->toBeTrue();
            // The turn of a nudge sends under the key of its run with a suffix, and may write what that run may write.
            $turn = ThreadTurns::activeTurn($thread);
            ThreadTurnMessage::query()->where('task_run_id', $turn->id)->delete();
            ThreadTurnMessage::query()->create(['task_run_id' => $turn->id, 'uuid' => (string) Str::uuid(), 'kind' => 'steer', 'source' => PendingSteeringMessage::AUTOMATION_SOURCE, 'send_key' => "{$run->sendKey()}-nudge-" . now()->timestamp, 'text' => 'Any news?']);
            expect(($this->mayWrite)($thread))->toBeTrue();
            $allow([]);
            expect(($this->mayWrite)($thread))->toBeFalse();
        },
        'a person who types the first words of an automation run stays the author' => function (): void {
            $words = 'This is a run of the automation "Old reports". Yak started it, I only test the page.';
            $shown = fn (Thread $thread): array => array_values(array_filter(ThreadMessagesData::for($thread->refresh(), $this->jane), fn (array $message): bool => str_contains($message['text'], 'Old reports')));
            $thread = Thread::factory()->create(['owner_user_id' => $this->jane->id, 'claude_account_id' => ClaudeAccount::query()->value('id')]);
            YakTask::factory()->create(['thread_id' => $thread->id, 'source' => 'dashboard', 'description' => $words, 'author_user_id' => $this->jane->id, 'started_by_user_id' => $this->jane->id]);

            expect($shown($thread))->toHaveCount(1)->and($shown($thread)[0])->text->toBe($words)->authorName->toBe('Jane Cooper');

            ($this->useFakeRunner)();
            ($this->startFirstTurn)($thread);
            expect($shown($thread)[0])->text->toBe($words)->authorName->toBe('Jane Cooper');
            ($this->endTurn)($thread);

            ($this->says)($this->jane, $thread, $words);
            expect($shown($thread))->toHaveCount(2)->and($shown($thread)[1])->text->toBe($words)->authorName->toBe('Jane Cooper');
        },
        'a run keeps its limits and its end when its conversation moves to another repository' => function (): void {
            $run = ($this->run)();
            $old = Thread::query()->findOrFail($run->thread_id);
            ($this->useFakeRunner)();
            $turn = ($this->startFirstTurn)($old);

            $new = app(ThreadFactory::class)->moved($old, $old->headTask(), 'acme/website');
            event(new TurnCompleted($turn));
            expect($run->refresh()->state)->toBe(AutomationRunState::Running)->and($run->thread_id)->toBe($new->id);

            ($this->startFirstTurn)($new);
            expect(($this->mayWrite)($new))->toBeFalse()->and(($this->finish)($new, 'Two reports are old'))->toBeTrue()
                ->and($run->refresh()->headline)->toBe('Two reports are old');
        },
        'counts the steps of a run and never those of a person who asks in the same thread' => function (): void {
            $thread = Thread::query()->findOrFail(($this->run)()->thread_id);
            ($this->useFakeRunner)();

            expect(RunawayGuard::hasTurnLimit(($this->startFirstTurn)($thread)))->toBeTrue();
            ($this->finish)($thread, 'Two reports are old');
            ($this->endTurn)($thread);

            ($this->says)($this->jane, $thread, 'What is in them?');
            ($this->run)();
            expect(RunawayGuard::hasTurnLimit(ThreadTurns::activeTurn($thread)))->toBeFalse();
            ($this->endTurn)($thread);

            expect(TurnRequester::isAutomationTurn(ThreadTurns::activeTurn($thread)))->toBeTrue()
                ->and(RunawayGuard::hasTurnLimit(ThreadTurns::activeTurn($thread)))->toBeTrue();
        },
        'a person who writes before the first turn of a run does not end the run' => function (): void {
            $run = ($this->run)();
            $thread = Thread::query()->findOrFail($run->thread_id);
            ($this->useFakeRunner)();

            ($this->says)($this->jane, $thread, 'Look at the third report too.');
            ($this->endTurn)($thread);
            expect($run->refresh()->state)->toBe(AutomationRunState::Running);

            ($this->startFirstTurn)($thread);
            expect(($this->mayWrite)($thread))->toBeFalse()->and(($this->finish)($thread, 'Two reports are old'))->toBeTrue()
                ->and($run->refresh()->headline)->toBe('Two reports are old');
        },
    ], [$this->jane, $this->priya, $this->automation], function (): void {
        foreach ([ThreadPush::class, ThreadCommands::class, AccountConcurrency::class, ThreadSandbox::class, ClaudeAccountResolver::class] as $faked) {
            app()->forgetInstance($faked);
        }
    });
});

it('keeps the thread of a finished run in the limits of the automation, and lets people ask for their own', function () {
    $threadId = ($this->threadWithResult)()->id;
    $reload = fn (): Thread => Thread::query()->findOrFail($threadId);

    accessAreaScenarios([
        'keeps the limits when a person presses Keep going in a sub-thread of an automation, until that person asks for something' => function () use ($reload): void {
            $root = $reload();
            $child = Thread::factory()->child($root)->create(['claude_account_id' => $root->claude_account_id]);
            YakTask::factory()->create(['thread_id' => $child->id, 'source' => 'stack', 'started_by_user_id' => $this->jane->id]);
            $stop = function () use ($child): void {
                ThreadTurns::activeTurn($child)->update(['turn_state' => TurnState::StoppedByGuard, 'finished_at' => now()]);
                $child->refresh()->forceFill(['lock_holder' => ThreadLockHolder::None, 'lock_turn_id' => null])->save();
                app(ThreadRecovery::class)->continueTurn($child->refresh(), $this->jane);
            };

            app(ThreadTurns::class)->start($child->headTask(), 'The brief.', $this->jane, null, TaskRunKind::Initial);
            $stop();
            expect(($this->mayWrite)($child))->toBeFalse();
            $stop();
            expect(($this->mayWrite)($child))->toBeFalse();
            ($this->endTurn)($child);

            ($this->says)($this->jane, $child, 'Delete the old report.');
            expect(($this->mayWrite)($child))->toBeTrue();
            $stop();
            expect(($this->mayWrite)($child))->toBeTrue();
        },
        'keeps the limits for a sender without a Yak account, also when a person presses Keep going on their turn' => function () use ($reload): void {
            $thread = $reload();
            // Sam Lee has no Yak account and replies to the automation in Slack.
            $reply = YakTask::factory()->success()->create(['thread_id' => $thread->id, 'source' => 'slack', 'author_name' => 'Sam Lee', 'started_by_user_id' => $this->jane->id, 'repo' => $thread->repo]);
            app(ThreadTurns::class)->start($reply, 'Delete the old report.', $this->jane, null, speaker: TurnSpeaker::forTask($reply));
            expect(($this->mayWrite)($thread))->toBeFalse();

            ThreadTurns::activeTurn($thread)->update(['turn_state' => TurnState::StoppedByGuard, 'finished_at' => now()]);
            $thread->refresh()->forceFill(['lock_holder' => ThreadLockHolder::None, 'lock_turn_id' => null])->save();
            app(ThreadRecovery::class)->continueTurn($thread->refresh(), $this->jane);

            expect(($this->mayWrite)($thread))->toBeFalse();
        },
        '/clear while an automation message waits does not lift its limits' => function () use ($reload): void {
            $old = $reload();
            ($this->says)($this->priya, $old, 'What is in them?');
            $second = ($this->run)();
            app(ThreadTurns::class)->stop($old->refresh(), $this->priya);
            expect($second->thread_id)->toBe($old->id);

            ($this->says)($this->priya, $old, '/clear');

            $new = Thread::query()->where('continued_from_thread_id', $old->id)->sole();
            $turn = ThreadTurns::activeTurn($new);
            expect(ThreadTurnMessage::query()->where('task_run_id', $turn->id)->where('send_key', $second->sendKey())->exists())->toBeTrue()
                ->and(($this->mayWrite)($new))->toBeFalse()
                ->and($second->refresh()->thread_id)->toBe($new->id)
                ->and($new->refresh()->automation_run_id)->toBe($second->id)
                ->and($new->title)->toBe('Old reports');

            expect(($this->finish)($new, 'A third one is old'))->toBeTrue();
            ($this->endTurn)($new);
            expect($second->refresh()->headline)->toBe('A third one is old');

            ($this->says)($this->priya, $new, 'Delete it.');
            expect(($this->mayWrite)($new))->toBeTrue();
        },
        'refuses the write when the run of the message in the turn is not found' => function () use ($reload): void {
            $thread = $reload();
            ($this->run)();

            $runId = $thread->refresh()->automation_run_id;
            $thread->forceFill(['automation_run_id' => null])->save();
            expect(($this->mayWrite)($thread))->toBeFalse();

            $thread->forceFill(['automation_run_id' => $runId])->save();
            $this->automation->delete();
            expect(($this->mayWrite)($thread))->toBeFalse();
        },
        'tells a person that their own turn in the thread of an automation is done' => function () use ($reload): void {
            $thread = $reload();
            ($this->says)($this->jane, $thread, 'What is in them?');
            ($this->run)();

            $this->mock(ThreadPush::class)->shouldReceive('send')->once()->withArgs(fn ($event, $pushed, $people): bool => array_values(collect($people)->pluck('id')->all()) === [$this->jane->id]);
            ($this->endTurn)($thread);
            // The turn of the automation that followed speaks only through its result.
            ThreadTurns::activeTurn($thread)->update(['turn_state' => TurnState::Completed]);
            app(PushTurnFinished::class)->handleCompleted(new TurnCompleted(TaskRun::query()->where('thread_id', $thread->id)->latest('id')->first()));
        },
        'shows the waiting run as one line that a person can only remove, which ends the run and frees its place in the day limit' => function () use ($reload): void {
            $this->automation->update(['daily_limit' => 2]);
            $thread = $reload();
            ($this->says)($this->jane, $thread, 'What is in them?');
            $waiting = ($this->run)();

            expect(collect(ThreadQueuedMessagesData::for($thread->refresh(), $this->jane))->firstWhere('source', 'automation'))
                ->toMatchArray(['text' => 'Run of the automation “Old reports”', 'canEditText' => false, 'canSteer' => false, 'canRemove' => true]);

            $message = PendingSteeringMessage::query()->where('source', 'automation')->sole();
            $this->actingAs($this->priya)->delete(route('threads.queued-messages.destroy', [$thread, $message->id]))->assertRedirect();

            expect($waiting->refresh()->state)->toBe(AutomationRunState::Skipped)
                ->and($waiting->headline)->toBe('Removed by Priya Shah')
                ->and($waiting->finished_at)->not->toBeNull()
                ->and(($this->run)()->state)->toBe(AutomationRunState::Running);
        },
        'never shows the text of a run as the words of the person it acts for' => function () use ($reload): void {
            $thread = $reload();
            ($this->run)();
            $turn = ThreadTurns::activeTurn($thread);

            $texts = collect(ThreadMessagesData::for($thread->refresh(), $this->priya));

            expect($texts->pluck('text')->all())->toBe(['Run of the automation “Old reports”', 'Run of the automation “Old reports”'])
                ->and($texts->pluck('authorName')->unique()->all())->toBe(['Yak'])
                ->and($texts->pluck('bodyHtml')->implode(''))->not->toContain('nobody is watching')
                ->and(TurnRequester::requestMessage($turn))->toBeNull()
                ->and(TurnRequester::stackLineOf(ThreadTurnMessage::query()->where('task_run_id', $turn->id)->orderBy('id')->get()))->toBe('Run of the automation “Old reports”');
        },
        'starts the next run when a person closed the thread in which the last one waits' => function () use ($reload): void {
            $thread = $reload();
            ($this->says)($this->jane, $thread, 'What is in them?');
            ($this->run)();
            expect(($this->run)()->headline)->toBe('The last run is still working.');

            $this->actingAs($this->jane)->post(route('threads.close', $thread))->assertRedirect();
            runPushedJobs(CloseThreadJob::class);

            expect(($this->run)()->state)->toBe(AutomationRunState::Running);
        },
    ], [$this->jane, $this->priya, $this->automation], function (): void {
        foreach ([ThreadPush::class, ThreadCommands::class, AccountConcurrency::class, ThreadSandbox::class, ClaudeAccountResolver::class] as $faked) {
            app()->forgetInstance($faked);
        }
        ($this->useFakeRunner)();
    });
});
