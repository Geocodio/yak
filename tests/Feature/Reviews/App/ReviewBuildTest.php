<?php

use App\Channels\GitHub\AppService;
use App\Contracts\AgentRunner;
use App\DataTransferObjects\AgentRunResult;
use App\Enums\DeploymentStatus;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Events\RepositoryBecamePublic;
use App\Jobs\Deployments\DestroyDeploymentJob;
use App\Jobs\Reviews\PickReviewCasesJob;
use App\Jobs\Reviews\RequestReviewBuildJob;
use App\Jobs\Reviews\RunReviewBuildJob;
use App\Jobs\Reviews\RunReviewCopyJob;
use App\Models\BranchDeployment;
use App\Models\Dataset;
use App\Models\DatasetClone;
use App\Models\DatasetVersion;
use App\Models\RepositoryConfigFile;
use App\Models\ReviewBuild;
use App\Models\ReviewCopy;
use App\Models\User;
use App\Models\YakTask;
use App\Providers\ChannelServiceProvider;
use App\Services\Reviews\App\ReviewBuilds;
use App\Services\Reviews\App\ReviewCasePicking;
use App\Services\Reviews\App\ReviewCopies;
use App\Services\Reviews\App\ReviewCopyOutput;
use App\Services\Reviews\App\ReviewStartLimit;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeAgentRunner;

require_once __DIR__ . '/../../../Support/ReviewCopyHelpers.php';

beforeEach(function (): void {
    reviewWorld($this);
    Queue::fake();
    $this->commandFailures = ['test -f' => '', 'test -e' => ''];
    $this->recipe = ['port' => 8000, 'health_probe_path' => '/up', 'cold_start' => 'docker compose up -d', 'checkout_refresh' => 'make build'];
    $this->repository->update(['preview_manifest' => $this->recipe]);
    $this->builds = app(ReviewBuilds::class);
});

function reviewCopyFor(object $test, ?User $person = null, string $side = 'head'): ReviewCopy
{
    return ReviewCopy::factory()->create(['repository_id' => $test->repository->id, 'review_user_id' => ($person ?? $test->person)->id, 'template_version' => 4, 'review_side' => $side]);
}

function requestReviewBuild(object $test, ?int $number = 7, string $commit = REVIEW_HEAD): ReviewBuild
{
    return app(ReviewBuilds::class)->request($test->repository, $number, $commit, $test->recipe);
}

/** How often a command ran that has this text. */
function timesRan(object $test, string $part): int
{
    return count(array_filter($test->ran, fn (string $command): bool => str_contains($command, $part)));
}

function isReviewed(object $test): void
{
    YakTask::factory()->create(['repo' => 'acme/widgets', 'mode' => TaskMode::ReviewCases, 'status' => TaskStatus::Success]);
}

test('a commit is built once: for a teammate, for clean data and for the base branch of another look', function (): void {
    $copy = runReviewCopyJob(reviewCopyFor($this), 'start');
    $build = ReviewBuild::query()->withoutGlobalScopes()->where('review_side', 'build')->sole();

    expect($copy->status)->toBe(DeploymentStatus::Running)
        ->and($copy->current_commit_sha)->toBe(REVIEW_HEAD)
        ->and($build->status)->toBe(DeploymentStatus::Hibernated)
        ->and(implode("\n", $this->ran))->toContain("incus copy yak-tpl-acme-widgets/ready-v4 {$build->container_name}")
        ->toContain("incus stop {$build->container_name}")
        ->toContain("incus copy {$build->container_name} {$copy->container_name}");

    $teammate = runReviewCopyJob(reviewCopyFor($this, User::factory()->create()), 'start');
    app(ReviewCopies::class)->restart($copy, keepsCommit: true);
    $restarted = runReviewCopyJob($copy, 'restart');

    expect($teammate->status)->toBe(DeploymentStatus::Running)
        ->and($restarted->status)->toBe(DeploymentStatus::Running)
        ->and(timesRan($this, 'make build'))->toBe(1)
        // The containers of the app start in each sandbox.
        ->and(timesRan($this, 'docker compose up -d'))->toBe(4);
});

test('a second person joins a build that runs, sees its output, and holds no place meanwhile', function (): void {
    $build = requestReviewBuild($this);
    app(ReviewCopies::class)->move($build, DeploymentStatus::Starting);
    $log = $build->logs()->create(['level' => 'info', 'phase' => 'refresh', 'message' => '$ make build']);
    $log->chunks()->create(['chunk' => "layer 1\n", 'created_at' => now()]);
    $copy = reviewCopyFor($this);

    app()->call([new RunReviewCopyJob($copy->id, 'start'), 'handle']);

    expect($copy->refresh()->status)->toBe(DeploymentStatus::Pending)
        ->and(ReviewBuild::query()->withoutGlobalScopes()->where('review_side', 'build')->count())->toBe(1);
    $this->actingAs($this->person)->getJson('/reviews/acme/widgets/7/app')
        ->assertJsonPath('copies.head.state', 'starting')
        ->assertJsonPath('copies.head.step', 'build')
        ->assertJsonPath('copies.head.steps.*.key', ['copy', 'docker', 'branch', 'build', 'probe', 'save', 'open', 'data']);
    $this->getJson('/reviews/acme/widgets/7/app/output')->assertJsonPath('lines.1.text', 'layer 1');

    app(ReviewCopies::class)->move($build, DeploymentStatus::Hibernated);
    $this->builds->finished($build);

    Queue::assertPushed(RunReviewCopyJob::class, fn (RunReviewCopyJob $job): bool => $job->copyId === $copy->id && $job->action === 'start');
});

test('a copy whose build is ready shows no build steps, and a finished step has its time', function (): void {
    $copy = runReviewCopyJob(reviewCopyFor($this), 'start');
    $teammate = runReviewCopyJob(reviewCopyFor($this, User::factory()->create()), 'start');
    $build = ReviewBuild::query()->withoutGlobalScopes()->find($copy->review_state['build']);
    $build->logs()->where('phase', 'refresh')->sole()->update(['metadata' => ['exit_code' => 0, 'duration_ms' => 92400]]);

    expect(array_column(ReviewCopyOutput::progress($teammate)['steps'], 'label'))->toBe(['Copy the built app', 'Start Docker', 'Wait for the app to answer', 'Set up the case'])
        ->and(collect(ReviewCopyOutput::progress($copy)['steps'])->firstWhere('key', 'build')['seconds'])->toBe(92.4);
});

test('a finished step that runs no command in the sandbox has its time too', function (): void {
    foreach (['incus copy' => 40, 'incus stop' => 20] as $command => $seconds) {
        $this->commandAnswers[$command] = function () use ($seconds) {
            $this->travel($seconds)->seconds();

            return Process::result('');
        };
    }

    $this->freezeSecond();
    $copy = runReviewCopyJob(reviewCopyFor($this), 'start');
    $build = ReviewBuild::query()->withoutGlobalScopes()->find($copy->review_state['build']);

    expect(array_column(ReviewCopyOutput::progress($build)['steps'], 'seconds', 'key'))->toMatchArray(['copy' => 40.0, 'save' => 20.0])
        ->and(array_column(ReviewCopyOutput::progress($copy)['steps'], 'seconds', 'key'))->toMatchArray(['copy' => 40.0, 'save' => 20.0, 'open' => 40.0, 'data' => null]);
});

test('no shell opens in a copy of a built app before the sandbox started, and the variables of the operator count as present again', function (): void {
    $copy = runReviewCopyJob(reviewCopyFor($this), 'start');
    $copy->putState(['variables_out' => true]);
    app(ReviewCopies::class)->restart($copy);
    $during = null;
    $this->commandAnswers['docker compose up -d'] = function () use (&$during, $copy) {
        $during = $copy->fresh()->isSandboxUp();

        return Process::result('');
    };

    runReviewCopyJob($copy, 'restart');

    expect($during)->toBeFalse()
        ->and($copy->isSandboxUp())->toBeTrue()
        ->and($copy->review_state['variables_out'] ?? null)->toBeNull();
});

test('a build that fails tells every copy that waited why, and a new try builds again', function (): void {
    $this->commandFailures += ['make build' => 'no space left'];
    $copy = runReviewCopyJob(reviewCopyFor($this), 'start');
    $failed = ReviewBuild::query()->withoutGlobalScopes()->find($copy->review_state['build']);

    expect($copy->status)->toBe(DeploymentStatus::Failed)
        ->and($copy->failure_reason)->toContain('no space left')
        ->and(ReviewCopyOutput::progress($copy)['step'])->toBe('build')
        ->and(array_column(ReviewCopyOutput::read($copy)['lines'], 'text'))->toContain('no space left')
        ->and(implode("\n", $this->ran))->toContain("incus stop {$failed->container_name}")
        ->toContain("incus copy {$failed->container_name} {$copy->container_name}")
        ->not->toContain("incus start {$copy->container_name}");

    // The person looks for the cause in a terminal.
    runReviewCopyJob($copy, 'shell');
    expect($copy->runsForShell())->toBeTrue()
        ->and(implode("\n", $this->ran))->toContain("incus start {$copy->container_name}");

    unset($this->commandFailures['make build']);
    app(ReviewCopies::class)->restart($copy);

    expect(runReviewCopyJob($copy, 'restart')->status)->toBe(DeploymentStatus::Running)
        ->and($failed->fresh()->status)->toBe(DeploymentStatus::Destroying);
});

test('a build starts from the newest nightly build that the branch contains', function (array $behind, ?int $expected): void {
    $nightly = array_map(function (string $letter): ReviewBuild {
        return runReviewBuild(requestReviewBuild($this, number: null, commit: str_repeat($letter, 40)));
    }, ['c', 'd']);
    app(AppService::class)->shouldReceive('commitsBehind')->andReturnUsing(fn (int $installation, string $slug, string $base): int => $behind[$base[0]] ?? throw new RuntimeException('GitHub is down.'));

    $build = requestReviewBuild($this);
    $start = $this->builds->startingPointOf($build);
    runReviewBuild($build);

    expect($start?->id)->toBe($expected === null ? null : $nightly[$expected]->id)
        ->and(implode("\n", $this->ran))->toContain('incus copy ' . ($start->container_name ?? 'yak-tpl-acme-widgets/ready-v4') . " {$build->container_name}");
})->with([
    'the branch has both' => [['c' => 0, 'd' => 0], 1],
    'the branch is older than the last night' => [['c' => 0, 'd' => 3], 0],
    'the branch is older than both' => [['c' => 2, 'd' => 5], null],
    'GitHub does not answer' => [[], null],
]);

test('a night after one that failed starts from the template', function (): void {
    runReviewBuild(requestReviewBuild($this, number: null, commit: str_repeat('c', 40)));
    $this->commandFailures += ['make build' => 'no space left'];
    runReviewBuild(requestReviewBuild($this, number: null, commit: str_repeat('d', 40)));

    expect($this->builds->startingPointOf(requestReviewBuild($this, number: null, commit: str_repeat('e', 40))))->toBeNull();
});

test('a build counts only for its template and its commands, and never for another pull request', function (Closure $arrange, bool $isFound): void {
    runReviewBuild(requestReviewBuild($this));
    [$number, $recipe] = $arrange($this);

    expect($this->builds->find($this->repository, $number, REVIEW_HEAD, $recipe) !== null)->toBe($isFound);
})->with([
    'the same' => [fn (object $test): array => [7, $test->recipe], true],
    'another path to check' => [fn (object $test): array => [7, [...$test->recipe, 'health_probe_path' => '/login']], true],
    'another build command' => [fn (object $test): array => [7, [...$test->recipe, 'checkout_refresh' => 'make all']], false],
    'another pull request' => [fn (object $test): array => [8, $test->recipe], false],
    'a new template' => [function (object $test): array {
        $test->repository->update(['current_template_version' => 5]);

        return [7, $test->recipe];
    }, false],
]);

test('a build that waited in the line while setup made a new template starts from the new one', function (): void {
    $build = requestReviewBuild($this);
    $this->repository->update(['current_template_version' => 5, 'sandbox_snapshot' => 'yak-tpl-widgets/ready-v5']);

    expect(runReviewBuild($build)->template_version)->toBe(5)
        ->and(implode("\n", $this->ran))->toContain("incus copy yak-tpl-acme-widgets/ready-v5 {$build->container_name}")
        ->and($this->builds->find($this->repository, 7, REVIEW_HEAD, $this->recipe)?->id)->toBe($build->id);
});

test('a repository whose recipe builds nothing starts its copies from the template', function (): void {
    $this->repository->update(['preview_manifest' => [...$this->recipe, 'checkout_refresh' => '']]);

    expect(runReviewCopyJob(reviewCopyFor($this), 'start')->status)->toBe(DeploymentStatus::Running)
        ->and(ReviewBuild::query()->withoutGlobalScopes()->where('review_side', 'build')->exists())->toBeFalse();
});

test('a repository that builds with its own script gets a saved build too', function (): void {
    $this->repository->update(['preview_manifest' => [...$this->recipe, 'checkout_refresh' => '']]);
    RepositoryConfigFile::create(['repository_id' => $this->repository->id, 'name' => 'preview.sh', 'content' => 'make', 'data' => ['data' => 'make']]);

    expect(runReviewCopyJob(reviewCopyFor($this), 'start')->status)->toBe(DeploymentStatus::Running)
        ->and(ReviewBuild::query()->withoutGlobalScopes()->where('review_side', 'build')->sole()->status)->toBe(DeploymentStatus::Hibernated);
});

test('a pull request is built before somebody opens it, and after the last of its commits', function (string $action, bool $isDraft, bool $isInUse, ?int $minutes): void {
    config(['yak.channels.github' => ['app_id' => '1', 'private_key' => 'key', 'webhook_secret' => 'secret', 'installation_id' => 7]]);
    (new ChannelServiceProvider(app()))->boot();

    if ($isInUse) {
        isReviewed($this);
    }

    $payload = ['action' => $action, 'repository' => ['full_name' => 'acme/widgets'], 'pull_request' => ['number' => 7, 'draft' => $isDraft, 'html_url' => 'https://github.com/acme/widgets/pull/7', 'head' => ['sha' => REVIEW_HEAD, 'ref' => 'totals'], 'base' => ['ref' => 'main'], 'user' => ['login' => 'sam', 'type' => 'User']]];
    $this->postJson('/webhooks/github', $payload, ['X-GitHub-Event' => 'pull_request', 'X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', (string) json_encode($payload), 'secret')])->assertOk();

    $jobs = Queue::pushed(RequestReviewBuildJob::class);
    expect($jobs)->toHaveCount($minutes === null ? 0 : 1);

    if ($minutes !== null) {
        expect($jobs[0]->headSha)->toBe(REVIEW_HEAD)
            ->and($jobs[0]->delay === null ? 0 : (int) now()->diffInMinutes($jobs[0]->delay))->toBe($minutes);
    }
})->with([
    'opened' => ['opened', false, true, 0],
    'ready for review' => ['ready_for_review', false, true, 0],
    'new commits' => ['synchronize', false, true, 5],
    'a draft' => ['opened', true, true, null],
    'a repository that nobody reviews in Yak' => ['opened', false, false, null],
]);

test('the request asks GitHub for the commit, and leaves out one that is not the head or may not run', function (Closure $arrange, bool $isBuilt): void {
    $arrange($this);

    app()->call([new RequestReviewBuildJob($this->repository->id, 7, REVIEW_HEAD), 'handle']);

    Queue::assertPushed(RunReviewBuildJob::class, $isBuilt ? 1 : 0);
})->with([
    'the head' => [fn (object $test): mixed => null, true],
    'an earlier push' => [fn (object $test): string => $test->pullRequest['head']['sha'] = str_repeat('f', 40), false],
    'an author who cannot write to the repository' => [fn (object $test): string => $test->authorRole = 'read', false],
    'a recipe that builds nothing' => [fn (object $test): mixed => $test->repository->update(['preview_manifest' => ['port' => 8000, 'health_probe_path' => '/up']]), false],
]);

test('a build that waited in the line runs no code when the pull request may not run any more', function (Closure $change, string $code): void {
    $build = requestReviewBuild($this);
    $change($this);

    expect(runReviewBuild($build)->status)->toBe(DeploymentStatus::Failed)
        ->and($build->fresh()->review_state['code'])->toBe($code)
        ->and(timesRan($this, 'incus copy'))->toBe(0);
})->with([
    'the author lost write access' => [fn (object $test): string => $test->authorRole = 'read', 'refused'],
    'the pull request closed' => [fn (object $test): string => $test->pullRequest['state'] = 'closed', 'closed'],
]);

test('each night builds the default branch of the repositories that are reviewed in Yak', function (): void {
    $this->builds->requestNightly();
    Queue::assertNothingPushed();

    isReviewed($this);
    $this->builds->requestNightly();
    Queue::assertPushed(RequestReviewBuildJob::class, fn (RequestReviewBuildJob $job): bool => $job->repositoryId === $this->repository->id && $job->number === null);

    app(AppService::class)->shouldReceive('getBranchHeadShaOrFail')->andReturn(str_repeat('c', 40));
    app()->call([new RequestReviewBuildJob($this->repository->id), 'handle']);

    expect(ReviewBuild::query()->withoutGlobalScopes()->where('review_side', 'build')->sole())
        ->pr_number->toBeNull()
        ->current_commit_sha->toBe(str_repeat('c', 40));
});

test('builds that somebody waits for go first, and a full disk stops only the others', function (int $running, bool $isFull, bool $isWanted, bool $starts): void {
    foreach (range(1, $running) as $number) {
        app(ReviewCopies::class)->move(requestReviewBuild($this, number: 10 + $number), DeploymentStatus::Starting);
    }

    Cache::put('yak:sandbox-pool:main', ['usedBytes' => $isFull ? 86 : 50, 'totalBytes' => 100]);
    $build = requestReviewBuild($this);

    if ($isWanted) {
        app()->call([new RunReviewCopyJob(reviewCopyFor($this)->id, 'start'), 'handle']);
    }

    expect($this->builds->takePlace($build))->toBe($starts);
})->with([
    'ahead, with room' => [1, false, false, true],
    'ahead, two run' => [2, false, false, false],
    'wanted, two run' => [2, false, true, true],
    'wanted, three run' => [3, false, true, false],
    'ahead, the disk is almost full' => [1, true, false, false],
    'wanted, the disk is almost full' => [1, true, true, true],
]);

test('on a full disk the case picker waits only for a build that can start', function (?DeploymentStatus $status, bool $isWanted, bool $waits): void {
    Cache::put('yak:sandbox-pool:main', ['usedBytes' => 86, 'totalBytes' => 100]);

    if ($status !== null) {
        $build = requestReviewBuild($this);
        app(ReviewCopies::class)->move($build, $status);

        if ($isWanted) {
            reviewCopyFor($this)->putState(['code' => 'building', 'build' => $build->id]);
        }
    }

    expect($this->builds->isWorthWaiting($this->repository, 7, REVIEW_HEAD, $this->recipe))->toBe($waits);
})->with([
    'no build yet' => [null, false, false],
    'in the line, asked for ahead' => [DeploymentStatus::Pending, false, false],
    'in the line, a reviewer waits' => [DeploymentStatus::Pending, true, true],
    'it runs' => [DeploymentStatus::Starting, false, true],
]);

test('a new commit replaces the earlier build, except one that a person still looks at', function (bool $isUsed, DeploymentStatus $expected): void {
    $first = runReviewBuild(requestReviewBuild($this));
    $before = runReviewBuild($this->builds->request($this->repository, 7, REVIEW_BASE, $this->recipe, 'base'));

    if ($isUsed) {
        ReviewCopy::factory()->running()->create(['repository_id' => $this->repository->id]);
    }

    $this->pullRequest['head']['sha'] = str_repeat('f', 40);
    runReviewBuild(requestReviewBuild($this, commit: str_repeat('f', 40)));

    expect($first->fresh()->status)->toBe($expected)
        ->and($before->fresh()->status)->toBe(DeploymentStatus::Hibernated);
})->with([[false, DeploymentStatus::Destroying], [true, DeploymentStatus::Hibernated]]);

test('an earlier commit that is built again replaces nothing of the newest one', function (bool $isReady): void {
    $newest = requestReviewBuild($this);

    if ($isReady) {
        runReviewBuild($newest);
    }

    $base = runReviewBuild($this->builds->request($this->repository, 7, REVIEW_BASE, $this->recipe, 'base'));
    $again = runReviewBuild(requestReviewBuild($this, commit: str_repeat('e', 40)));

    expect($again->status)->toBe(DeploymentStatus::Hibernated)
        ->and($newest->fresh()->status)->toBe($isReady ? DeploymentStatus::Hibernated : DeploymentStatus::Pending)
        ->and($base->fresh()->status)->toBe(DeploymentStatus::Hibernated);
})->with(['the newest is ready' => true, 'the newest waits in the line' => false]);

test('a copy starts at the commit it waited for, also when a newer one is pushed and built meanwhile', function (bool $waitsForPlace): void {
    $copy = reviewCopyFor($this);
    app()->call([new RunReviewCopyJob($copy->id, 'start'), 'handle']);
    $build = runReviewBuild(ReviewBuild::query()->withoutGlobalScopes()->findOrFail($copy->refresh()->review_state['build']));

    if ($waitsForPlace) {
        $others = ReviewCopy::factory()->count(ReviewStartLimit::STARTS_AT_ONCE)->create(['status' => DeploymentStatus::Starting, 'repository_id' => $this->repository->id]);
        app()->call([new RunReviewCopyJob($copy->id, 'start'), 'handle']);
        expect($copy->refresh()->review_state['code'])->toBe('waiting');
        $others->each->delete();
    }

    $this->pullRequest['head']['sha'] = str_repeat('f', 40);
    runReviewBuild(requestReviewBuild($this, commit: str_repeat('f', 40)));
    expect($build->fresh()->status)->toBe(DeploymentStatus::Hibernated);

    app()->call([new RunReviewCopyJob($copy->id, 'start'), 'handle']);

    expect($copy->refresh()->status)->toBe(DeploymentStatus::Running)
        ->and($copy->current_commit_sha)->toBe(REVIEW_HEAD)
        ->and($copy->review_state['latest_sha'])->toBe(str_repeat('f', 40))
        ->and(implode("\n", $this->ran))->toContain("incus copy {$build->container_name} {$copy->container_name}");
})->with(['the build was just ready' => false, 'it waited for a place too' => true]);

test('a copy shows why its build failed, also when a newer commit is built before it reads that', function (): void {
    $copy = reviewCopyFor($this);
    app()->call([new RunReviewCopyJob($copy->id, 'start'), 'handle']);
    $this->commandFailures['make build'] = 'no space left';
    $failed = runReviewBuild(ReviewBuild::query()->withoutGlobalScopes()->findOrFail($copy->refresh()->review_state['build']));

    unset($this->commandFailures['make build']);
    $this->pullRequest['head']['sha'] = str_repeat('f', 40);
    runReviewBuild(requestReviewBuild($this, commit: str_repeat('f', 40)));
    app()->call([new RunReviewCopyJob($copy->id, 'start'), 'handle']);

    expect($copy->refresh()->status)->toBe(DeploymentStatus::Failed)
        ->and($copy->failure_reason)->toContain('no space left')
        ->and($failed->fresh()->status)->toBe(DeploymentStatus::Failed);
});

test('an earlier build that still waits in the line goes when a newer commit is asked for or built, unless a reviewer waits for it', function (Closure $replace, bool $isWanted, DeploymentStatus $expected): void {
    $earlier = requestReviewBuild($this, commit: str_repeat('e', 40));
    $base = $this->builds->request($this->repository, 7, REVIEW_BASE, $this->recipe, 'base');

    if ($isWanted) {
        reviewCopyFor($this)->putState(['code' => 'building', 'build' => $earlier->id]);
    }

    $replace($this);

    expect($earlier->fresh()->status)->toBe($expected)
        ->and($this->builds->takePlace($earlier))->toBe($isWanted)
        ->and($base->fresh()->status)->toBe(DeploymentStatus::Pending);
})->with([
    'asked for' => [fn (): mixed => app()->call([new RequestReviewBuildJob(test()->repository->id, 7, REVIEW_HEAD), 'handle'])],
    'built' => [fn (object $test): mixed => runReviewBuild(requestReviewBuild($test))],
])->with([
    'nobody waits' => [false, DeploymentStatus::Destroying],
    'a reviewer waits' => [true, DeploymentStatus::Pending],
]);

test('seven nightly builds stay', function (): void {
    foreach (range(1, 8) as $night) {
        $build = requestReviewBuild($this, number: null, commit: str_repeat((string) $night, 40));
        app(ReviewCopies::class)->move($build, DeploymentStatus::Hibernated);
        $this->builds->finished($build);
    }

    expect(ReviewBuild::query()->withoutGlobalScopes()->where('review_side', 'build')->where('status', DeploymentStatus::Hibernated->value)->oldest('id')->pluck('current_commit_sha')->all())
        ->toBe(array_map(fn (int $night): string => str_repeat((string) $night, 40), range(2, 8)));
});

test('the sweep gives up old builds first and removes them after the clones had their time', function (Closure $arrange): void {
    $build = runReviewBuild(requestReviewBuild($this));
    $arrange($this);

    $this->builds->sweep();
    expect($build->fresh()->status)->toBe(DeploymentStatus::Destroying);
    Queue::assertNotPushed(RunReviewBuildJob::class, fn (RunReviewBuildJob $job): bool => $job->action === 'remove');

    $this->travel(16)->minutes();
    $this->builds->sweep();
    Queue::assertPushed(RunReviewBuildJob::class, fn (RunReviewBuildJob $job): bool => $job->action === 'remove' && $job->buildId === $build->id);

    expect(runReviewBuild($build, 'remove'))->toBeNull()
        ->and(implode("\n", $this->ran))->toContain("incus delete --force {$build->container_name}");
})->with([
    'a new template' => [fn (object $test): mixed => $test->repository->update(['current_template_version' => 5])],
    'two weeks old' => [fn (object $test): mixed => $test->travel(15)->days()],
    'the disk is almost full' => [function (object $test): void {
        $test->travel(61)->minutes();
        Cache::put('yak:sandbox-pool:main', ['usedBytes' => 86, 'totalBytes' => 100]);
    }],
]);

test('saved builds go before the watermark at which the sandboxes of threads go', function (): void {
    config(['yak.threads.pool_watermark_percent' => 70]);
    $build = runReviewBuild(requestReviewBuild($this));
    $this->travel(61)->minutes();

    Cache::put('yak:sandbox-pool:main', ['usedBytes' => 65, 'totalBytes' => 100]);
    $this->builds->sweep();
    expect($build->fresh()->status)->toBe(DeploymentStatus::Hibernated);

    Cache::put('yak:sandbox-pool:main', ['usedBytes' => 66, 'totalBytes' => 100]);
    $this->builds->sweep();
    expect($build->fresh()->status)->toBe(DeploymentStatus::Destroying);
});

test('on an almost full disk the oldest build goes first, and the next one only when the disk is still full', function (int $percentUsed, array $afterOne, array $afterRemoval): void {
    config(['yak.threads.pool_watermark_percent' => 80]);
    $builds = array_map(function (int $number): ReviewBuild {
        $this->travel(1)->minutes();

        return tap(requestReviewBuild($this, number: $number), fn (ReviewBuild $build) => app(ReviewCopies::class)->move($build, DeploymentStatus::Hibernated));
    }, [10, 11, 12]);
    $ready = fn (): array => array_values(array_filter(array_map(fn (ReviewBuild $build): ?int => $build->fresh()?->status === DeploymentStatus::Hibernated ? $build->pr_number : null, $builds)));
    $this->travel(61)->minutes();
    Cache::put('yak:sandbox-pool:main', ['usedBytes' => $percentUsed, 'totalBytes' => 100], now()->addDay());

    $this->builds->sweep();
    $this->builds->sweep();
    expect($ready())->toBe($afterOne);

    runReviewBuild($builds[0], 'remove');
    $this->builds->sweep();
    expect($ready())->toBe($afterRemoval);
})->with([
    'room' => [75, [10, 11, 12], [11, 12]],
    'almost full' => [77, [11, 12], [12]],
    'above the watermark' => [81, [], []],
]);

test('a lost build fails, and a copy whose wake-up was lost goes on', function (): void {
    $copy = reviewCopyFor($this);
    app()->call([new RunReviewCopyJob($copy->id, 'start'), 'handle']);
    $build = ReviewBuild::query()->withoutGlobalScopes()->find($copy->refresh()->review_state['build']);
    app(ReviewCopies::class)->move($build, DeploymentStatus::Starting);

    $this->travel(ReviewStartLimit::LOST_SECONDS + 1)->seconds();
    $this->builds->sweep();
    expect($build->fresh()->failure_reason)->toBe('The build was interrupted.')
        ->and(implode("\n", $this->ran))->toContain("incus delete --force {$build->container_name}");

    Queue::fake();
    app(ReviewCopies::class)->sweep();
    Queue::assertPushed(RunReviewCopyJob::class, fn (RunReviewCopyJob $job): bool => $job->copyId === $copy->id && $job->action === 'start');
});

test('a killed build names the busy step', function (): void {
    $build = requestReviewBuild($this);
    app(ReviewCopies::class)->move($build, DeploymentStatus::Starting);
    $build->putState(['step' => 'start', 'started_at' => now()->subMinutes(58)->getTimestamp()]);
    $build->logs()->create(['level' => 'info', 'phase' => 'refresh', 'message' => '$ make build']);

    (new RunReviewBuildJob($build->id, 'build'))->failed(null);

    expect($build->fresh()->failure_reason)->toBe('Yak stopped waiting after 58 minutes. “Build this branch” was still busy.');
});

test('a build reads as failed only once its sandbox stopped', function (string $command, Closure $end): void {
    $build = requestReviewBuild($this);
    $during = null;
    $this->commandAnswers["{$command} {$build->container_name}"] = function () use ($build, &$during): ProcessResult {
        $during ??= $build->fresh()->status;

        return Process::result('');
    };

    $end($this, $build);

    expect($during)->toBe(DeploymentStatus::Starting)
        ->and($build->fresh()->status)->toBe(DeploymentStatus::Failed);
})->with([
    'a command failed' => ['incus stop', function (object $test, ReviewBuild $build): void {
        $test->commandFailures['make build'] = 'no space left';
        runReviewBuild($build);
    }],
    'its worker was stopped' => ['incus stop', function (object $test, ReviewBuild $build): void {
        app(ReviewCopies::class)->move($build, DeploymentStatus::Starting);
        (new RunReviewBuildJob($build->id, 'build'))->failed(null);
    }],
    'its worker was lost' => ['incus delete --force', function (object $test, ReviewBuild $build): void {
        app(ReviewCopies::class)->move($build, DeploymentStatus::Starting);
        $test->travel(ReviewStartLimit::LOST_SECONDS + 1)->seconds();
        $test->builds->sweep();
    }],
]);

test('the previews of the team never see a build, and it goes with its pull request or when the repository becomes public', function (): void {
    $build = runReviewBuild(requestReviewBuild($this));
    expect(BranchDeployment::query()->count())->toBe(0);

    Queue::fake();
    $this->builds->removeForPullRequest($this->repository, 7);
    Queue::assertPushed(RunReviewBuildJob::class, fn (RunReviewBuildJob $job): bool => $job->action === 'remove' && $job->buildId === $build->id);

    Queue::fake();
    RepositoryBecamePublic::dispatch($this->repository);
    Queue::assertPushed(RunReviewBuildJob::class, fn (RunReviewBuildJob $job): bool => $job->action === 'remove' && $job->buildId === $build->id);
    Queue::assertNotPushed(DestroyDeploymentJob::class);
});

test('a saved build gives up its data copy, and each copy gets one of its own', function (): void {
    $dataset = Dataset::factory()->create(['repository_id' => $this->repository->id]);
    $dataset->update(['current_version_id' => DatasetVersion::factory()->create(['dataset_id' => $dataset->id])->id]);

    $copy = runReviewCopyJob(reviewCopyFor($this), 'start');
    $clones = DatasetClone::query()->get()->keyBy('container_name');
    $build = ReviewBuild::query()->withoutGlobalScopes()->find($copy->review_state['build']);

    expect($clones[$build->container_name]->destroyed_at)->not->toBeNull()
        ->and($clones[$copy->container_name]->destroyed_at)->toBeNull()
        ->and(implode("\n", $this->ran))->toContain("incus config device remove {$build->container_name} data");
});

test('a copy with data of its own runs the build commands again, because the branch can change the database', function (): void {
    $this->repository->update(['preview_manifest' => [...$this->recipe, 'checkout_refresh_timeout_seconds' => 1200]]);
    $dataset = Dataset::factory()->create(['repository_id' => $this->repository->id]);
    $dataset->update(['current_version_id' => DatasetVersion::factory()->create(['dataset_id' => $dataset->id])->id]);
    runReviewCopyJob(reviewCopyFor($this), 'start');
    $this->ran = [];

    $teammate = runReviewCopyJob(reviewCopyFor($this, User::factory()->create()), 'start');

    expect($teammate->status)->toBe(DeploymentStatus::Running)
        ->and(timesRan($this, 'make build'))->toBe(1)
        ->and($teammate->review_state['allowed'])->toBeGreaterThan(1200)
        ->and(array_column(ReviewCopyOutput::progress($teammate)['steps'], 'label'))->toBe(['Copy the built app', 'Start Docker', 'Get this branch', 'Build this branch', 'Wait for the app to answer', 'Set up the case']);
});

test('the case picker waits for the build and then uses it', function (bool $hasDataset, int $refreshes): void {
    if ($hasDataset) {
        $dataset = Dataset::factory()->create(['repository_id' => $this->repository->id]);
        $dataset->update(['current_version_id' => DatasetVersion::factory()->create(['dataset_id' => $dataset->id])->id]);
    }

    $agent = new FakeAgentRunner;
    app()->instance(AgentRunner::class, $agent);
    $agent->queueResult(new AgentRunResult(sessionId: 's', resultSummary: 'Done.', costUsd: 1.0, numTurns: 3, durationMs: 10, isError: false, rawOutput: ''));
    $set = app(ReviewCasePicking::class)->pick($this->repository, 7, REVIEW_HEAD, REVIEW_BASE);
    $task = YakTask::query()->withoutGlobalScopes()->findOrFail($set->yak_task_id);

    app()->call([new PickReviewCasesJob($task), 'handle']);

    $build = ReviewBuild::query()->withoutGlobalScopes()->where('review_side', 'build')->sole();
    expect($task->refresh()->status)->toBe(TaskStatus::Pending)
        ->and(timesRan($this, 'incus copy'))->toBe(0);

    runReviewBuild($build);
    $this->ran = [];
    app()->call([new PickReviewCasesJob($task), 'handle']);

    expect(implode("\n", $this->ran))->toContain("incus copy {$build->container_name} task-{$task->id}")
        ->and(timesRan($this, 'make build'))->toBe($refreshes)
        ->and($task->refresh()->status)->not->toBe(TaskStatus::Pending);
})->with(['no dataset' => [false, 0], 'the build lost its data' => [true, 1]]);

test('the old code of a case starts from the same nightly build as the branch', function (bool $hasNightly, bool $isNightlyInBase, ?string $baseBuild, string $source, bool $buildsAgain): void {
    app(AppService::class)->shouldReceive('commitsBehind')->andReturnUsing(function (int $installation, string $slug, string $base, string $head) use ($isNightlyInBase): int {
        return $head === REVIEW_BASE && ! $isNightlyInBase ? 3 : 0;
    });
    $earlierBase = $baseBuild === 'from the template' ? runReviewBuild($this->builds->request($this->repository, 7, REVIEW_BASE, $this->recipe, 'base')) : null;
    $nightly = $hasNightly ? runReviewBuild(requestReviewBuild($this, number: null, commit: str_repeat('c', 40))) : null;
    $base = $baseBuild === 'from the nightly build' ? runReviewBuild($this->builds->request($this->repository, 7, REVIEW_BASE, $this->recipe, 'base')) : $earlierBase;
    $build = runReviewBuild(requestReviewBuild($this));
    $agent = new FakeAgentRunner;
    app()->instance(AgentRunner::class, $agent);
    $agent->queueResult(new AgentRunResult(sessionId: 's', resultSummary: 'Done.', costUsd: 1.0, numTurns: 3, durationMs: 10, isError: false, rawOutput: ''));
    $this->plan = ['save' => 'cp db saved', 'restore' => 'cp saved db', 'cases' => [['name' => 'Totals', 'kind' => 'command', 'command' => 'php artisan totals', 'expect' => ['done']]]];
    $this->caseAnswers['Totals'] = ['output' => 'done', 'exitCode' => 0];
    $this->ran = [];

    $set = app(ReviewCasePicking::class)->pick($this->repository, 7, REVIEW_HEAD, REVIEW_BASE);
    app()->call([new PickReviewCasesJob(YakTask::query()->withoutGlobalScopes()->findOrFail($set->yak_task_id)), 'handle']);

    $sources = ['nightly' => $nightly?->container_name, 'base' => $base?->container_name, 'template' => 'yak-tpl-widgets/ready-v4'];
    expect($set->refresh()->plan['cases'][0]['before']['output'])->toBe('done')
        ->and(array_values(array_filter($this->ran, fn (string $command): bool => str_starts_with($command, 'incus copy'))))->toBe([
            "incus copy {$build->container_name} task-{$set->yak_task_id}",
            "incus copy {$sources[$source]} task-{$set->yak_task_id}",
        ])
        ->and(timesRan($this, 'make build'))->toBe($buildsAgain ? 1 : 0);
})->with([
    'no build of the base branch' => [true, true, null, 'nightly', true],
    'a build of the base branch from the same nightly build' => [true, true, 'from the nightly build', 'base', false],
    'a build of the base branch from other data' => [true, true, 'from the template', 'nightly', true],
    'a base branch without the nightly build' => [true, false, null, 'template', true],
    'no nightly build' => [false, true, null, 'template', true],
    'no nightly build, and a build of the base branch' => [false, true, 'from the template', 'base', false],
]);
