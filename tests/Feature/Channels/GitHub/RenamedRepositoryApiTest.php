<?php

use App\Channels\GitHub\ActionsBuildScanner;
use App\Channels\GitHub\NotificationDriver;
use App\Channels\GitHub\PollPullRequestReactionsJob;
use App\Enums\DeploymentStatus;
use App\Enums\NotificationType;
use App\Jobs\CreatePullRequestJob;
use App\Models\BranchDeployment;
use App\Models\GitHubInstallationToken;
use App\Models\PrReview;
use App\Models\PrReviewComment;
use App\Models\Repository;
use App\Models\YakTask;
use App\Services\DeploymentGitHubSync;
use App\Services\HealthCheck\RepositoriesCheck;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;

beforeEach(function () {
    config()->set('yak.channels.github.installation_id', 42);
    GitHubInstallationToken::factory()->create(['installation_id' => 42]);
    // Yak still knows the repository by its original slug.
    $this->repository = Repository::factory()->create(['slug' => 'acme/installer', 'github_full_name' => 'acme/infrastructure', 'default_branch' => 'main']);
    Http::fake([
        'api.github.com/repos/*/pulls' => Http::response(['number' => 42, 'html_url' => 'https://github.com/acme/infrastructure/pull/42']),
        'api.github.com/*' => Http::response([]),
    ]);
});

it('calls GitHub under the current name of a renamed repository', function (Closure $act, string $path) {
    $act->call($this);

    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), "api.github.com/repos/acme/infrastructure{$path}"));
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'repos/acme/installer'));
})->with([
    'opening a pull request' => [function () {
        Process::fake(['git diff --name-only *' => Process::result('src/Thing.php')]);
        $task = YakTask::factory()->awaitingCi()->create(['repo' => 'acme/installer', 'branch_name' => 'yak/FIX-1', 'source' => 'slack', 'result_summary' => 'Fixed it', 'attempts' => 1]);
        app()->call([new CreatePullRequestJob($task), 'handle']);
    }, '/pulls'],
    'commenting on a pull request' => [function () {
        $task = YakTask::factory()->create(['repo' => 'acme/installer', 'pr_url' => 'https://github.com/acme/infrastructure/pull/42']);
        app(NotificationDriver::class)->send($task, NotificationType::Progress, 'still working');
    }, '/issues/42/comments'],
    'scanning Actions runs' => [function () {
        app(ActionsBuildScanner::class)->getRecentFailures($this->repository, 24);
    }, '/actions/runs'],
    'the repository health check' => [function () {
        app(RepositoriesCheck::class)->run();
    }, ''],
    'polling comment reactions' => [function () {
        PrReviewComment::factory()->create(['pr_review_id' => PrReview::factory()->create(['repo' => 'acme/installer'])->id, 'github_comment_id' => 987]);
        app()->call([new PollPullRequestReactionsJob, 'handle']);
    }, '/pulls/comments/987/reactions'],
    'creating a deployment' => [function () {
        $deployment = BranchDeployment::factory()->create(['repository_id' => $this->repository->id, 'current_commit_sha' => 'abc123', 'github_deployment_id' => null]);
        app(DeploymentGitHubSync::class)->sync($deployment, DeploymentStatus::Starting);
    }, '/deployments'],
]);

it('maps a slug to the current GitHub name and passes an unknown one through', function () {
    expect(Repository::githubNameFor('acme/installer'))->toBe('acme/infrastructure')
        ->and(Repository::githubNameFor('unknown/repo'))->toBe('unknown/repo');
});
