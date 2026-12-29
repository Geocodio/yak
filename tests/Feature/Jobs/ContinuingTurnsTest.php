<?php

use App\Enums\RunnerState;
use App\Enums\TaskMode;
use App\Enums\TaskRunKind;
use App\Enums\TaskStatus;
use App\Enums\ThreadSessionKind;
use App\Enums\TurnState;
use App\Jobs\ResearchFollowUpJob;
use App\Jobs\ResearchYakJob;
use App\Jobs\RetryYakJob;
use App\Jobs\RunFollowUpJob;
use App\Models\TaskRun;
use App\Models\User;
use App\Models\YakTask;
use App\Services\FollowUpTaskFactory;
use App\Services\Settings\AgentsMd;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../Support/FinishTurnHelpers.php';

beforeEach(fn () => Queue::fake());

/**
 * @param  array<string, mixed>  $attributes
 * @return array<string, mixed>
 */
function turnsRetrying(array $attributes = [], bool $hasSession = true): array
{
    $context = pendingRunYak(['branch_name' => 'yak/ISSUE-1', ...$attributes]);
    YakTask::query()->whereKey($context['task']->id)->update(['status' => TaskStatus::Retrying->value]);
    $context['task']->refresh();

    if ($hasSession) {
        $context['thread']->sessions()->create(['session_id' => 'sess_active', 'kind' => ThreadSessionKind::Main]);
    }

    return $context;
}

/**
 * The pending task of the context, as a follow-up of finished work on the same thread.
 *
 * @param  array<string, mixed>  $context
 * @param  array<string, mixed>  $attributes
 */
function turnsFollowUp(array $context, array $attributes = []): YakTask
{
    $parent = YakTask::factory()->success()->create([
        'repo' => 'test-repo', 'source' => 'slack', 'thread_id' => $context['thread']->id,
        'branch_name' => 'yak/ISSUE-1', 'session_id' => 'sess_parent',
    ]);
    $context['task']->update([
        'parent_task_id' => $parent->id, 'thread_id' => $context['thread']->id, 'branch_name' => 'yak/ISSUE-1',
        'description' => 'Please also rename the helper', ...$attributes,
    ]);

    return $context['task']->refresh();
}

it('writes a follow-up turn on the parent thread and checks out the branch', function () {
    $context = pendingRunYak();
    $task = turnsFollowUp($context);

    (new RunFollowUpJob($task))->handle();

    $run = TaskRun::query()->where('yak_task_id', $task->id)->sole();
    expect($run->kind)->toBe(TaskRunKind::FollowUp)
        ->and($run->thread_id)->toBe($context['thread']->id)
        ->and($task->refresh()->status)->toBe(TaskStatus::Running)
        ->and($context['sent'][1]['text'])->toContain('rename the helper')
        ->and($context['shell']->commandsMatching('git checkout yak/ISSUE-1'))->not->toBe([])
        ->and($context['shell']->commandsMatching('git push'))->toBe([]);
});

it('sends the answers when a follow-up resumes with them', function () {
    $context = pendingRunYak();
    $task = turnsFollowUp($context);
    $task->recordClarificationRound([sampleQuestion('scope')], 'Summary');
    $task->recordClarificationAnswers(['scope' => ['choices' => ['Option A'], 'other' => null]], null, 'Dana');

    (new RunFollowUpJob($task->refresh()))->handle();

    expect($context['sent'][1]['text'])->toContain('Option A');
});

it('fails a follow-up that has no branch', function () {
    $context = pendingRunYak();
    $task = turnsFollowUp($context, ['branch_name' => null]);

    (new RunFollowUpJob($task))->handle();

    expect($task->refresh()->status)->toBe(TaskStatus::Failed)
        ->and(TaskRun::query()->where('yak_task_id', $task->id)->exists())->toBeFalse();
});

it('puts a follow-up into the thread of the task it continues', function () {
    $context = pendingRunYak();
    $parent = YakTask::factory()->success()->create([
        'repo' => 'test-repo', 'thread_id' => $context['thread']->id, 'branch_name' => 'yak/ISSUE-1', 'pr_url' => 'https://github.com/o/r/pull/1', 'pr_number' => 1,
    ]);

    expect(app(FollowUpTaskFactory::class)->create($parent, 'More please', 'slack')->thread_id)->toBe($context['thread']->id);
});

it('never touches the working tree for a research follow-up', function () {
    $context = pendingRunYak();
    $task = turnsFollowUp($context, ['mode' => TaskMode::Research, 'branch_name' => null]);

    (new ResearchFollowUpJob($task))->handle();

    expect(TaskRun::query()->where('yak_task_id', $task->id)->sole()->kind)->toBe(TaskRunKind::FollowUp)
        ->and($context['shell']->commandsMatching('git checkout'))->toBe([])
        ->and($context['shell']->commandsMatching('git commit'))->toBe([])
        ->and($context['shell']->commandsMatching('git reset'))->toBe([]);
});

it('starts research on a new thread from the latest default branch', function () {
    $context = pendingRunYak(['mode' => TaskMode::Research]);

    (new ResearchYakJob($context['task']))->handle();

    expect(TaskRun::query()->where('thread_id', $context['thread']->id)->sole()->kind)->toBe(TaskRunKind::Research)
        ->and($context['shell']->commandsMatching('git reset --hard origin/main'))->not->toBe([])
        ->and($context['shell']->commandsMatching('git push'))->toBe([]);
});

it('leaves the tree alone for research on a thread that already ran', function () {
    $context = pendingRunYak(['mode' => TaskMode::Research]);
    TaskRun::factory()->create(['yak_task_id' => $context['task']->id, 'thread_id' => $context['thread']->id, 'turn_state' => TurnState::Completed]);

    (new ResearchYakJob($context['task']))->handle();

    expect($context['sent'])->not->toBe([])
        ->and($context['shell']->commandsMatching('git reset'))->toBe([])
        ->and($context['shell']->commandsMatching('git checkout'))->toBe([]);
});

it('fetches, resets to the pushed head and cleans for a CI retry, then resumes the session', function () {
    $context = turnsRetrying(['pr_opened_at' => now()]);
    $rules = str_repeat('🐃', AgentsMd::MAX_LENGTH);
    app(AgentsMd::class)->saveTeam($rules, User::factory()->create());
    $output = 'CI failed: test X ' . str_repeat('x', 70_000);

    (new RetryYakJob($context['task'], $output))->handle();

    $position = fn (string $needle): int|false => collect($context['shell']->commands)->search(fn (string $command): bool => str_contains($command, $needle));
    $run = TaskRun::query()->where('thread_id', $context['thread']->id)->sole();
    expect($position("git fetch origin 'yak/ISSUE-1'"))->toBeInt()
        ->and($position("git reset --hard 'origin/yak/ISSUE-1'"))->toBeGreaterThan($position("git fetch origin 'yak/ISSUE-1'"))
        ->and($position('git clean -fd'))->toBeGreaterThan($position("git reset --hard 'origin/yak/ISSUE-1'"))
        ->and($run->kind)->toBe(TaskRunKind::Retry)
        ->and(array_column($context['sent'], 'command'))->toBe(['start_runner', 'turn'])
        ->and($context['sent'][0]['resume'])->toBe('sess_active')
        ->and($context['sent'][1]['text'])->toContain($output)
        ->and($run->prompt)->toContain($output)
        ->and($context['thread']->refresh()->append_system_prompt)->toContain($rules)
        ->and($context['task']->refresh()->error_log)->toBeNull();
});

it('fetches the pushed branch again after a network blip', function () {
    $context = turnsRetrying(['pr_opened_at' => now()]);
    $context['shell']->failCommand("git fetch origin 'yak/ISSUE-1'", 'fatal: Could not resolve host: github.com', 128, times: 1);

    (new RetryYakJob($context['task'], 'CI failed'))->handle();

    expect($context['shell']->commandsMatching("git fetch origin 'yak/ISSUE-1'"))->toHaveCount(2)
        ->and($context['shell']->commandsMatching('git reset --hard'))->toHaveCount(1);
});

it('stops a retry before the reset when the branch cannot be fetched, keeping what fits of the error', function () {
    $context = turnsRetrying(['pr_opened_at' => now()]);
    $context['shell']->failCommand("git fetch origin 'yak/ISSUE-1'", 'fatal: Could not resolve host: ' . str_repeat('x', 70_000), 128);

    (new RetryYakJob($context['task'], 'CI failed'))->handle();

    $task = $context['task']->fresh();
    expect($context['shell']->commandsMatching('git reset --hard'))->toBe([])
        ->and($context['sent'])->toBe([])
        ->and($task->status)->toBe(TaskStatus::Failed)
        ->and($task->error_log)->toStartWith('Could not fetch the branch yak/ISSUE-1: fatal: Could not resolve host: xxx')
        ->and(strlen($task->error_log))->toBe(65_535);
});

it('only cleans for a branch that was never pushed and keeps the running session', function () {
    $context = turnsRetrying(['pr_opened_at' => null]);
    $context['shell']->failCommand('git ls-remote', '', 2);
    $context['thread']->forceFill(['runner_state' => RunnerState::Idle, 'runner_model' => 'sonnet'])->save();

    (new RetryYakJob($context['task'], 'CI failed'))->handle();

    expect($context['shell']->commandsMatching('git fetch'))->toBe([])
        ->and($context['shell']->commandsMatching('git reset'))->toBe([])
        ->and($context['shell']->commandsMatching('git clean -fd'))->toHaveCount(1)
        ->and(array_column($context['sent'], 'command'))->toBe(['turn'])
        ->and($context['thread']->sessions()->count())->toBe(1)
        ->and(TaskRun::query()->where('thread_id', $context['thread']->id)->sole()->kind)->toBe(TaskRunKind::Retry);
});

it('fails a retry on a pull request that Yak did not open', function () {
    $context = turnsRetrying(['targets_external_pr' => true], hasSession: false);

    (new RetryYakJob($context['task'], 'CI failed'))->handle();

    expect($context['task']->refresh()->status)->toBe(TaskStatus::Failed)
        ->and($context['sent'])->toBe([]);
});
