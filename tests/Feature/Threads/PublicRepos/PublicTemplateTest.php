<?php

use App\Contracts\AgentRunner;
use App\DataTransferObjects\AgentRunResult;
use App\Enums\DatasetVersionStatus;
use App\Enums\GitHubVisibility;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Events\RepositoryBecamePublic;
use App\Jobs\SetupYakJob;
use App\Models\BranchDeployment;
use App\Models\Dataset;
use App\Models\DatasetVersion;
use App\Models\Repository;
use App\Models\YakTask;
use App\Providers\ChannelServiceProvider;
use App\Services\DeploymentContainerManager;
use App\Services\IncusSandboxManager;
use App\Services\Threads\PublicRepos\InvalidateTemplateOfPublicRepo;
use App\Services\Threads\Repos\RepositoryTemplateDrift;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeAgentRunner;
use Tests\Support\FakeSandboxManager;

/**
 * Runs a setup for `acme/api` whose sandbox has a `.yak/setup.sh`.
 *
 * @param  array<string, mixed>  $attributes
 * @return array{0: Repository, 1: YakTask, 2: FakeSandboxManager}
 */
function runPublicSetup(array $attributes, ?FakeSandboxManager $sandbox = null): array
{
    $agent = (new FakeAgentRunner)->queueResult(new AgentRunResult(sessionId: 's', resultSummary: 'Done', costUsd: 0.0, numTurns: 1, durationMs: 1000, isError: false, rawOutput: '{}'));
    app()->instance(AgentRunner::class, $agent);
    $sandbox ??= new FakeSandboxManager;
    app()->instance(IncusSandboxManager::class, $sandbox);
    Process::fake(['*' => Process::result('')]);
    $repository = Repository::factory()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api', 'git_url' => 'https://github.com/acme/api.git', 'setup_status' => 'pending', 'build_credentials' => ['NPM_TOKEN' => 'tok-secret-1'], ...$attributes]);
    $task = YakTask::factory()->pending()->create(['repo' => 'acme/api', 'mode' => TaskMode::Setup]);

    (new SetupYakJob($task))->handle($agent);

    return [$repository->refresh(), $task->refresh(), $sandbox];
}

function publicSetupEnvironment(FakeSandboxManager $sandbox): array
{
    $command = collect($sandbox->commands)->first(fn (string $command): bool => str_contains($command, 'bash .yak/setup.sh'));

    return $sandbox->environments[$command];
}

function fakeVisibilityAnswer(int|string $answer): void
{
    openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]), $privateKey);
    config()->set('yak.channels.github', ['app_id' => '123', 'private_key' => $privateKey, 'installation_id' => 99999, 'webhook_secret' => 's', 'app_bot_login' => 'yak-bot[bot]']);
    (new ChannelServiceProvider(app()))->boot();
    Http::swap(new HttpFactory);
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => fn ($request) => Http::response(isset($request['repositories']) ? ['token' => 't', 'repository_selection' => 'selected', 'repositories' => array_map(fn (string $name): array => ['name' => $name], $request['repositories']), 'permissions' => $request['permissions']] : ['token' => 't', 'expires_at' => now()->addHour()->toIso8601String()], 201),
        'api.github.com/repos/*' => is_int($answer) ? Http::response([], $answer) : Http::response(['visibility' => $answer]),
        'api.github.com/app/installations/99999' => Http::response(['account' => ['login' => 'acme'], 'permissions' => ['contents' => 'write', 'metadata' => 'read']]),
        '*' => Http::response(['total_count' => 0, 'repositories' => []]),
    ]);
}

it('runs the setup script of a public repo without build credentials and marks the template as built limited', function (): void {
    [$repository, , $sandbox] = runPublicSetup(['github_visibility' => GitHubVisibility::Public]);

    expect(publicSetupEnvironment($sandbox))->toBe([])->and($repository->sandbox_built_limited)->toBeTrue();
});

it('runs the setup script of a private repo with its build credentials and marks the template as not limited', function (): void {
    [$repository, , $sandbox] = runPublicSetup(['github_visibility' => GitHubVisibility::Private]);

    expect(publicSetupEnvironment($sandbox))->toBe(['NPM_TOKEN' => 'tok-secret-1'])->and($repository->sandbox_built_limited)->toBeFalse();
});

it('says that build credentials are not used for public repos when their setup script fails', function (): void {
    $sandbox = (new FakeSandboxManager)->failCommand('bash .yak/setup.sh', 'npm ERR 401');

    [, $task] = runPublicSetup(['github_visibility' => GitHubVisibility::Public], $sandbox);

    expect($task->status)->toBe(TaskStatus::Failed)->and($task->error_log)->toContain('Build credentials are not used for public repos');
});

it('asks GitHub first when the visibility is unknown, so a private repo keeps its credentials', function (): void {
    fakeVisibilityAnswer('private');

    [$repository, , $sandbox] = runPublicSetup(['github_visibility' => null]);

    expect(publicSetupEnvironment($sandbox))->toBe(['NPM_TOKEN' => 'tok-secret-1'])->and($repository->github_visibility)->toBe(GitHubVisibility::Private);
});

it('keeps the credentials away when the visibility stays unknown', function (): void {
    fakeVisibilityAnswer(500);

    [$repository, , $sandbox] = runPublicSetup(['github_visibility' => null]);

    expect(publicSetupEnvironment($sandbox))->toBe([])->and($repository->sandbox_built_limited)->toBeTrue();
});

it('does not use a template of a public repo that was not built limited', function (?bool $marker, string $visibility, bool $isCurrent): void {
    $repository = Repository::factory()->create(['slug' => 'acme/api', 'sandbox_snapshot' => 'yak-tpl-acme-api/v1', 'sandbox_built_limited' => $marker, 'github_visibility' => $visibility === 'unknown' ? null : $visibility]);

    expect(app(IncusSandboxManager::class)->isTemplateUpToDate($repository))->toBe($isCurrent);
})->with([
    'public, built before the limits' => [null, 'public', false],
    'public, built not limited' => [false, 'public', false],
    'unknown, built not limited' => [false, 'unknown', false],
    'public, built limited' => [true, 'public', true],
    'private, built not limited' => [false, 'private', true],
    'private, no mark' => [null, 'private', true],
]);

it('invalidates the template of a repo that became public and sets it up once, also when the event comes twice', function (): void {
    Queue::fake();
    $repository = Repository::factory()->public()->create(['slug' => 'acme/api', 'sandbox_snapshot' => 'yak-tpl-acme-api/v1', 'sandbox_built_limited' => false, 'setup_status' => 'ready']);
    app()->instance(IncusSandboxManager::class, new FakeSandboxManager);
    $listener = app(InvalidateTemplateOfPublicRepo::class);

    $listener->handle(new RepositoryBecamePublic($repository));
    $listener->handle(new RepositoryBecamePublic($repository->fresh()));

    expect($repository->fresh()->sandbox_snapshot)->toBeNull()
        ->and(YakTask::query()->where('repo', 'acme/api')->where('mode', TaskMode::Setup)->count())->toBe(1);
});

it('makes a thread wait while the template of a public repo is not built limited', function (): void {
    Queue::fake();
    app()->instance(IncusSandboxManager::class, new FakeSandboxManager);
    $repository = Repository::factory()->public()->create(['slug' => 'acme/api', 'sandbox_snapshot' => 'yak-tpl-acme-api/v1', 'sandbox_built_limited' => null]);

    expect(app(RepositoryTemplateDrift::class)->mustWait($repository))->toBeTrue()
        ->and(YakTask::query()->where('repo', 'acme/api')->where('mode', TaskMode::Setup)->count())->toBe(1);
});

it('does not copy a template that was not built limited into a preview of a public repo, and sets it up once', function (): void {
    Queue::fake();
    Process::fake(['*' => Process::result()]);
    app()->instance(IncusSandboxManager::class, new FakeSandboxManager);
    $repository = Repository::factory()->public()->create(['slug' => 'acme/api', 'sandbox_snapshot' => 'yak-tpl-acme-api/v1', 'sandbox_built_limited' => false, 'current_template_version' => 1]);
    $deployment = BranchDeployment::factory()->for($repository)->create(['container_name' => 'deploy-1', 'template_version' => 1]);
    $manager = app(DeploymentContainerManager::class);

    foreach ([1, 2] as $ignored) {
        expect(fn () => $manager->createFromTemplate($deployment->fresh()))->toThrow(RuntimeException::class, 'The sandbox of this repo is being set up again. Start the preview again when it is ready.');
    }

    Process::assertNotRan(fn ($process): bool => str_contains((string) $process->command, 'incus copy'));
    expect(YakTask::query()->where('repo', 'acme/api')->where('mode', TaskMode::Setup)->count())->toBe(1);
});

it('copies the template into a preview when the repo is private or the template was built limited', function (bool $isPublic, ?bool $builtLimited): void {
    Process::fake(['*' => Process::result()]);
    app()->instance(IncusSandboxManager::class, new FakeSandboxManager);
    $factory = $isPublic ? Repository::factory()->public() : Repository::factory();
    $repository = $factory->create(['slug' => 'acme/api', 'sandbox_snapshot' => 'yak-tpl-acme-api/v1', 'sandbox_built_limited' => $builtLimited, 'current_template_version' => 1]);
    $deployment = BranchDeployment::factory()->for($repository)->create(['container_name' => 'deploy-1', 'template_version' => 1]);

    app(DeploymentContainerManager::class)->createFromTemplate($deployment);

    Process::assertRan(fn ($process): bool => str_contains((string) $process->command, 'incus copy'));
})->with(['private, no mark' => [false, null], 'public, built limited' => [true, true]]);

it('refuses a template of a setup that started while the repo was private and finished after it became public', function (): void {
    [$repository] = runPublicSetup(['github_visibility' => GitHubVisibility::Private, 'sandbox_snapshot' => null]);
    $repository->update(['github_visibility' => GitHubVisibility::Public]);

    expect($repository->fresh()->sandbox_built_limited)->toBeFalse()
        ->and(app(IncusSandboxManager::class)->isTemplateUpToDate($repository->fresh()))->toBeFalse();
});

it('rebuilds a template built limited once the repo is known as private, and keeps the others', function (?bool $builtLimited, ?GitHubVisibility $visibility, bool $isUpToDate): void {
    $repository = Repository::factory()->create(['github_visibility' => $visibility, 'sandbox_built_limited' => $builtLimited]);

    expect(app(IncusSandboxManager::class)->isTemplateUpToDate($repository))->toBe($isUpToDate);
})->with([
    'limited and private' => [true, GitHubVisibility::Private, false],
    'unmarked and private' => [null, GitHubVisibility::Private, true],
    'full and private' => [false, GitHubVisibility::Private, true],
    'limited and unknown' => [true, null, true],
    'limited and public' => [true, GitHubVisibility::Public, true],
    'full and public' => [false, GitHubVisibility::Public, false],
    'unmarked and unknown' => [null, null, false],
]);

it('only destroys the template of an inactive repo that became public and queues no setup', function (): void {
    Queue::fake();
    $sandbox = new FakeSandboxManager;
    app()->instance(IncusSandboxManager::class, $sandbox);
    $repository = Repository::factory()->public()->create(['slug' => 'acme/api', 'is_active' => false, 'sandbox_snapshot' => 'yak-tpl-acme-api/v1', 'sandbox_built_limited' => false, 'setup_status' => 'ready']);

    app(InvalidateTemplateOfPublicRepo::class)->handle(new RepositoryBecamePublic($repository));

    // Threads of it wait instead of starting from the base image, and still no setup is queued.
    expect($repository->fresh()->sandbox_snapshot)->toBeNull()
        ->and(app(RepositoryTemplateDrift::class)->mustWait($repository->fresh()))->toBeTrue();
    Queue::assertNotPushed(SetupYakJob::class);
    expect(YakTask::query()->where('mode', TaskMode::Setup)->count())->toBe(0);
});

it('starts no setup when the sync finds an inactive repo public, and starts one for an active repo', function (bool $isActive): void {
    Queue::fake();
    app()->instance(IncusSandboxManager::class, new FakeSandboxManager);
    fakeVisibilityAnswer('public');
    Repository::factory()->unknownVisibility()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api', 'git_url' => 'https://github.com/acme/api.git', 'is_active' => $isActive, 'sandbox_snapshot' => 'yak-tpl-acme-api/v1']);

    $this->artisan('yak:sync-repository-visibility')->assertSuccessful();

    $isActive ? Queue::assertPushed(SetupYakJob::class) : Queue::assertNotPushed(SetupYakJob::class);
})->with(['inactive' => [false], 'active' => [true]]);

it('queues no setup for a preview of a public repo whose last setup failed, and says so', function (): void {
    Queue::fake();
    Process::fake(['*' => Process::result()]);
    app()->instance(IncusSandboxManager::class, new FakeSandboxManager);
    $repository = Repository::factory()->public()->create(['slug' => 'acme/api', 'sandbox_snapshot' => 'yak-tpl-acme-api/v1', 'sandbox_built_limited' => false, 'current_template_version' => 1, 'setup_status' => 'failed']);
    $deployment = BranchDeployment::factory()->for($repository)->create(['container_name' => 'deploy-1', 'template_version' => 1]);

    expect(fn () => app(DeploymentContainerManager::class)->createFromTemplate($deployment))->toThrow(RuntimeException::class, 'A person must run the setup again.');
    expect(YakTask::query()->where('mode', TaskMode::Setup)->count())->toBe(0);
});

it('gives a preview of a repo that counts as public no dataset', function (bool $isPublic): void {
    Process::fake(['*' => Process::result()]);
    app()->instance(IncusSandboxManager::class, new FakeSandboxManager);
    $repository = ($isPublic ? Repository::factory()->public() : Repository::factory())->create(['slug' => 'acme/api', 'sandbox_snapshot' => 'yak-tpl-acme-api/v1', 'sandbox_built_limited' => $isPublic, 'current_template_version' => 1]);
    $dataset = Dataset::factory()->create(['repository_id' => $repository->id, 'volume_name' => 'yak-data-acme-api', 'mount_path' => '/data/geo']);
    $dataset->update(['current_version_id' => DatasetVersion::factory()->create(['dataset_id' => $dataset->id, 'version' => 'v1', 'status' => DatasetVersionStatus::Ready])->id]);
    $deployment = BranchDeployment::factory()->for($repository)->create(['container_name' => 'deploy-1', 'template_version' => 1]);

    app(DeploymentContainerManager::class)->createFromTemplate($deployment);

    $attached = fn ($process): bool => str_contains(implode(' ', (array) $process->command), 'path=/data/geo');
    $isPublic ? Process::assertNotRan($attached) : Process::assertRan($attached);
})->with(['public' => [true], 'private' => [false]]);

it('names the real cause of a template that is not current', function (bool $isPublic, int $baseVersion, string $reason): void {
    config()->set('yak.sandbox.base_version', 2);
    $repository = ($isPublic ? Repository::factory()->public() : Repository::factory())->create(['sandbox_base_version' => $baseVersion, 'sandbox_base_extras_hash' => '']);

    expect(app(RepositoryTemplateDrift::class)->reasonFor($repository))->toBe($reason);
})->with([
    'base image' => [true, 1, 'yak-base updated'],
    'public' => [true, 2, 'sandbox is rebuilt for a public repo'],
    'build credentials' => [false, 2, 'sandbox is rebuilt with build credentials'],
]);
