<?php

use App\Enums\RepositoryPermission;
use App\Http\Resources\UserActionRunsData;
use App\Jobs\Reviews\MergeReviewedPullRequestJob;
use App\Models\ActionRun;
use App\Models\AutomationEffect;
use App\Models\AutomationRun;
use App\Models\PrReviewFinding;
use App\Models\PrReviewRating;
use App\Models\Repository;
use App\Models\SandboxTemplateCopy;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use Illuminate\Database\Eloquent\Model;

function appRunFor(Model $subject, User $starter, array $attributes = []): ActionRun
{
    return ActionRun::factory()->create($attributes + ['subject_type' => $subject->getMorphClass(), 'subject_id' => $subject->id, 'kind' => 'thread.close', 'started_by_user_id' => $starter->id]);
}

it('shows a run to its starter and to whoever may view its thread, and to nobody else', function () {
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $ownerHeaders = phoneHeadersFor($owner);
    $otherHeaders = phoneHeadersFor($other);
    $team = appRunFor(Thread::factory()->create(['created_by_user_id' => $owner->id]), $owner);
    $private = appRunFor(privateThreadOf($owner), $owner);
    // A delete run outlives its thread, so only its starter can see it.
    $deleted = appRunFor($owner, $owner, ['kind' => 'thread.delete.abcd1234', 'status' => 'done', 'result' => ['redirectTo' => '/']]);

    $this->getJson("/api/app/v1/action-runs/{$team->id}", $ownerHeaders)->assertOk()->assertJsonPath('kind', 'thread.close')->assertJsonPath('status', 'pending');
    $this->getJson("/api/app/v1/action-runs/{$deleted->id}", $ownerHeaders)->assertOk()->assertJsonPath('result.redirectTo', '/');
    $this->getJson("/api/app/v1/action-runs/{$team->id}", $otherHeaders)->assertOk();
    $unknown = $this->getJson('/api/app/v1/action-runs/999999', $otherHeaders)->assertNotFound()->json();
    $this->getJson("/api/app/v1/action-runs/{$private->id}", $otherHeaders)->assertNotFound()->assertExactJson($unknown);
    $this->getJson("/api/app/v1/action-runs/{$deleted->id}", $otherHeaders)->assertNotFound();
    $this->getJson('/api/app/v1/action-runs/999999', $ownerHeaders)->assertNotFound();
});

it('hides the run of a thread whose repository the person cannot open', function () {
    $repository = Repository::factory()->create(['slug' => 'example/api']);
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $run = appRunFor(Thread::factory()->create(['repo' => 'example/api', 'created_by_user_id' => $owner->id]), $owner);
    letOpen($repository, RepositoryPermission::Write, $owner);
    askGitHubWhoOpensRepositories();

    $this->getJson("/api/app/v1/action-runs/{$run->id}", phoneHeadersFor($other))->assertNotFound();
});

it('follows the repository access of the person who started the run', function () {
    $repository = Repository::factory()->create(['slug' => 'example/api']);
    $starter = User::factory()->create();
    $runs = [
        appRunFor(YakTask::factory()->create(['repo' => 'example/api']), $starter),
        appRunFor(PrReviewRating::factory()->create(['pr_review_finding_id' => PrReviewFinding::factory()->create(['repo' => 'example/api'])->id]), $starter),
        appRunFor(AutomationEffect::factory()->create(['automation_run_id' => AutomationRun::factory()->create(['repository' => 'example/api'])->id]), $starter),
        appRunFor(SandboxTemplateCopy::factory()->create(['repository_id' => $repository->id]), $starter),
        appRunFor(Thread::factory()->create(['repo' => 'example/api']), $starter), appRunFor($repository, $starter), appRunFor($starter, $starter, ['kind' => MergeReviewedPullRequestJob::kindFor($repository->id, 7)])];
    $headers = phoneHeadersFor($starter);
    letOpen($repository, RepositoryPermission::Write, $starter);
    askGitHubWhoOpensRepositories();

    foreach ($runs as $run) {
        $this->getJson("/api/app/v1/action-runs/{$run->id}", $headers)->assertOk();
    }

    expect(UserActionRunsData::for($starter))->toHaveCount(1);
    $repository->people()->delete();
    askGitHubWhoOpensRepositories();

    foreach ($runs as $run) {
        $this->getJson("/api/app/v1/action-runs/{$run->id}", $headers)->assertNotFound();
    }

    expect(UserActionRunsData::for($starter))->toBe([]);
});

it('shows the run of a task without a thread to whoever can open its repository', function () {
    $repository = Repository::factory()->create(['slug' => 'example/api']);
    [$starter, $teammate, $outsider] = User::factory()->count(3)->create()->all();
    $run = appRunFor(YakTask::factory()->create(['repo' => 'example/api', 'thread_id' => null]), $starter, ['kind' => 'task.retry']);
    letOpen($repository, RepositoryPermission::Write, $starter, $teammate);
    askGitHubWhoOpensRepositories();

    $this->getJson("/api/app/v1/action-runs/{$run->id}", phoneHeadersFor($teammate))->assertOk()->assertJsonPath('kind', 'task.retry');
    $this->getJson("/api/app/v1/action-runs/{$run->id}", phoneHeadersFor($outsider))->assertNotFound();

    $private = appRunFor(YakTask::factory()->create(['repo' => 'example/api', 'thread_id' => privateThreadOf($starter, ['repo' => 'example/api'])->id]), $starter);
    $this->getJson("/api/app/v1/action-runs/{$private->id}", phoneHeadersFor($teammate))->assertNotFound();
});
