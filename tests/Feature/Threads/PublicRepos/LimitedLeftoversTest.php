<?php

use App\Enums\DatasetVersionStatus;
use App\Enums\RepositorySetupStatus;
use App\Enums\RunnerState;
use App\Enums\ThreadKind;
use App\Enums\ThreadSandboxState;
use App\Models\Dataset;
use App\Models\DatasetClone;
use App\Models\DatasetVersion;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Repos\ExtraRepositorySetup;
use App\Services\Threads\SandboxRestorer;
use App\Services\Threads\ThreadList;
use App\YakPromptBuilder;
use Illuminate\Support\Facades\Process;

function leftoverDataset(Repository $repository): Dataset
{
    $dataset = Dataset::factory()->create(['repository_id' => $repository->id, 'volume_name' => 'yak-data-acme-app', 'mount_path' => '/data/geo']);
    $version = DatasetVersion::factory()->create(['dataset_id' => $dataset->id, 'version' => 'v1', 'status' => DatasetVersionStatus::Ready]);
    $dataset->update(['current_version_id' => $version->id]);

    return $dataset;
}

it('attaches no dataset to the sandbox of a limited thread', function (bool $isPublic, int $clones): void {
    config(['yak.sandbox.incus_pool' => 'tank']);
    $repository = $isPublic ? Repository::factory()->public()->create(['slug' => 'acme/app']) : Repository::factory()->create(['slug' => 'acme/app']);
    leftoverDataset($repository);
    Process::fake();
    $thread = Thread::factory()->create(['repo' => 'acme/app', 'branch' => 'yak/thread-branch', 'has_public_repo_limits' => $isPublic, 'sandbox_state' => ThreadSandboxState::Destroyed, 'runner_state' => RunnerState::None]);

    expect(app(SandboxRestorer::class)->restore($thread))->toBeTrue()
        ->and(DatasetClone::count())->toBe($clones);
})->with(['limited' => [true, 0], 'not limited' => [false, 1]]);

it('runs no setup script and no refresh command of an extra repo that counts as public', function (bool $isPublic, RepositorySetupStatus $status): void {
    $isPublic ? Repository::factory()->public()->create(['slug' => 'acme/lib']) : Repository::factory()->create(['slug' => 'acme/lib']);
    $thread = Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Running, 'repo' => 'acme/app', 'branch' => 'yak/thread-branch']);
    $row = ThreadRepository::factory()->context()->create(['thread_id' => $thread->id, 'repo' => 'acme/lib', 'setup_status' => RepositorySetupStatus::Pending]);
    $sandboxes = app(SandboxManager::class);
    $sandboxes->queueExecResult(Process::result("@@YAK_BEGIN 0\n\n@@YAK_EXIT 0 0 1\n"));
    $sandboxes->queueExecResult(Process::result("@@YAK_INSPECT 0\n@@YAK_SETUP\n@@YAK_HEAD\nabc\n@@YAK_CONFIG\nrefresh:\n  composer.lock: composer install\n@@YAK_FILES\ncomposer.lock\n@@YAK_END\n"));
    $sandboxes->queueExecResult(Process::result("@@YAK_BEGIN 0\nok\n@@YAK_EXIT 0 0 1\n"));

    $results = app(ExtraRepositorySetup::class)->setUpAll($thread, collect([$row]));
    $executed = collect($sandboxes->calls)->where('operation', 'exec')->count();

    $inspection = collect($sandboxes->calls)->where('operation', 'exec')->values()[1]['arguments'];

    expect($results[0]->status)->toBe($status)->and($executed)->toBe($isPublic ? 2 : 3)
        ->and(str_contains(json_encode($inspection, JSON_UNESCAPED_SLASHES), 'cat .yak/config.yml'))->toBe(! $isPublic);
})->with([
    'public extra' => [true, RepositorySetupStatus::Ready],
    'private extra' => [false, RepositorySetupStatus::Ready],
]);

it('keeps only the metadata keys that are allowed for a limited thread', function (): void {
    $kept = (new ReflectionMethod(YakPromptBuilder::class, 'withoutNamesAndLinks'))->invoke(null, [
        'error' => 'Boom', 'culprit' => 'app.php', 'internal_link' => 'https://wiki.example.com/page', 'requester_name' => 'Jane Cooper', 'build_url' => 'https://ci.example.com/1',
        'tests' => [['test_name' => 'itWorks', 'build_url' => 'https://ci.example.com/2']],
    ]);

    expect($kept)->toBe(['error' => 'Boom', 'culprit' => 'app.php', 'tests' => [['test_name' => 'itWorks']]]);
});

it('marks a research sub-thread listed on its own with the flag of its parent', function (): void {
    $owner = User::factory()->create();
    $parent = Thread::factory()->create(['owner_user_id' => $owner->id, 'has_public_repo_limits' => true]);
    $research = Thread::factory()->child($parent)->create(['owner_user_id' => $owner->id, 'kind' => ThreadKind::Research, 'has_public_repo_limits' => false]);

    Thread::query()->withoutGlobalScopes()->whereKey($parent->id)->update(['has_public_repo_limits' => true]);

    expect(ThreadList::rowFor($owner, $research)['isPublic'] ?? null)->toBeTrue()
        ->and(collect(ThreadList::rowFor($owner, $parent)['children'])->sole()['isPublic'])->toBeTrue();
});

it('does not tell a limited agent to leave workflow files alone', function (): void {
    $text = view('prompts.partials.public-repo', ['repo' => 'acme/open', 'connectionsOn' => false, 'sentryOn' => false])->render();

    expect($text)->toContain('acme/open')->not->toContain('.github/workflows');
});
