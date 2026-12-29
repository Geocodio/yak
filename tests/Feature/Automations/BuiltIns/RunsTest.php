<?php

use App\Channels\Sentry\SentryIssueIntake;
use App\DataTransferObjects\TaskDescription;
use App\Enums\AutomationRunReason;
use App\Enums\AutomationRunState;
use App\Enums\BuiltInAutomation;
use App\Enums\DeploymentStatus;
use App\Enums\TaskStatus;
use App\Jobs\RunYakJob;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\BranchDeployment;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Automations\BuiltInAutomations;
use App\Services\Automations\BuiltInRuns;
use App\Services\PreviewRepair\PreviewFailureReporter;
use App\YakPromptBuilder;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/cases.php';

function builtInsAreaSentryIssue(string $id): TaskDescription
{
    return new TaskDescription('Boom', 'Fix it', 'sentry', $id, 'acme/api', ['culprit' => 'app/Checkout.php', 'error' => 'Boom', 'sentry_issue_url' => '']);
}

it('records on the board what each built-in job does', function (): void {
    builtInsAreaCases($this, [
        'records a run on the board for the task an engine started' => [function (): void {
            $person = User::factory()->create();
            $task = YakTask::factory()->create(['source' => 'flaky-test', 'repo' => 'acme/api', 'external_id' => 'flaky-test:commit:abc', 'description' => 'Fix flaky test: AlphaTest', 'context' => json_encode(['commit_sha' => 'abc']), 'responsible_user_id' => $person->id]);
            $automation = app(BuiltInAutomations::class)->row(BuiltInAutomation::FlakyTests);

            $run = app(BuiltInRuns::class)->started(BuiltInAutomation::FlakyTests, $task);

            expect($run->fresh())->automation_id->toBe($automation->id)->state->toBe(AutomationRunState::Running)->reason->toBe(AutomationRunReason::Time)
                ->repository->toBe('acme/api')->acts_for_user_id->toBe($person->id)->thread_id->toBe($task->thread_id)->headline->toBe('Fix flaky test: AlphaTest')
                ->automation_version_id->toBe($automation->current_version_id)->started_at->not->toBeNull()
                ->payload->toContain('flaky-test:commit:abc')->toContain('"commit_sha": "abc"');
        }],

        'cuts a long headline and payload' => [function (): void {
            $task = YakTask::factory()->create(['source' => 'ci-failure', 'description' => str_repeat('a', 201), 'context' => json_encode(['log' => str_repeat('b', 20000)])]);

            $run = app(BuiltInRuns::class)->started(BuiltInAutomation::CiFailures, $task);

            expect($run->headline)->toBe(str_repeat('a', 200) . '...')
                ->and(mb_strlen($run->payload))->toBe(16384)
                ->and($run->reason)->toBe(AutomationRunReason::Call);
        }],

        'ends the run with the task' => [function (string $source, TaskStatus $end, ?string $pullRequest, AutomationRunState $state, string $headline): void {
            $task = YakTask::factory()->running()->create(['source' => $source, 'description' => 'The work', 'pr_url' => null]);
            $run = app(BuiltInRuns::class)->started(BuiltInAutomation::from($source), $task);

            // Only a task that waits for an answer can expire.
            if ($end === TaskStatus::Expired) {
                $task->update(['status' => TaskStatus::AwaitingClarification]);
                expect($run->fresh()->state)->toBe(AutomationRunState::Running);
            }

            $task->update(['pr_url' => $pullRequest]);
            $task->update(['status' => $end]);

            expect($run->fresh())->state->toBe($state)->headline->toBe($headline)
                ->and($run->fresh()->finished_at)->not->toBeNull()
                ->and(Automation::query()->where('built_in', $source)->sole()->is_active)->toBeTrue();
        }, [
            'a PR' => ['sentry', TaskStatus::Success, 'https://github.com/acme/api/pull/9', AutomationRunState::Result, 'Opened https://github.com/acme/api/pull/9'],
            'nothing to change' => ['sentry', TaskStatus::Success, null, AutomationRunState::Quiet, 'The work'],
            'review suggestions' => ['tune-pr-reviews', TaskStatus::Success, null, AutomationRunState::Result, 'Suggestions are ready for an admin.'],
            'a failure' => ['ci-failure', TaskStatus::Failed, null, AutomationRunState::Failed, 'The run did not finish.'],
            'an expiry' => ['ci-failure', TaskStatus::Expired, null, AutomationRunState::Failed, 'The run did not finish.'],
            'a cancellation' => ['ci-failure', TaskStatus::Cancelled, null, AutomationRunState::Failed, 'The run was cancelled.'],
        ]],

        'leaves the run open for a task that still works, a follow-up and a task of a person' => [function (): void {
            $task = YakTask::factory()->pending()->create(['source' => 'ci-failure']);
            $run = app(BuiltInRuns::class)->started(BuiltInAutomation::CiFailures, $task);

            $task->update(['status' => TaskStatus::Running]);
            YakTask::factory()->running()->create(['source' => 'ci-failure', 'parent_task_id' => $task->id, 'thread_id' => $task->thread_id])->update(['status' => TaskStatus::Failed]);
            YakTask::factory()->running()->create(['source' => 'slack'])->update(['status' => TaskStatus::Failed]);

            expect($run->fresh()->state)->toBe(AutomationRunState::Running)
                ->and(AutomationRun::query()->count())->toBe(1);
        }],

        'does not stop an engine when the run cannot be recorded' => [function (): void {
            $task = YakTask::factory()->create(['source' => 'flaky-test']);
            $broken = Mockery::mock(BuiltInAutomations::class);
            $broken->shouldReceive('row')->andThrow(new RuntimeException('no row'));
            $this->app->instance(BuiltInAutomations::class, $broken);

            expect(app(BuiltInRuns::class)->started(BuiltInAutomation::FlakyTests, $task))->toBeNull();
        }],

        'adds the words of the team to the prompt of the engine, only when there are any' => [function (): void {
            $task = YakTask::factory()->create(['source' => 'flaky-test', 'repo' => 'acme/api', 'context' => json_encode(['tests' => [['test_name' => 'AlphaTest', 'test_class' => 'AlphaTest', 'failure_output' => 'boom']], 'commit_sha' => 'abc'])]);
            $runs = app(BuiltInRuns::class);
            $row = app(BuiltInAutomations::class)->row(BuiltInAutomation::FlakyTests);
            $row->update(['prompt' => "  {$row->prompt}\n"]);

            expect($runs->extraInstructions('flaky-test', 'acme/api'))->toBe('')
                ->and($runs->extraInstructions('slack', 'acme/api'))->toBe('')
                ->and(YakPromptBuilder::taskPrompt($task->fresh(), []))->not->toContain('Instructions from the team');

            $row->update(['repository_notes' => ['acme/api' => 'Use Pest, not PHPUnit.']]);
            expect($runs->extraInstructions('flaky-test', 'acme/api'))->toEndWith("**Instructions from the team for this job:**\n\nUse Pest, not PHPUnit.")
                ->and($runs->extraInstructions('flaky-test', 'acme/web'))->toBe('');

            $row->update(['prompt' => 'Never touch the billing tests.']);
            expect(YakPromptBuilder::taskPrompt($task->fresh(), []))->toContain("Instructions from the team for this job:**\n\nNever touch the billing tests.\n\nUse Pest, not PHPUnit.");
        }],

        'records a run when a Sentry issue starts a task, and holds the issues to the runs a day of the job' => [function (): void {
            ClaudeAccount::factory()->system()->create(['is_default' => true]);
            Queue::fake();
            $repository = Repository::factory()->create(['slug' => 'acme/api', 'sentry_policy' => ['dailyLimit' => 5]]);
            app(BuiltInAutomations::class)->row(BuiltInAutomation::SentryIssues)->update(['guardrails' => ['runs_per_day' => 1]]);

            expect(app(SentryIssueIntake::class)->handle(builtInsAreaSentryIssue('601'), $repository)->outcome)->toBe('created')
                ->and(app(SentryIssueIntake::class)->handle(builtInsAreaSentryIssue('602'), $repository)->outcome)->toBe('over_daily_limit');

            $run = AutomationRun::query()->sole();
            expect($run->automation->built_in)->toBe('sentry')
                ->and($run)->reason->toBe(AutomationRunReason::Call)->repository->toBe('acme/api')->payload->toContain('601');
            Queue::assertPushed(RunYakJob::class, 1);
        }],

        'records no run for a Sentry issue while the job is off' => [function (): void {
            $repository = Repository::factory()->create(['slug' => 'acme/api']);
            app(BuiltInAutomations::class)->switch(BuiltInAutomation::SentryIssues, false);

            expect(app(SentryIssueIntake::class)->handle(builtInsAreaSentryIssue('556'), $repository)->outcome)->toBe('turned_off')
                ->and(AutomationRun::query()->count())->toBe(0);
        }],

        'holds preview repair to the runs a day of its automation' => [function (): void {
            ClaudeAccount::factory()->system()->create(['is_default' => true]);
            Queue::fake();
            $repository = Repository::factory()->create(['deployments_enabled' => true]);
            app(BuiltInAutomations::class)->row(BuiltInAutomation::PreviewRepairs)->update(['daily_limit' => 1]);

            foreach (['deploy: first cause' => 'aaa', 'lifecycle: another cause entirely' => 'bbb'] as $reason => $sha) {
                app(PreviewFailureReporter::class)->report(BranchDeployment::factory()->for($repository)->failed($reason)->create(['current_commit_sha' => $sha, 'status' => DeploymentStatus::Failed]));
            }

            expect(YakTask::query()->where('source', 'preview-repair')->count())->toBe(1)
                ->and(AutomationRun::query()->sole()->automation->built_in)->toBe('preview-repair');
        }],
    ]);
});
