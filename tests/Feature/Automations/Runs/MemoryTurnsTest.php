<?php

use App\Enums\AutomationRunState;
use App\Enums\RunnerState;
use App\Enums\ThreadVisibility;
use App\Enums\TurnState;
use App\Events\TurnCompleted;
use App\Events\TurnFailed;
use App\Models\AutomationMemoryVersion;
use App\Models\Thread;
use App\Services\Automations\AutomationMemory;
use App\Services\Automations\AutomationNotice;
use App\Services\Automations\AutomationOutcomes;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\ThreadCloser;
use App\Services\Threads\ThreadDeleter;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\FilesystemSandboxManager;

require_once __DIR__ . '/Helpers.php';
require_once __DIR__ . '/../../../Support/ThreadTurnsHelpers.php';

beforeEach(function (): void {
    $this->fresh = function (): void {
        Queue::fake();
        Mail::fake();
        $this->sandbox = new FilesystemSandboxManager;
        app()->instance(SandboxManager::class, $this->sandbox);
        $this->notice = Mockery::mock(AutomationNotice::class)->shouldIgnoreMissing();
        app()->instance(AutomationNotice::class, $this->notice);
        $this->memory = app(AutomationMemory::class);
    };
    $this->path = '/home/yak/automation-memory/acme__app.md';
    $this->outcomes = fn (): AutomationOutcomes => app(AutomationOutcomes::class);
});

it('gives a run its memory before every turn', function (): void {
    runsAreaTogether($this, [
        'seeds the memory, counts the turn for the run and ends the wait before every turn of a run thread' => function (): void {
            [$thread, $task] = threadWithTask();
            [$run, , , $automation] = runsAreaRun(['asked_at' => now()], ['repository' => $thread->repo]);
            $run->forceFill(['thread_id' => $thread->id, 'repository' => $thread->repo])->save();
            $thread->forceFill(['automation_run_id' => $run->id, 'runner_state' => RunnerState::Idle, 'runner_model' => 'sonnet'])->save();
            $version = $this->memory->save($automation, $thread->repo, "- the deploy is flaky\n");
            fakeTurnCollaborators()['commands']->shouldReceive('turn')->once();
            $turn = runsAreaTurn($thread, ['yak_task_id' => $task->id, 'claude_account_id' => $thread->claude_account_id, 'turn_state' => TurnState::Pending, 'prompt_uuid' => (string) Str::uuid(), 'prompt' => 'go']);

            app(ThreadTurns::class)->dispatchTurn($thread, $turn);

            expect(array_values($this->sandbox->disks[$thread->id]))->toBe(["- the deploy is flaky\n"])
                ->and($turn->refresh()->automation_run_id)->toBe($run->id)
                ->and($run->refresh()->asked_at)->toBeNull()
                ->and($run->memory_version_seen_id)->toBe($version->id);
        },
        'keeps the run waiting for its answer when the sandbox cannot take the memory' => function (): void {
            [$run, $thread, $turn] = runsAreaRun(['asked_at' => now()]);
            $this->sandbox->failures = ['mkdir -p' => 'disk full'];

            expect(fn () => ($this->outcomes)()->turnStarting($thread, $turn))->toThrow(RuntimeException::class)
                ->and($run->refresh()->asked_at)->not->toBeNull();
        },
        'leaves a turn of a thread without a run alone' => function (): void {
            $thread = Thread::factory()->create();
            $turn = runsAreaTurn($thread);

            ($this->outcomes)()->turnStarting($thread, $turn);

            expect($turn->refresh()->automation_run_id)->toBeNull()->and($this->sandbox->disks[$thread->id] ?? [])->toBe([]);
        },
    ]);
});

it('saves what the agent wrote when a turn ends', function (): void {
    runsAreaTogether($this, [
        'reads the file back when the turn ends, saves what changed and clears an earlier note' => function (): void {
            [$run, $thread, $turn, $automation] = runsAreaRun(['memory_note' => 'Memory not saved: earlier.']);
            ($this->outcomes)()->turnStarting($thread, $turn);
            $this->sandbox->disks[$thread->id][$this->path] = "- new fact\n";

            event(new TurnCompleted($turn));

            $saved = $this->memory->current($automation, 'acme/app');
            expect($saved->content)->toBe("- new fact\n")->and($saved->automation_run_id)->toBe($run->id)
                ->and($run->refresh()->only(['memory_version_saved_id', 'memory_note']))->toBe(['memory_version_saved_id' => $saved->id, 'memory_note' => null])
                ->and($run->state)->toBe(AutomationRunState::Result);
        },
        'saves it and keeps the run open when the turn goes on by itself on another account' => function (): void {
            [$run, $thread, $turn, $automation] = runsAreaRun();
            ($this->outcomes)()->turnStarting($thread, $turn);
            $this->sandbox->disks[$thread->id][$this->path] = "- half of the work\n";
            $turn->update(['turn_state' => TurnState::Failed]);

            event(new TurnFailed($turn, isContinued: true));

            expect($this->memory->current($automation, 'acme/app')->content)->toBe("- half of the work\n")
                ->and($run->refresh()->state)->toBe(AutomationRunState::Running);
        },
        'saves nothing when the file did not change' => function (): void {
            [$run, $thread, $turn, $automation] = runsAreaRun();
            $this->memory->save($automation, 'acme/app', 'same');
            ($this->outcomes)()->turnStarting($thread, $turn);

            ($this->outcomes)()->turnEnded($thread, $turn);

            expect(AutomationMemoryVersion::query()->count())->toBe(1)->and($run->refresh()->memory_version_saved_id)->toBeNull();
        },
        'saves a file at the limit and not one over it, which it tells the creator and the run' => [function (int $length, ?string $note): void {
            [$run, $thread, $turn, $automation] = runsAreaRun();
            $this->memory->save($automation, 'acme/app', 'kept');
            ($this->outcomes)()->turnStarting($thread, $turn);
            $this->sandbox->disks[$thread->id][$this->path] = str_repeat('é', $length);
            $this->notice->shouldReceive('tellCreator')->times($note === null ? 0 : 1)->withArgs(fn ($told, string $sentence): bool => $sentence === $note);

            ($this->outcomes)()->turnEnded($thread, $turn);

            expect($this->memory->current($automation, 'acme/app')->content)->toBe($note === null ? str_repeat('é', $length) : 'kept')
                ->and($run->refresh()->memory_note)->toBe($note)
                ->and($run->state)->toBe(AutomationRunState::Result);
        }, [
            [8000, null],
            [8001, 'Memory not saved: 8001 characters, limit 8,000.'],
        ]],
        'keeps the last version and still settles the run when the file cannot be read' => function (): void {
            [$run, $thread, $turn, $automation] = runsAreaRun();
            $this->memory->save($automation, 'acme/app', 'kept');
            $this->sandbox->failures = ['tail -c' => 'no sandbox'];

            ($this->outcomes)()->turnEnded($thread, $turn);

            expect($this->memory->current($automation, 'acme/app')->content)->toBe('kept')
                ->and($run->refresh()->state)->toBe(AutomationRunState::Result);
        },
        'saves the partial notes of a failed turn' => function (): void {
            [$run, $thread, $turn, $automation] = runsAreaRun();
            ($this->outcomes)()->turnStarting($thread, $turn);
            $this->sandbox->disks[$thread->id][$this->path] = 'half';

            event(new TurnFailed($turn));

            expect($this->memory->current($automation, 'acme/app')->content)->toBe('half')->and($run->refresh()->state)->toBe(AutomationRunState::Failed);
        },
        'reads the memory before the quiet close destroys the sandbox' => function (): void {
            [, $thread, $turn, $automation] = runsAreaRun(['state' => AutomationRunState::Quiet]);
            ($this->outcomes)()->turnStarting($thread, $turn);
            $this->sandbox->disks[$thread->id][$this->path] = 'learned';

            ($this->outcomes)()->turnEnded($thread, $turn);

            expect($this->memory->current($automation, 'acme/app')->content)->toBe('learned')->and($thread->refresh()->isOpen())->toBeFalse();
        },
    ]);
});

it('merges, protects and rescues what was written', function (): void {
    runsAreaTogether($this, [
        'keeps the lines that a version saved during the turn added, beside what the agent wrote' => [function (?string $before, string $during, string $agent, string $result): void {
            [, $thread, $turn, $automation] = runsAreaRun();
            $before === null || $this->memory->save($automation, 'acme/app', $before);
            ($this->outcomes)()->turnStarting($thread, $turn);
            $this->memory->save($automation, 'acme/app', $during, note: 'A draft was decided');
            $this->sandbox->disks[$thread->id][$this->path] = $agent;

            ($this->outcomes)()->turnEnded($thread, $turn);

            expect($this->memory->current($automation, 'acme/app')->content)->toBe($result);
        }, [
            'added line' => ["# Notes\n- old fact\n", "# Notes\n- old fact\n- A person skipped a draft.\n", "# Notes\n- old fact\n- new fact\n", "# Notes\n- old fact\n- new fact\n- A person skipped a draft.\n"],
            'the agent deleted a line it saw' => ["- stale\n", "- stale\n- added\n", "- fresh\n", "- fresh\n- added\n"],
            'blank and repeated lines' => ["- a\n", "- a\n\n   \n  - b  \n", "- a\n- b\n", "- a\n- b\n"],
            'nothing was there before' => [null, "- from a person\n", "- mine\n", "- mine\n- from a person\n"],
        ]],
        'lets a later turn of the run delete a line its own earlier turn saved' => function (): void {
            [, $thread, $turn, $automation] = runsAreaRun();
            $this->memory->save($automation, 'acme/app', "- keep\n");
            ($this->outcomes)()->turnStarting($thread, $turn);
            $this->sandbox->disks[$thread->id][$this->path] = "- keep\n- wrong guess\n";
            ($this->outcomes)()->turnEnded($thread, $turn);

            $later = runsAreaTurn($thread);
            ($this->outcomes)()->turnStarting($thread, $later);
            $this->sandbox->disks[$thread->id][$this->path] = "- keep\n";
            ($this->outcomes)()->turnEnded($thread, $later);

            expect($this->memory->current($automation, 'acme/app')->content)->toBe("- keep\n");
        },
        'keeps what a private thread learned out of a memory that the team reads' => [function (bool $isPrivateAutomation, ?string $saved): void {
            [, $thread, $turn, $automation, $person] = runsAreaRun(automation: ['is_private' => $isPrivateAutomation]);
            $thread->forceFill(['visibility' => ThreadVisibility::Private, 'owner_user_id' => $person->id])->save();
            ($this->outcomes)()->turnStarting($thread, $turn);
            $this->sandbox->disks[$thread->id][$this->path] = '- the customer list';

            ($this->outcomes)()->turnEnded($thread, $turn);

            expect($this->memory->current($automation, 'acme/app')?->content)->toBe($saved);
        }, [
            'team automation' => [false, null],
            'private automation' => [true, '- the customer list'],
        ]],
        'reads nothing back from a thread that is not the root' => function (): void {
            [$run, $thread, , $automation] = runsAreaRun();
            $child = Thread::factory()->create(['root_thread_id' => $thread->id, 'parent_thread_id' => $thread->id]);
            $this->sandbox->disks[$child->id][$this->path] = 'from a child';

            $this->memory->readBack($child, $run);

            expect($this->memory->current($automation, 'acme/app'))->toBeNull();
        },
        'keeps what the agent wrote when its thread goes away during the turn' => [function (Closure $goesAway): void {
            [$run, $thread, $turn, $automation] = runsAreaRun();
            ($this->outcomes)()->turnStarting($thread, $turn);
            $turn->update(['turn_state' => TurnState::Running]);
            $this->sandbox->disks[$thread->id][$this->path] = "- learned before the close\n";

            $goesAway($thread->refresh());

            expect($this->memory->current($automation, 'acme/app')?->content)->toBe("- learned before the close\n")
                ->and($run->refresh()->state)->toBe(AutomationRunState::Skipped);
        }, [
            'close' => [fn (Thread $thread) => app(ThreadCloser::class)->close($thread, 'manual')],
            'delete' => [fn (Thread $thread) => app(ThreadDeleter::class)->delete($thread)],
        ]],
    ]);
});
