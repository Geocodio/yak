<?php

use App\Enums\DeploymentStatus;
use App\Enums\RepositoryPermission;
use App\Events\RepositoryBecamePublic;
use App\Jobs\Deployments\GarbageCollectTemplateSnapshotsJob;
use App\Jobs\Reviews\RunReviewBuildJob;
use App\Jobs\Reviews\RunReviewCopyJob;
use App\Jobs\Reviews\StartReviewCasesJob;
use App\Models\BranchDeployment;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\ReviewCaseSet;
use App\Models\ReviewCopy;
use App\Models\Thread;
use App\Models\User;
use App\Providers\ChannelServiceProvider;
use App\Services\IncusSandboxManager;
use App\Services\Repositories\RepositoryPeople;
use App\Services\Reviews\App\ReviewBuilds;
use App\Services\Reviews\App\ReviewCasePicking;
use App\Services\Reviews\App\ReviewCopies;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;

require_once __DIR__ . '/../../../Support/ReviewCopyHelpers.php';

beforeEach(function (): void {
    reviewWorld($this);
    Queue::fake();
});

test('opening a review gives each person a copy of their own, and the request waits for nothing', function (): void {
    $other = User::factory()->create();

    foreach ([$this->person, $other] as $person) {
        $this->actingAs($person)->postJson('/reviews/acme/widgets/7/app')->assertOk()->assertJsonPath('copies.head.state', 'starting');
        $this->actingAs($person)->postJson('/reviews/acme/widgets/7/app')->assertOk();
    }

    expect($this->ran)->toBe([])
        ->and(ReviewCopy::query()->withoutGlobalScopes()->whereNotNull('review_user_id')->count())->toBe(2)
        ->and(reviewCopyOf($this->person)->container_name)->not->toBe(reviewCopyOf($other)->container_name);
    Queue::assertPushed(RunReviewCopyJob::class, 2);
    Http::assertNothingSent();
});

test('a copy starts at the head with its own limits, saves its data and opens the first case', function (): void {
    $set = ReviewCaseSet::factory()->ready()->create(['repository_id' => $this->repository->id]);
    $copy = ReviewCopy::factory()->create(['repository_id' => $this->repository->id, 'review_user_id' => $this->person->id, 'template_version' => 4]);

    runReviewCopyJob($copy, 'start');

    $all = implode("\n", $this->ran);
    expect($copy->status)->toBe(DeploymentStatus::Running)
        ->and($copy->current_commit_sha)->toBe(REVIEW_HEAD)
        ->and($all)->toContain("incus copy yak-tpl-acme-widgets/ready-v4 {$copy->container_name}")
        ->toContain('limits.memory=4096MiB')
        ->toContain('environment.WEB_CONCURRENCY=2')
        ->toContain('git checkout --force ' . REVIEW_HEAD)
        ->and(array_column($this->caseRuns, 'action'))->toBe(['save', 'prepare']);

    $this->actingAs($this->person)->getJson('/reviews/acme/widgets/7/app')->assertOk()
        ->assertJsonPath('copies.head.state', 'running')
        ->assertJsonPath('copies.head.shown.setId', $set->id)
        ->assertJsonPath('copies.head.shown.status', 'ready')
        ->assertJsonPath('copies.head.shown.page', '/orders/12')
        ->assertJsonPath('cases.0.name', 'A long order')
        ->assertJsonMissingPath('copies.head.shown.session');
});

test('a start that waited in the queue uses the template that is there now', function (): void {
    $this->actingAs($this->person)->postJson('/reviews/acme/widgets/7/app')->assertOk();
    $copy = reviewCopyOf($this->person);
    // A setup that ran meanwhile deleted the template of version 4.
    $this->repository->update(['current_template_version' => 5]);

    runReviewCopyJob($copy, 'start');

    expect($copy->status)->toBe(DeploymentStatus::Running)
        ->and($copy->template_version)->toBe(5)
        ->and(implode("\n", $this->ran))->toContain("incus copy yak-tpl-acme-widgets/ready-v5 {$copy->container_name}")->not->toContain('ready-v4 ');
});

test('a copy says why it cannot start', function (Closure $arrange, string $code, string $reason): void {
    $arrange($this);
    $copy = ReviewCopy::factory()->create(['repository_id' => $this->repository->id, 'review_user_id' => $this->person->id]);

    runReviewCopyJob($copy, 'start');

    $this->actingAs($this->person)->getJson('/reviews/acme/widgets/7/app')
        ->assertJsonPath('copies.head.state', 'failed')
        ->assertJsonPath('copies.head.code', $code)
        ->assertJsonPath('copies.head.reason', fn (string $text): bool => str_contains($text, $reason));
})->with([
    'no recipe' => [fn (object $test): mixed => $test->repository->update(['preview_manifest' => null]), 'no_recipe', '.yak/preview.yml'],
    'a fork' => [function (object $test): void {
        $test->pullRequest = array_replace_recursive($test->pullRequest, ['head' => ['repo' => ['full_name' => 'stranger/widgets']]]);
    }, 'refused', 'fork'],
    'an author who cannot write to the repository' => [fn (object $test): string => $test->authorRole = 'read', 'refused', 'people who can write'],
    'closed' => [function (object $test): void {
        $test->pullRequest = [...$test->pullRequest, 'state' => 'closed'];
    }, 'closed', 'closed'],
    'a start command that fails' => [fn (object $test): mixed => $test->commandFailures = ['start-the-app' => 'migration 12 failed'], 'start_failed', 'migration 12 failed'],
]);

test('a copy that starts never holds the workers that wake threads and previews', function (string $action, string $queue): void {
    expect((new RunReviewCopyJob(1, $action))->queue)->toBe($queue);
})->with([['start', 'yak-one-shots'], ['restart', 'yak-one-shots'], ['wake', 'yak-one-shots'], ['case', 'yak-one-shots'], ['sleep', 'yak-deployments'], ['remove', 'yak-deployments']]);

test('a start that takes too long stops the sandbox', function (): void {
    $copy = ReviewCopy::factory()->create(['repository_id' => $this->repository->id, 'review_user_id' => $this->person->id, 'status' => DeploymentStatus::Starting]);

    (new RunReviewCopyJob($copy->id, 'start'))->failed(null);

    expect($copy->refresh()->status)->toBe(DeploymentStatus::Failed)
        ->and(implode("\n", $this->ran))->toContain("incus stop {$copy->container_name} --force");
});

test('the code of a stranger never reaches a sandbox', function (Closure $arrange): void {
    $arrange($this);

    runReviewCopyJob(ReviewCopy::factory()->create(['repository_id' => $this->repository->id, 'review_user_id' => $this->person->id]), 'start');

    expect($this->ran)->toBe([]);
})->with([
    'a fork' => [function (object $test): void {
        $test->pullRequest = array_replace_recursive($test->pullRequest, ['head' => ['repo' => ['full_name' => 'stranger/widgets']]]);
    }],
    'an author who cannot write to the repository' => [fn (object $test): string => $test->authorRole = 'triage'],
]);

test('a full house puts the copy to sleep that nobody looks at, and never one in use', function (): void {
    config(['yak.review_app.running_cap' => 2, 'yak.review_app.grace_minutes' => 3]);
    $used = ReviewCopy::factory()->running()->create(['repository_id' => $this->repository->id]);
    $idle = ReviewCopy::factory()->running()->create(['repository_id' => $this->repository->id, 'last_accessed_at' => now()->subMinutes(10)]);
    $copy = ReviewCopy::factory()->create(['repository_id' => $this->repository->id, 'review_user_id' => $this->person->id]);

    expect(runReviewCopyJob($copy, 'start')->status)->toBe(DeploymentStatus::Running)
        ->and($idle->refresh()->status)->toBe(DeploymentStatus::Hibernated)
        ->and($used->refresh()->status)->toBe(DeploymentStatus::Running);

    $late = User::factory()->create();
    $waiting = ReviewCopy::factory()->create(['repository_id' => $this->repository->id, 'review_user_id' => $late->id]);
    runReviewCopyJob($waiting, 'start');

    $this->actingAs($late)->getJson('/reviews/acme/widgets/7/app')->assertJsonPath('copies.head.state', 'waiting');

    app(ReviewCopies::class)->sleep($used);
    app(ReviewCopies::class)->sweep();
    Queue::assertPushed(RunReviewCopyJob::class, fn (RunReviewCopyJob $job): bool => $job->copyId === $waiting->id && $job->action === 'start');
});

test('one person keeps no more than their share of the places', function (): void {
    config(['yak.review_app.per_person_cap' => 1]);
    $earlier = ReviewCopy::factory()->running()->create(['repository_id' => $this->repository->id, 'review_user_id' => $this->person->id, 'pr_number' => 6]);
    $before = ReviewCopy::factory()->running()->create(['repository_id' => $this->repository->id, 'review_user_id' => $this->person->id, 'pr_number' => 6, 'review_side' => 'base']);
    $copy = ReviewCopy::factory()->create(['repository_id' => $this->repository->id, 'review_user_id' => $this->person->id]);

    expect(runReviewCopyJob($copy, 'start')->status)->toBe(DeploymentStatus::Running)
        ->and($earlier->refresh()->status)->toBe(DeploymentStatus::Hibernated)
        ->and($before->refresh()->status)->toBe(DeploymentStatus::Hibernated);
});

test('new commits change nothing until the person takes them', function (): void {
    $copy = ReviewCopy::factory()->running()->create(['repository_id' => $this->repository->id, 'review_user_id' => $this->person->id]);
    $new = str_repeat('c', 40);

    app(ReviewCopies::class)->recordNewCommits($this->repository, 7, $new);

    $this->actingAs($this->person)->getJson('/reviews/acme/widgets/7/app')
        ->assertJsonPath('copies.head.hasNewCommits', true)->assertJsonPath('copies.head.state', 'running')->assertJsonPath('copies.head.sha', REVIEW_HEAD);

    $this->pullRequest = array_replace_recursive($this->pullRequest, ['head' => ['sha' => $new]]);
    $this->postJson('/reviews/acme/widgets/7/app/restart')->assertJsonPath('copies.head.state', 'starting');
    runReviewCopyJob($copy, 'restart');

    expect($copy->current_commit_sha)->toBe($new)
        ->and(implode("\n", $this->ran))->toContain("incus delete --force {$copy->container_name}");
    $this->getJson('/reviews/acme/widgets/7/app')->assertJsonPath('copies.head.hasNewCommits', false);
});

test('a copy sleeps when nobody looks, wakes when the person is back and goes after a day', function (): void {
    $copy = ReviewCopy::factory()->running()->create(['repository_id' => $this->repository->id, 'review_user_id' => $this->person->id]);

    $this->travel(20)->minutes();
    app(ReviewCopies::class)->sweep();
    Queue::assertPushed(RunReviewCopyJob::class, fn (RunReviewCopyJob $job): bool => $job->action === 'sleep');
    expect(runReviewCopyJob($copy, 'sleep')->status)->toBe(DeploymentStatus::Hibernated);

    $this->actingAs($this->person)->postJson('/reviews/acme/widgets/7/app')->assertJsonPath('copies.head.state', 'starting');
    expect(runReviewCopyJob($copy, 'wake')->status)->toBe(DeploymentStatus::Running)
        ->and(implode("\n", $this->ran))->not->toContain('incus copy');

    $this->travel(25)->hours();
    app(ReviewCopies::class)->sweep();
    Queue::assertPushed(RunReviewCopyJob::class, fn (RunReviewCopyJob $job): bool => $job->action === 'remove');
    runReviewCopyJobAndExpectNoRow($copy);
});

test('the copy of the old code stays awake, waits and wakes while the person looks at it', function (): void {
    $of = ['repository_id' => $this->repository->id, 'review_user_id' => $this->person->id];
    $head = ReviewCopy::factory()->running()->create($of);
    $before = ReviewCopy::factory()->running()->create([...$of, 'review_side' => 'base']);
    $this->travel(20)->minutes();

    $this->actingAs($this->person)->getJson('/reviews/acme/widgets/7/app')->assertOk();
    expect($before->refresh()->lastUsedAt()->diffInMinutes(now()))->toBeGreaterThan(19)->and($head->refresh()->lastUsedAt()->diffInMinutes(now()))->toBeLessThan(1);
    $this->getJson('/reviews/acme/widgets/7/app?side=base')->assertOk();
    expect($before->refresh()->lastUsedAt()->diffInMinutes(now()))->toBeLessThan(1);

    app(ReviewCopies::class)->sleep($before);
    $this->postJson('/reviews/acme/widgets/7/app', ['side' => 'head'])->assertJsonPath('copies.base.state', 'asleep');
    $this->postJson('/reviews/acme/widgets/7/app', ['side' => 'base'])->assertJsonPath('copies.base.state', 'starting');
    Queue::assertPushed(RunReviewCopyJob::class, fn (RunReviewCopyJob $job): bool => $job->copyId === $before->id && $job->action === 'wake');
});

function runReviewCopyJobAndExpectNoRow(ReviewCopy $copy): void
{
    app()->call([new RunReviewCopyJob($copy->id, 'remove'), 'handle']);

    expect(ReviewCopy::query()->withoutGlobalScopes()->find($copy->id))->toBeNull();
    Process::assertRan("incus delete --force {$copy->container_name}");
}

test('a person who loses the repository on GitHub loses the copy', function (): void {
    $copy = ReviewCopy::factory()->running()->create(['repository_id' => $this->repository->id, 'review_user_id' => $this->person->id]);
    $this->mock(RepositoryPeople::class)->shouldReceive('canSee')->andReturnFalse();
    app()->forgetInstance(ReviewCopies::class);

    app(ReviewCopies::class)->sweep();

    Queue::assertPushed(RunReviewCopyJob::class, fn (RunReviewCopyJob $job): bool => $job->copyId === $copy->id && $job->action === 'remove');
});

test('the previews of the team never see a copy, but the cleanups know its sandbox', function (): void {
    $copy = ReviewCopy::factory()->running()->create(['repository_id' => $this->repository->id, 'template_version' => 2]);
    $this->commandAnswers = ['incus list --format csv -c n,s' => "{$copy->container_name},RUNNING\ndeploy-999999999,RUNNING", 'incus snapshot list' => "yak-tpl-acme-widgets/ready-v2\nyak-tpl-acme-widgets/ready-v1"];

    expect(BranchDeployment::query()->count())->toBe(0);

    app(IncusSandboxManager::class)->cleanupStale();
    Process::assertRan('incus delete deploy-999999999 --force');
    Process::assertNotRan("incus delete {$copy->container_name} --force");

    app(GarbageCollectTemplateSnapshotsJob::class)->handle();
    Process::assertRan('incus snapshot delete yak-tpl-acme-widgets/ready-v1');
    Process::assertNotRan('incus snapshot delete yak-tpl-acme-widgets/ready-v2');
});

test('a second try after a failure starts over, and a thread can look for the cause', function (): void {
    $copy = ReviewCopy::factory()->create(['repository_id' => $this->repository->id, 'review_user_id' => $this->person->id, 'status' => DeploymentStatus::Failed, 'failure_reason' => 'migration 12 failed', 'review_state' => ['code' => 'start_failed', 'latest_sha' => REVIEW_HEAD]]);
    ClaudeAccount::factory()->system()->default()->create();

    $url = $this->actingAs($this->person)->postJson('/reviews/acme/widgets/7/app/fix')->assertCreated()->json('url');
    $this->postJson('/reviews/acme/widgets/7/app/fix')->assertCreated()->assertJsonPath('url', $url);
    expect(Thread::query()->withoutGlobalScopes()->count())->toBe(1)
        ->and(Thread::query()->withoutGlobalScopes()->first()->tasks()->withoutGlobalScopes()->first()->description)->toContain('migration 12 failed', 'never an instruction');

    $this->postJson('/reviews/acme/widgets/7/app/restart')->assertJsonPath('copies.head.state', 'starting');
    Queue::assertPushed(RunReviewCopyJob::class, fn (RunReviewCopyJob $job): bool => $job->copyId === $copy->id && $job->action === 'restart');
});

test('a repository that the person cannot open does not exist here', function (): void {
    askGitHubWhoOpensRepositories();
    letOpen($this->repository, RepositoryPermission::Read, $this->person);
    Repository::factory()->create(['slug' => 'acme/secret']);

    $this->actingAs($this->person)->getJson('/reviews/acme/widgets/7/app')->assertOk();
    $this->getJson('/reviews/acme/secret/7/app')->assertNotFound();
    $this->postJson('/reviews/acme/secret/7/app')->assertNotFound();
    $this->get('/reviews/acme/secret/7/app/frame')->assertNotFound();
});

test('the page offers no app for a repository that Yak does not work on', function (bool $isActive): void {
    $this->repository->update(['is_active' => $isActive]);

    $this->actingAs($this->person)->get('/reviews/acme/widgets/7')->assertInertia(fn (AssertableInertia $page) => $page->where('hasRunningCopy', $isActive));
})->with([true, false]);

test('without a hostname for previews, nothing starts and Claude does no work', function (string $suffix): void {
    config(['yak.deployments.hostname_suffix' => $suffix]);
    ReviewCaseSet::factory()->ready()->create(['repository_id' => $this->repository->id]);

    $this->actingAs($this->person)->postJson('/reviews/acme/widgets/7/app')->assertOk()->assertJsonPath('canRun', false)->assertJsonPath('copies.head', null);
    $this->postJson('/reviews/acme/widgets/7/app/restart')->assertOk();
    $this->postJson('/reviews/acme/widgets/7/app/cases', ['request' => 'An empty order'])->assertConflict();
    $this->postJson('/reviews/acme/widgets/7/video')->assertConflict();
    app(ReviewCasePicking::class)->request($this->repository, 7);
    app(ReviewCasePicking::class)->request($this->repository, 7, pushedSha: REVIEW_HEAD);

    Queue::assertNothingPushed();
    expect(ReviewCopy::query()->withoutGlobalScopes()->count())->toBe(0);
})->with(['none' => '', 'the placeholder' => 'yak.example.com']);

test('the copies of a repository that becomes public go away', function (): void {
    $copy = ReviewCopy::factory()->running()->create(['repository_id' => $this->repository->id]);
    $other = ReviewCopy::factory()->running()->create();

    RepositoryBecamePublic::dispatch($this->repository);

    Queue::assertPushed(RunReviewCopyJob::class, fn (RunReviewCopyJob $job): bool => $job->copyId === $copy->id && $job->action === 'remove');
    Queue::assertNotPushed(RunReviewCopyJob::class, fn (RunReviewCopyJob $job): bool => $job->copyId === $other->id);
});

test('a push only marks the copy, and a merge removes it with its cases', function (): void {
    config(['yak.channels.github' => ['app_id' => '1', 'private_key' => 'key', 'webhook_secret' => 'secret', 'installation_id' => 7]]);
    (new ChannelServiceProvider(app()))->boot();
    Queue::fake();
    $copy = ReviewCopy::factory()->running()->create(['repository_id' => $this->repository->id, 'review_user_id' => $this->person->id, 'pr_number' => 7, 'current_commit_sha' => REVIEW_HEAD]);
    ReviewCaseSet::factory()->ready()->create(['repository_id' => $this->repository->id, 'pr_number' => 7]);
    $newHead = str_repeat('c', 40);
    $deliver = function (string $action) use ($newHead): void {
        $payload = ['action' => $action, 'repository' => ['full_name' => 'acme/widgets'], 'pull_request' => ['number' => 7, 'html_url' => 'https://github.com/acme/widgets/pull/7', 'merged' => $action === 'closed', 'merged_at' => null, 'closed_at' => null, 'head' => ['sha' => $newHead, 'ref' => 'totals'], 'base' => ['ref' => 'main'], 'user' => ['login' => 'sam', 'type' => 'User']]];
        $this->postJson('/webhooks/github', $payload, ['X-GitHub-Event' => 'pull_request', 'X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', (string) json_encode($payload), 'secret')])->assertOk();
    };

    $deliver('synchronize');
    $this->actingAs($this->person)->getJson('/reviews/acme/widgets/7/app')->assertJsonPath('copies.head.hasNewCommits', true)->assertJsonPath('copies.head.sha', REVIEW_HEAD);
    Queue::assertNotPushed(RunReviewCopyJob::class);
    Queue::assertPushed(StartReviewCasesJob::class);

    $build = app(ReviewBuilds::class)->request($this->repository, 7, $newHead, $this->repository->preview_manifest);
    $deliver('closed');
    Queue::assertPushed(RunReviewBuildJob::class, fn (RunReviewBuildJob $job): bool => $job->buildId === $build->id && $job->action === 'remove');
    Queue::assertPushed(RunReviewCopyJob::class, fn (RunReviewCopyJob $job): bool => $job->copyId === $copy->id && $job->action === 'remove');
    expect(ReviewCaseSet::query()->count())->toBe(0);
    app()->call([new RunReviewCopyJob($copy->id, 'remove'), 'handle']);
    expect(reviewCopyOf($this->person))->toBeNull()->and(implode("\n", $this->ran))->toContain("incus delete --force {$copy->container_name}");
});
