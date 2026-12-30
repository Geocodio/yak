<?php

use App\DataTransferObjects\SandboxWake;
use App\Enums\RunnerState;
use App\Enums\TeleportState;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadOwnerSide;
use App\Enums\ThreadSandboxState;
use App\Enums\TurnState;
use App\Jobs\PrepareTeleportUpJob;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Teleport;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\ThreadSession;
use App\Services\Teleport\OwnershipMover;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Contracts\SessionFileSync;
use App\Services\Threads\FakeSandboxManager;
use App\Services\Threads\ThreadCommands;
use App\Services\Threads\ThreadSandbox;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;
use Tests\Support\LocalGitSandboxManager;

require_once __DIR__ . '/CliTestHelpers.php';

beforeEach(function () {
    $this->tempDir = sys_get_temp_dir() . '/yak-up-wait-' . uniqid();
    mkdir($this->tempDir, 0777, true);
    $this->git = LocalGitSandboxManager::withRepository($this->tempDir);
    $this->git->branch = 'yak/up';
    $this->git->useBranchFromDefault('yak/up');
    $this->git->pushFromElsewhere('remote.txt', "pushed\n");
    $this->head = $this->git->git(['rev-parse', 'refs/heads/yak/up']);
    app()->instance(SandboxManager::class, $this->git);

    Repository::factory()->create(['slug' => 'acme/widgets', 'github_full_name' => 'acme/widgets']);
    [$this->device] = makeDevice();
    $this->device->update(['os' => 'darwin', 'arch' => 'arm64']);

    $this->thread = Thread::factory()->stopped()->ownedByDevice($this->device->id)->create(['repo' => 'acme/widgets', 'branch' => 'yak/up', 'local_repo_path' => '/Users/ada/widgets']);
    ThreadRepository::factory()->create(['thread_id' => $this->thread->id, 'repo' => 'acme/widgets', 'branch' => 'yak/up', 'sandbox_path' => $this->git->workspace]);

    $this->order = [];
    $this->ownerAtRestore = null;
    $this->sessions = Mockery::mock(SessionFileSync::class);
    $this->sessions->shouldReceive('restoreIntoSandbox')->andReturnUsing(function (Thread $thread) {
        $this->order[] = 'restore';
        $this->ownerAtRestore = Thread::withoutGlobalScopes()->find($thread->id)->owner_side;
    })->byDefault();
    app()->instance(SessionFileSync::class, $this->sessions);

    $this->wakes = [];
    $this->sandbox = Mockery::mock(ThreadSandbox::class);
    $this->sandbox->shouldReceive('ensureAwake')->andReturnUsing(function (Thread $thread) {
        $wake = array_shift($this->wakes) ?? SandboxWake::ready();

        if ($wake->ready) {
            $thread->forceFill(['sandbox_state' => ThreadSandboxState::Running])->save();
        }

        return $wake;
    });
    $this->sandbox->shouldReceive('endRunner')->byDefault();
    app()->instance(ThreadSandbox::class, $this->sandbox);
});

afterEach(function () {
    Carbon::setTestNow();
    File::deleteDirectory($this->tempDir);
});

/**
 * @param  array<string, mixed>  $payload
 */
function preparingUpTeleport(object $test, array $payload = []): Teleport
{
    return Teleport::factory()->up()->inState(TeleportState::Preparing)->create([
        'thread_id' => $test->thread->id, 'device_id' => $test->device->id, 'session_id' => 'aaaaaaaa-0000-4000-8000-000000000001',
        'branch_heads' => ['acme/widgets' => $test->head],
        'payload' => ['prepare_started_at' => now()->toIso8601String(), ...$payload],
    ]);
}

function runUpJob(Teleport $teleport): PrepareTeleportUpJob
{
    $job = new PrepareTeleportUpJob($teleport->id);
    $job->withFakeQueueInteractions();
    app()->call([$job, 'handle']);

    return $job;
}

/**
 * Pushes a commit the way the CLI does: to a ref outside refs/heads.
 *
 * @param  array<string, string>  $files
 */
function pushWorktreeHead(LocalGitSandboxManager $git, string $text, string $parent = 'main', array $files = []): string
{
    $tree = $git->git(['rev-parse', "{$parent}^{tree}"]);

    foreach ($files as $name => $contents) {
        file_put_contents("{$git->bare}/{$name}", $contents);
        $git->git(['read-tree', $tree]);
        $git->git(['update-index', '--add', '--cacheinfo', '100644,' . $git->git(['hash-object', '-w', $name]) . ",{$name}"]);
        $tree = $git->git(['write-tree']);
    }

    $commit = $git->git(['-c', 'user.name=Ada', '-c', 'user.email=ada@example.com', 'commit-tree', $tree, '-p', $parent, '-m', $text]);
    $git->git(['update-ref', 'refs/yak/worktrees/worktree-agent-a1', $commit]);

    return $commit;
}

it('keeps the thread on the device until the slot frees and the sandbox holds the pushed head', function () {
    $this->wakes = [SandboxWake::waitingForSlot(), SandboxWake::ready()];
    $teleport = preparingUpTeleport($this);

    $first = runUpJob($teleport);

    expect($teleport->refresh()->state)->toBe(TeleportState::Preparing)
        ->and($teleport->payload['waiting_for_slot'])->toBeTrue()
        ->and(Thread::withoutGlobalScopes()->find($this->thread->id)->owner_side)->toBe(ThreadOwnerSide::Device)
        ->and($this->order)->toBe([])
        ->and($this->git->calls)->toBe([]);
    $first->assertReleased((int) config('yak.teleport.slot_poll_seconds'));

    runUpJob($teleport);

    expect($this->git->git(['rev-parse', 'HEAD'], $this->git->workspace))->toBe($this->head)
        ->and($this->order)->toBe(['restore'])
        ->and($this->ownerAtRestore)->toBe(ThreadOwnerSide::Device)
        ->and($teleport->refresh()->state)->toBe(TeleportState::Completed)
        ->and(Thread::withoutGlobalScopes()->find($this->thread->id)->owner_side)->toBe(ThreadOwnerSide::Yak);
});

it('waits the same way while another process holds the restore lock', function () {
    $this->wakes = [SandboxWake::restoring(), SandboxWake::ready()];
    $teleport = preparingUpTeleport($this);

    $first = runUpJob($teleport);

    expect($teleport->refresh()->state)->toBe(TeleportState::Preparing)
        ->and($teleport->payload['waiting_for_slot'])->toBeFalse()
        ->and($this->git->calls)->toBe([])
        ->and(Thread::withoutGlobalScopes()->find($this->thread->id)->owner_side)->toBe(ThreadOwnerSide::Device);
    $first->assertReleased((int) config('yak.teleport.slot_poll_seconds'));

    runUpJob($teleport);

    expect($teleport->refresh()->failure_message)->toBeNull()->and($teleport->state)->toBe(TeleportState::Completed);
});

it('rebuilds a subagent worktree at the same path and keeps it out of the next commit', function () {
    $path = '.claude/worktrees/agent-a1';
    $head = pushWorktreeHead($this->git, 'one');
    $worktrees = fn (string $sha): array => ['worktrees' => [['path' => $path, 'branch' => 'worktree-agent-a1', 'head_sha' => $sha]]];

    $first = preparingUpTeleport($this, $worktrees($head));
    runUpJob($first);

    $folder = "{$this->git->workspace}/{$path}";
    expect($first->refresh()->failure_message)->toBeNull()
        ->and($first->state)->toBe(TeleportState::Completed)
        ->and($this->git->git(['rev-parse', 'HEAD'], $folder))->toBe($head)
        ->and($this->git->git(['branch', '--show-current'], $folder))->toBe('worktree-agent-a1')
        ->and($this->git->git(['status', '--porcelain'], $this->git->workspace))->toBe('');

    // The thread went back to the computer and comes up again with one more commit in the worktree.
    Thread::withoutGlobalScopes()->whereKey($this->thread->id)->update(['owner_side' => ThreadOwnerSide::Device, 'owner_device_id' => $this->device->id]);
    $next = pushWorktreeHead($this->git, 'two', $head);
    $second = preparingUpTeleport($this, $worktrees($next));
    runUpJob($second);

    expect($second->refresh()->state)->toBe(TeleportState::Completed)
        ->and($this->git->git(['rev-parse', 'HEAD'], $folder))->toBe($next);
});

it('keeps the work of Yak when a subagent worktree got work on both sides', function (string $change, bool $isConflict, bool $keepsOtherFiles) {
    $path = '.claude/worktrees/agent-a1';
    $folder = "{$this->git->workspace}/{$path}";
    $worktrees = fn (string $sha): array => ['worktrees' => [['path' => $path, 'branch' => 'worktree-agent-a1', 'head_sha' => $sha]]];
    $base = pushWorktreeHead($this->git, 'base', files: ['shared.txt' => 'base']);
    runUpJob(preparingUpTeleport($this, $worktrees($base)));

    expect(Process::path($folder)->run($change)->successful())->toBeTrue();
    $this->git->git(['add', '-A'], $folder);
    $this->git->git(['-c', 'user.name=Yak', '-c', 'user.email=yak@example.com', 'commit', '-m', 'On Yak'], $folder);
    $onYak = $this->git->git(['rev-parse', 'HEAD'], $folder);
    file_put_contents("{$folder}/loose.txt", 'loose');

    Thread::withoutGlobalScopes()->whereKey($this->thread->id)->update(['owner_side' => ThreadOwnerSide::Device, 'owner_device_id' => $this->device->id]);
    $fromComputer = pushWorktreeHead($this->git, 'computer', $base, ['shared.txt' => 'from the computer']);
    $second = preparingUpTeleport($this, $worktrees($fromComputer));
    runUpJob($second);

    $history = explode("\n", $this->git->git(['rev-list', 'HEAD'], $folder));
    $note = collect($this->git->calls)->map(fn (array $call): string => (string) ($call['arguments']['stdin'] ?? ''))->last(fn (string $text): bool => str_contains($text, 'Machine switch'));
    expect($second->refresh()->failure_message)->toBeNull()
        ->and($history)->toContain($onYak)->toContain($fromComputer)
        ->and(file_get_contents("{$folder}/shared.txt"))->toBe('from the computer')
        ->and($this->git->git(['status', '--porcelain'], $folder))->toBe('')
        ->and(file_exists("{$folder}/loose.txt"))->toBe($keepsOtherFiles)
        ->and($this->git->git(['log', '--full-history', '--format=%s', '--diff-filter=A', '--', 'loose.txt'], $folder))->not->toBe('')
        ->and(str_contains((string) $note, 'conflicting work'))->toBe($isConflict);
})->with([
    'in different files' => ['echo yak > other.txt', false, true],
    'in the same file' => ['echo yak > shared.txt', true, true],
    'in a file that Yak deleted' => ['rm shared.txt', true, false],
]);

it('still tells Claude about replaced work when the setup failed after the join', function () {
    $path = '.claude/worktrees/agent-a1';
    $folder = "{$this->git->workspace}/{$path}";
    $worktrees = fn (string $sha): array => ['worktrees' => [['path' => $path, 'branch' => 'worktree-agent-a1', 'head_sha' => $sha]]];
    $base = pushWorktreeHead($this->git, 'base', files: ['shared.txt' => 'base']);
    runUpJob(preparingUpTeleport($this, $worktrees($base)));
    file_put_contents("{$folder}/shared.txt", 'from yak');
    Thread::withoutGlobalScopes()->whereKey($this->thread->id)->update(['owner_side' => ThreadOwnerSide::Device, 'owner_device_id' => $this->device->id]);
    $fromComputer = pushWorktreeHead($this->git, 'computer', $base, ['shared.txt' => 'from the computer']);

    mkdir("{$this->git->workspace}/.yak");
    file_put_contents("{$this->git->workspace}/.yak/setup.sh", 'exit 1');
    $failed = preparingUpTeleport($this, $worktrees($fromComputer));
    runUpJob($failed);
    file_put_contents("{$this->git->workspace}/.yak/setup.sh", 'exit 0');
    $this->git->calls = [];
    $retry = preparingUpTeleport($this, $worktrees($fromComputer));
    runUpJob($retry);

    $note = collect($this->git->calls)->map(fn (array $call): string => (string) ($call['arguments']['stdin'] ?? ''))->implode("\n");
    expect($failed->refresh()->state)->toBe(TeleportState::Failed)
        ->and($retry->refresh()->state)->toBe(TeleportState::Completed)
        ->and($note)->toContain('conflicting work')
        ->and($this->thread->refresh()->moved_worktrees[0])->not->toHaveKey('replaced_commit');
});

it('leaves the thread on the device when a subagent worktree cannot come along', function (callable $arrange, string $message) {
    $payload = $arrange($this);
    $teleport = preparingUpTeleport($this, $payload);

    runUpJob($teleport);

    expect($teleport->refresh()->state)->toBe(TeleportState::Failed)
        ->and($teleport->failure_message)->toBe($message)
        ->and(Thread::withoutGlobalScopes()->find($this->thread->id)->owner_side)->toBe(ThreadOwnerSide::Device);
})->with([
    'its commit was never pushed' => [
        fn (object $test): array => ['worktrees' => [['path' => 'wt', 'branch' => 'gone', 'head_sha' => 'abc1234']]],
        'Moving the subagent worktree wt failed.',
    ],
    'the repository is not set up yet' => [
        function (object $test): array {
            $test->wakes = [SandboxWake::restoring()];
            $test->thread->forceFill(['blocked_reason' => ThreadBlockReason::RepositorySetupFailed])->save();

            return ['worktrees' => [['path' => 'wt', 'branch' => 'b', 'head_sha' => 'abc1234']]];
        },
        'acme/widgets is not set up on Yak yet, so the subagent worktrees cannot move. Run yak teleport again after its setup.',
    ],
]);

it('gives up after the slot wait and leaves the thread on the device', function () {
    $start = Carbon::parse('2026-11-11 10:00:00');
    Carbon::setTestNow($start);
    $this->wakes = [SandboxWake::waitingForSlot(), SandboxWake::waitingForSlot()];
    $teleport = preparingUpTeleport($this);
    $this->sessions->shouldNotReceive('restoreIntoSandbox');
    $mover = Mockery::mock(OwnershipMover::class);
    $mover->shouldNotReceive('toYak');
    app()->instance(OwnershipMover::class, $mover);

    runUpJob($teleport)->assertReleased((int) config('yak.teleport.slot_poll_seconds'));
    expect($teleport->refresh()->state)->toBe(TeleportState::Preparing);

    Carbon::setTestNow($start->copy()->addMinutes((int) config('yak.teleport.slot_wait_minutes') + 1));
    $second = runUpJob($teleport);

    expect($teleport->refresh()->state)->toBe(TeleportState::Failed)
        ->and($teleport->failure_code)->toBe('no_sandbox_slot')
        ->and(Thread::withoutGlobalScopes()->find($this->thread->id)->owner_side)->toBe(ThreadOwnerSide::Device);
    $second->assertNotReleased();
});

it('names the silent server while it waits for it, and when it gives up', function () {
    $start = Carbon::parse('2026-11-11 10:00:00');
    Carbon::setTestNow($start);
    $this->wakes = [SandboxWake::serverUnreachable(), SandboxWake::serverUnreachable()];
    $teleport = preparingUpTeleport($this);

    runUpJob($teleport);
    expect($teleport->refresh()->progress)->toContain(['step' => 'restore', 'status' => 'running', 'detail' => 'waiting for the server of the sandbox, which does not answer']);

    Carbon::setTestNow($start->copy()->addMinutes((int) config('yak.teleport.slot_wait_minutes') + 1));
    runUpJob($teleport);

    expect($teleport->refresh()->failure_code)->toBe('server_unreachable')
        ->and($teleport->failure_message)->toContain('does not answer');
});

it('starts the slot clock when the claim time is missing', function () {
    Carbon::setTestNow(Carbon::parse('2026-11-11 10:00:00'));
    $this->wakes = [SandboxWake::waitingForSlot()];
    $teleport = preparingUpTeleport($this);
    $teleport->forceFill(['payload' => []])->save();

    runUpJob($teleport);

    expect($teleport->refresh()->state)->toBe(TeleportState::Preparing)
        ->and(Carbon::parse($teleport->payload['prepare_started_at'])->equalTo(now()))->toBeTrue();
});

it('writes the teleport environment note for a sandbox that was restored', function () {
    $this->thread->forceFill(['sandbox_state' => ThreadSandboxState::Destroyed, 'sandbox_container' => null])->save();
    $teleport = preparingUpTeleport($this);

    runUpJob($teleport);

    $note = collect($this->git->calls)->first(fn (array $call): bool => str_contains((string) ($call['arguments']['stdin'] ?? ''), 'Machine switch'));
    expect($note)->not->toBeNull();
});

it('starts a fresh runner that resumes the restored session on the next turn', function () {
    app()->forgetInstance(ThreadSandbox::class);
    $realSandbox = app(ThreadSandbox::class);
    $this->sandbox->shouldReceive('endRunner')->andReturnUsing(fn (Thread $thread) => $realSandbox->endRunner($thread));
    app()->instance(ThreadSandbox::class, $this->sandbox);

    $account = ClaudeAccount::factory()->create();
    $this->thread->forceFill(['claude_account_id' => $account->id, 'runner_state' => RunnerState::Idle, 'sandbox_container' => 'yak-thread-1'])->save();
    $session = ThreadSession::factory()->create(['thread_id' => $this->thread->id]);

    Sleep::fake();
    Sleep::whenFakingSleep(fn () => Thread::withoutGlobalScopes()->whereKey($this->thread->id)->update(['runner_state' => RunnerState::None]));

    runUpJob(preparingUpTeleport($this));

    $thread = Thread::withoutGlobalScopes()->find($this->thread->id);
    $channel = "threads:{$thread->id}";
    expect(app(BrokerStreams::class)->commands($channel))->toBe([['type' => 'end']])
        ->and($thread->runner_state)->toBe(RunnerState::None);

    app()->instance(SandboxManager::class, new FakeSandboxManager);
    app()->forgetInstance(ThreadCommands::class);
    app()->forgetInstance(ThreadTurns::class);

    $run = TaskRun::factory()->create(['thread_id' => $thread->id, 'turn_state' => TurnState::Pending, 'claude_account_id' => $account->id]);
    app(ThreadTurns::class)->dispatchTurn($thread, $run);

    $start = collect(app(BrokerStreams::class)->commands($channel))->firstWhere('type', 'start_runner');
    expect($start['start']['resume'])->toBe($session->session_id);
});
