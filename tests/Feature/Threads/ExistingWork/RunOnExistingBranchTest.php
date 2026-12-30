<?php

use App\Enums\TaskMode;
use App\Enums\TaskRunKind;
use App\Enums\TaskStatus;
use App\Jobs\AfterTurn\FinishFollowUpTurnJob;
use App\Jobs\AfterTurn\FinishRetryTurnJob;
use App\Jobs\AfterTurn\FinishRunYakTurnJob;
use App\Jobs\ProcessCIResultJob;
use App\Jobs\ResearchYakJob;
use App\Jobs\RunYakJob;
use App\Jobs\Webhooks\ProcessWebhookJob;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use App\Providers\ChannelServiceProvider;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakeSandboxManager;

require_once __DIR__ . '/../../../Support/FinishTurnHelpers.php';

beforeEach(fn () => Queue::fake()->except(ProcessWebhookJob::class));

it('checks out the branch of the person and gives an extra repository a branch of its own', function () {
    $context = pendingRunYak(['branch_name' => 'pricing-table']);
    $context['thread']->forceFill(['builds_on_existing_branch' => true, 'branch' => 'pricing-table'])->save();
    $extra = ThreadRepository::factory()->changes()->create(['thread_id' => $context['thread']->id, 'repo' => 'acme/lib', 'branch' => null]);

    (new RunYakJob($context['task']))->handle();

    expect($context['task']->refresh()->status)->toBe(TaskStatus::Running)
        ->and($context['task']->branch_name)->toBe('pricing-table')
        ->and($context['shell']->commandsMatching("git checkout -B 'pricing-table' 'origin/pricing-table'"))->toHaveCount(1)
        ->and($extra->refresh()->branch)->toBe("yak/thread-{$context['thread']->id}");
});

it('fails with a reason when the branch is gone from GitHub', function () {
    $context = pendingRunYak(['branch_name' => 'pricing-table'], (new FakeSandboxManager)->failCommand('git ls-remote', '', 2));
    $context['thread']->forceFill(['builds_on_existing_branch' => true, 'branch' => 'pricing-table'])->save();

    (new RunYakJob($context['task']))->handle();

    expect($context['task']->refresh()->status)->toBe(TaskStatus::Failed)
        ->and($context['task']->error_log)->toContain('The branch pricing-table is no longer on GitHub')
        ->and($context['shell']->commandsMatching('git checkout'))->toBe([]);
});

it('never forces a push to the branch of a person', function (string $finisher, TaskRunKind $kind) {
    [$task, $run, $thread] = endedTurn(taskAttributes: ['branch_name' => 'pricing-table'], repositoryAttributes: ['ci_system' => 'github_actions'], kind: $kind);
    $thread->forceFill(['builds_on_existing_branch' => true, 'branch' => 'pricing-table'])->save();
    $shell = fakeAfterTurnCollaborators()['shell'];

    runFinisher($run, $finisher);

    expect($shell->commandsMatching("git push origin 'HEAD:pricing-table'"))->toHaveCount(1)
        ->and($shell->commandsMatching('--force'))->toBe([])
        ->and($task->refresh()->status)->toBe(TaskStatus::AwaitingCi);
})->with([
    'first run' => [FinishRunYakTurnJob::class, TaskRunKind::Initial],
    'retry after CI' => [FinishRetryTurnJob::class, TaskRunKind::Retry],
    'follow-up' => [FinishFollowUpTurnJob::class, TaskRunKind::FollowUp],
]);

it('counts only commits beyond the head of the branch as new work', function () {
    [$task, $run, $thread] = endedTurn(taskAttributes: ['branch_name' => 'pricing-table']);
    $thread->forceFill(['builds_on_existing_branch' => true])->save();
    $shell = fakeAfterTurnCollaborators(shell: (new FakeSandboxManager)->setCommitCount(0))['shell'];

    runFinisher($run);

    expect($shell->commandsMatching('git rev-list --count origin/pricing-table..HEAD'))->not->toBe([])
        ->and($shell->commandsMatching('git push'))->toBe([])
        ->and($task->refresh()->status)->toBe(TaskStatus::Success);
});

function checkSuiteOn(string $branch): TestResponse
{
    config()->set('yak.channels.github', [...(array) config('yak.channels.github'), 'app_id' => '123', 'private_key' => 'key', 'webhook_secret' => 'secret']);
    (new ChannelServiceProvider(app()))->boot();
    $payload = ['action' => 'completed', 'check_suite' => ['head_branch' => $branch, 'conclusion' => 'success', 'head_sha' => 'abc123'], 'repository' => ['full_name' => 'acme/website']];

    return test()->postJson('/webhooks/ci/github', $payload, ['X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', json_encode($payload), 'secret'), 'X-GitHub-Event' => 'check_suite']);
}

it('hears the CI of a branch that a thread continues, and of no other branch of a person', function () {
    Repository::factory()->create(['slug' => 'acme/website', 'ci_system' => 'github_actions']);
    $thread = Thread::factory()->create(['repo' => 'acme/website', 'builds_on_existing_branch' => true]);
    $task = YakTask::factory()->awaitingCi()->create(['repo' => 'acme/website', 'branch_name' => 'pricing-table', 'thread_id' => $thread->id]);
    // A newer run of somebody else on the same branch, such as a `/yak` comment.
    YakTask::factory()->awaitingCi()->create(['repo' => 'acme/website', 'branch_name' => 'pricing-table', 'targets_external_pr' => true]);
    YakTask::factory()->awaitingCi()->create(['repo' => 'acme/website', 'branch_name' => 'other']);

    confirmBranchHead('acme/website', 'pricing-table', 'abc123');
    Http::fake(['api.github.com/repos/acme/website/commits/abc123/check-runs*' => Http::response(['total_count' => 0, 'check_runs' => []])]);

    checkSuiteOn('pricing-table')->assertWebhookJson(['dispatched' => true]);
    checkSuiteOn('other')->assertWebhookJson(['skipped' => 'not a yak branch']);

    Queue::assertPushed(ProcessCIResultJob::class, 1);
    Queue::assertPushed(fn (ProcessCIResultJob $job): bool => $job->task->is($task));
});

it('leaves the CI of an earlier commit alone while the first run works', function () {
    Repository::factory()->create(['slug' => 'acme/website', 'ci_system' => 'github_actions']);
    $thread = Thread::factory()->create(['repo' => 'acme/website', 'builds_on_existing_branch' => true]);
    YakTask::factory()->running()->create(['repo' => 'acme/website', 'branch_name' => 'pricing-table', 'thread_id' => $thread->id]);

    confirmBranchHead('acme/website', 'pricing-table', 'abc123');

    checkSuiteOn('pricing-table')->assertWebhookJson(['skipped' => 'the run has not pushed yet']);

    Queue::assertNotPushed(ProcessCIResultJob::class);
});

it('reads the branch of the person for a research question', function () {
    $context = pendingRunYak(['branch_name' => 'pricing-table', 'mode' => TaskMode::Research]);
    $context['thread']->forceFill(['builds_on_existing_branch' => true, 'branch' => 'pricing-table'])->save();

    (new ResearchYakJob($context['task']))->handle();

    expect($context['shell']->commandsMatching("git checkout -B 'pricing-table' 'origin/pricing-table'"))->toHaveCount(1)
        ->and($context['shell']->commandsMatching('git reset --hard'))->toBe([]);

    // Research never gives a pull request to its thread, also when it names one.
    $url = 'https://github.com/acme/website/pull/482';
    $thread = Thread::factory()->create(['builds_on_existing_branch' => true, 'started_from_pull_request' => 482]);
    YakTask::factory()->create(['thread_id' => $thread->id, 'pr_url' => $url, 'mode' => TaskMode::Research]);

    expect(YakTask::followUpRootForPr($url))->toBeNull();
});
