<?php

use App\Enums\NotificationType;
use App\Enums\TaskRunKind;
use App\Enums\TaskStatus;
use App\Enums\TurnState;
use App\Jobs\ProcessCIResultJob;
use App\Jobs\RunYakJob;
use App\Jobs\SendNotificationJob;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use App\Services\ClaudeAccounts\ClaudeAccountResolver;
use App\Services\Threads\Preview\ThreadPreviewDevServer;
use App\YakPromptBuilder;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeSandboxManager;

require_once __DIR__ . '/../../Support/FinishTurnHelpers.php';

beforeEach(fn () => Queue::fake());

/** A task whose questions Dana has answered. */
function turnsAnswerScope(YakTask $task): YakTask
{
    $task->recordClarificationRound([sampleQuestion('scope')], 'Summary');
    $task->recordClarificationAnswers(['scope' => ['choices' => ['Option A'], 'other' => null]], null, 'Dana');

    return $task->fresh();
}

it('prepares the branch, writes one initial turn, says that it started and pushes nothing', function () {
    $context = pendingRunYak(['external_id' => 'ISSUE-42', 'description' => 'Fix the flaky importer']);
    $changes = ThreadRepository::factory()->changes()->create(['thread_id' => $context['thread']->id, 'repo' => 'acme/lib', 'branch' => null]);
    $docs = ThreadRepository::factory()->context()->create(['thread_id' => $context['thread']->id, 'repo' => 'acme/docs', 'branch' => null]);
    $this->partialMock(ThreadPreviewDevServer::class, fn ($devServer) => $devServer->shouldReceive('refreshManifest')->once());

    (new RunYakJob($context['task']))->handle();

    $run = TaskRun::query()->where('thread_id', $context['thread']->id)->sole();
    $task = $context['task']->refresh();
    $shell = $context['shell'];
    expect($run->kind)->toBe(TaskRunKind::Initial)
        ->and($run->turn_state)->toBe(TurnState::Running)
        ->and(array_column($context['sent'], 'command'))->toBe(['start_runner', 'turn'])
        ->and($context['sent'][1]['text'])->toContain('Fix the flaky importer')
        ->and($task->status)->toBe(TaskStatus::Running)
        ->and($task->attempts)->toBe(1)
        ->and($task->branch_name)->toBe('yak/ISSUE-42')
        ->and($context['thread']->refresh()->branch)->toBe('yak/ISSUE-42')
        ->and($changes->fresh()->branch)->toBe('yak/ISSUE-42')
        ->and($docs->fresh()->branch)->toBeNull()
        ->and($shell->commandsMatching('git checkout -B yak/ISSUE-42 origin/main'))->toHaveCount(1)
        ->and($shell->commandsMatching('git fetch'))->toHaveCount(1)
        ->and($shell->commandsMatching('git fetch')[0])->toContain('+refs/heads/yak/ISSUE-42*:refs/remotes/origin/yak/ISSUE-42*')
        ->and($shell->commandsMatching('git ls-remote --heads'))->toBe([])
        ->and($shell->commandsMatching('git push'))->toBe([]);
    Queue::assertNotPushed(ProcessCIResultJob::class);
    Queue::assertPushed(SendNotificationJob::class, fn (SendNotificationJob $job) => $job->type === NotificationType::Progress
        && str_contains($job->message, 'exploring the codebase'));
});

it('does not announce the start when that is turned off or on a retry', function (bool $enabled, int $attempts) {
    config()->set('yak.emit_start_progress', $enabled);
    $context = pendingRunYak(['attempts' => $attempts]);

    (new RunYakJob($context['task']))->handle();

    expect(array_column($context['sent'], 'command'))->toContain('turn');
    Queue::assertNotPushed(SendNotificationJob::class, fn (SendNotificationJob $job) => str_contains($job->message, 'exploring the codebase'));
})->with(['turned off' => [false, 0], 'a retry' => [true, 1]]);

it('fails the task and starts no turn when the branch cannot be prepared', function (string $command, string $output, string $error) {
    $context = pendingRunYak(['external_id' => 'ISSUE-44']);
    $context['shell']->failCommand($command, $output, 128);

    (new RunYakJob($context['task']))->handle();

    expect($context['task']->refresh()->status)->toBe(TaskStatus::Failed)
        ->and($context['task']->error_log)->toContain($error)
        ->and($context['sent'])->toBe([])
        ->and(TaskRun::query()->exists())->toBeFalse();

    if ($command === 'git for-each-ref') {
        expect($context['shell']->commandsMatching('git checkout -B'))->toBe([]);
    }
})->with([
    'the checkout fails' => ['git checkout -B yak/ISSUE-44', 'fatal: index.lock: File exists.', 'Could not check out the branch yak/ISSUE-44'],
    'the remote lookup fails' => ['git for-each-ref', 'fatal: Authentication failed', 'Authentication failed'],
]);

it('names the branch of a public repository without the ticket id', function () {
    $context = pendingRunYak(['external_id' => 'LINEAR-ENG-4711']);
    Repository::query()->where('slug', 'test-repo')->update(['github_visibility' => 'public']);

    (new RunYakJob($context['task']))->handle();

    expect($context['task']->refresh()->branch_name)->toBe('yak/' . $context['task']->public_id);
});

it('adds a counter suffix when the remote already has the branch', function () {
    $shell = new class extends FakeSandboxManager
    {
        public function run(string $containerName, string $command, ?int $timeout = null, bool $asRoot = false, ?string $input = null, ?callable $output = null, array $env = []): ProcessResult
        {
            return str_contains($command, 'git for-each-ref') ? Process::result("yak/ISSUE-42\nyak/ISSUE-42-2\n") : parent::run($containerName, $command, $timeout);
        }
    };
    $context = pendingRunYak(['external_id' => 'ISSUE-42'], $shell);

    (new RunYakJob($context['task']))->handle();

    expect($context['task']->refresh()->branch_name)->toBe('yak/ISSUE-42-3');
});

it('resets the tree and sends the full task when a fresh session is due', function () {
    $context = pendingRunYak(['description' => 'Fix the flaky importer', 'branch_name' => 'yak/old']);
    TaskRun::factory()->create(['yak_task_id' => $context['task']->id, 'thread_id' => $context['thread']->id, 'turn_state' => TurnState::Completed]);
    $context['thread']->forceFill(['fresh_session_pending' => true])->save();

    (new RunYakJob($context['task']))->handle();

    expect($context['shell']->commandsMatching('git reset --hard && git clean -fd'))->toHaveCount(1)
        ->and($context['shell']->commandsMatching('git checkout -B'))->toHaveCount(1)
        ->and($context['sent'][1]['text'])->toContain('Fix the flaky importer');
});

it('sends only the answers when the thread already holds the task', function () {
    $context = pendingRunYak(['branch_name' => 'yak/eng-1603', 'description' => 'Fix the flaky importer']);
    TaskRun::factory()->create(['yak_task_id' => $context['task']->id, 'thread_id' => $context['thread']->id, 'turn_state' => TurnState::Completed]);
    $task = turnsAnswerScope($context['task']);

    (new RunYakJob($task))->handle();

    expect(TaskRun::query()->latest('id')->first()->kind)->toBe(TaskRunKind::Clarification)
        ->and($context['sent'][1]['text'])->toContain("Q: Which scope should I use?\nA: Option A")->not->toContain(YakPromptBuilder::taskPrompt($task->fresh(), []))
        ->and($context['shell']->commands)->toBe([])
        ->and($task->fresh()->branch_name)->toBe('yak/eng-1603');
});

it('sends the task and the answers to a new thread and checks out the branch', function () {
    $context = pendingRunYak(['branch_name' => 'yak/eng-1603', 'description' => 'Fix the flaky importer']);

    (new RunYakJob(turnsAnswerScope($context['task'])))->handle();

    expect($context['sent'][1]['text'])->toContain('Fix the flaky importer', 'A: Option A')
        ->and($context['shell']->commandsMatching('git ls-remote --exit-code --heads origin'))->toHaveCount(1);
});

it('fails the task when its repository cannot be resolved', function (string $repo, array $expected) {
    Repository::factory()->create(['slug' => 'repo-a', 'is_active' => true]);
    Repository::factory()->create(['slug' => 'repo-b', 'is_active' => true]);
    $task = YakTask::factory()->pending()->create(['repo' => $repo]);

    (new RunYakJob($task))->handle();

    expect($task->refresh()->status)->toBe(TaskStatus::Failed)
        ->and($task->error_log)->toContain(...$expected);
})->with([
    'no repository chosen' => ['unknown', ['Could not determine which repo', 'repo-a', 'repo-b']],
    'a slug that Yak does not have' => ['non-existent-repo', ["'non-existent-repo' not found"]],
]);

it('fails the task when no Claude account is available', function () {
    $context = pendingRunYak();
    $context['thread']->update(['claude_account_id' => null]);
    app()->forgetInstance(ClaudeAccountResolver::class);
    app()->offsetUnset(ClaudeAccountResolver::class);

    (new RunYakJob($context['task']))->handle();

    expect($context['task']->refresh()->status)->toBe(TaskStatus::Failed)
        ->and($context['task']->error_log)->toBe('No Claude account is available. Ask an admin to add a Yak system account.');
});
