<?php

use App\Actions\RecordPullRequestOutcome;
use App\Channels\Slack\PreviewRepairMessenger;
use App\Enums\PreviewRepairVerdict;
use App\Enums\TaskStatus;
use App\Jobs\CreatePullRequestJob;
use App\Jobs\Deployments\RebuildDeploymentJob;
use App\Jobs\Deployments\ResolvePreviewRepairJob;
use App\Jobs\SendPreviewRepairMessagesJob;
use App\Models\BranchDeployment;
use App\Models\PreviewRepair;
use App\Models\Repository;
use App\Models\YakTask;
use App\Support\TaskTrigger;
use App\YakPromptBuilder;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeSandboxManager;

require_once __DIR__ . '/../../Support/FinishTurnHelpers.php';

function restOpenRepair(): PreviewRepair
{
    $repair = PreviewRepair::factory()->recipeWithOpenPullRequest()->create();
    $repair->task->update(['pr_url' => 'https://github.com/acme/site/pull/101', 'repo' => $repair->repository->slug]);

    return $repair;
}

function restPreviewRepairTask(): YakTask
{
    return YakTask::factory()->create([
        'source' => 'preview-repair',
        'mode' => 'fix',
        'external_url' => 'https://yak.test/deployments/740',
        'context' => json_encode([
            'branch_name' => 'contact-page',
            'pr_number' => 92,
            'head_sha' => '4cd838f',
            'phase' => 'refresh',
            'failing_command' => '$ docker build -t site .',
            'error_excerpt' => 'open Dockerfile: no such file or directory',
            'manifest' => ['port' => 8090, 'checkout_refresh' => 'docker build -t site .'],
        ]),
    ]);
}

it('asks the agent about the failed preview with its own prompt, and names it as the trigger', function () {
    $task = restPreviewRepairTask();
    $context = json_decode($task->context, true);
    $prompt = YakPromptBuilder::taskPrompt($task, $context);
    $trigger = TaskTrigger::describe($task);

    expect($prompt)->toContain('contact-page')
        ->toContain('refresh')
        ->toContain('open Dockerfile: no such file or directory')
        ->toContain('docker build -t site .')
        ->toContain('```preview_repair')
        ->not->toBe(YakPromptBuilder::taskPrompt($task->replicate()->fill(['source' => 'slack']), $context))
        ->and($trigger['label'])->toBe('Failed preview of contact-page')
        ->and($trigger['url'])->toBe('https://yak.test/deployments/740')
        ->and($trigger['lines'][0]['text'])->toContain('open Dockerfile');
});

it('pushes only a recipe fix that has commits', function (string $verdict, int $commits, PreviewRepairVerdict $recorded, bool $isPushed) {
    Queue::fake();
    $sandbox = (new FakeSandboxManager)->setCommitCount($commits);
    fakeAfterTurnCollaborators(shell: $sandbox);
    $messenger = Mockery::mock(PreviewRepairMessenger::class);
    $messenger->shouldReceive('verdictReached')->times($isPushed ? 0 : 1);
    app()->instance(PreviewRepairMessenger::class, $messenger);
    $summary = "Done.\n\n```preview_repair\n{\"verdict\": \"{$verdict}\", \"cause\": \"The {$verdict} is at fault.\", \"introduced_by\": null}\n```";
    [$task, $run] = endedTurn(resultEvent($summary), ['source' => 'preview-repair'], ['slug' => 'acme/site', 'ci_system' => 'none']);
    $repair = PreviewRepair::factory()->for(Repository::where('slug', 'acme/site')->sole())->create(['yak_task_id' => $task->id]);
    $task->update(['context' => json_encode(['preview_repair_id' => $repair->id])]);

    runFinisher($run);

    expect($sandbox->commandsMatching('git push') !== [])->toBe($isPushed)
        ->and($repair->refresh()->verdict)->toBe($recorded)
        ->and($repair->cause)->toBe("The {$verdict} is at fault.");

    $isPushed || expect($task->refresh()->status)->toBe(TaskStatus::Success);
})->with([
    'recipe with a commit' => ['recipe', 1, PreviewRepairVerdict::Recipe, true],
    'branch with a commit' => ['branch', 1, PreviewRepairVerdict::Branch, false],
    'recipe without a commit' => ['recipe', 0, PreviewRepairVerdict::Unknown, false],
]);

it('sends the repair message once the pull request exists', function () {
    Queue::fake([SendPreviewRepairMessagesJob::class]);
    $repair = restOpenRepair();

    (new ReflectionMethod(CreatePullRequestJob::class, 'recordOpened'))->invoke(new CreatePullRequestJob($repair->task), 101, now());

    Queue::assertPushed(SendPreviewRepairMessagesJob::class, fn (SendPreviewRepairMessagesJob $job) => $job->previewRepairId === $repair->id && $job->event === 'repair_opened');
});

it('resolves a merged repair once, and not a closed one', function () {
    Queue::fake([ResolvePreviewRepairJob::class]);
    $repair = restOpenRepair();
    $record = fn (bool $merged, string $via = 'webhook') => app(RecordPullRequestOutcome::class)->record('https://github.com/acme/site/pull/101', merged: $merged, via: $via);

    $record(false);
    Queue::assertNotPushed(ResolvePreviewRepairJob::class);

    $repair->task->update(['pr_closed_at' => null]);
    $record(true);
    $record(true, 'reconciler');

    Queue::assertPushed(ResolvePreviewRepairJob::class, 1);
    Queue::assertPushed(ResolvePreviewRepairJob::class, fn (ResolvePreviewRepairJob $job) => $job->previewRepairId === $repair->id);
});

it('rebuilds the previews that still fail when the repair merges, once', function () {
    Queue::fake([RebuildDeploymentJob::class]);
    $repair = restOpenRepair();
    $previews = BranchDeployment::factory()->for($repair->repository);
    $failed = $previews->failed()->create();
    $repair->deployments()->attach([$failed->id, $previews->running()->create()->id, $previews->destroyed()->create()->id], ['failed_at' => now()]);
    $messenger = Mockery::mock(PreviewRepairMessenger::class);
    $messenger->shouldReceive('rebuilt')->once()->with(Mockery::on(fn ($given) => $given->is($repair)), [$failed->id]);

    (new ResolvePreviewRepairJob($repair->id))->handle($messenger);
    (new ResolvePreviewRepairJob($repair->id))->handle($messenger);

    Queue::assertPushed(RebuildDeploymentJob::class, 1);
    Queue::assertPushed(RebuildDeploymentJob::class, fn (RebuildDeploymentJob $job) => $job->deploymentId === $failed->id);
    expect($repair->fresh()->resolved_at)->not->toBeNull();
});
