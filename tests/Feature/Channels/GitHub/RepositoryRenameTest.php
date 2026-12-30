<?php

use App\Actions\Repositories\RenameRepositorySlug;
use App\Jobs\Deployments\DeployBranchJob;
use App\Jobs\RefreshPullRequestMergeabilityJob;
use App\Jobs\Webhooks\ProcessWebhookJob;
use App\Models\Automation;
use App\Models\AutomationDraft;
use App\Models\AutomationMemoryVersion;
use App\Models\BranchDeployment;
use App\Models\ProjectFile;
use App\Models\Repository;
use App\Models\RepositorySlugAlias;
use App\Models\ReviewTuningSuggestion;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Providers\ChannelServiceProvider;
use App\Services\Automations\AutomationVersions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    config()->set('yak.channels.github', ['app_id' => '123', 'private_key' => 'key', 'webhook_secret' => 'secret', 'app_bot_login' => 'yak-bot[bot]']);
    (new ChannelServiceProvider(app()))->boot();
    Bus::fake()->except(ProcessWebhookJob::class);
});

/**
 * @param  array<string, mixed>  $payload
 */
function postRepositoryDelivery(array $payload, string $event = 'repository', string $secret = 'secret'): TestResponse
{
    return test()->postJson('/webhooks/ci/github', $payload, [
        'X-GitHub-Event' => $event,
        'X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', (string) json_encode($payload), $secret),
    ]);
}

/**
 * @param  array<string, mixed>  $merge  more of the payload
 * @return array<string, mixed>
 */
function repositoryRenamed(string $fullName, int $id = 555, string $action = 'renamed', array $merge = []): array
{
    return array_replace_recursive([
        'action' => $action,
        'repository' => ['id' => $id, 'name' => basename($fullName), 'full_name' => $fullName, 'clone_url' => "https://github.com/{$fullName}.git"],
    ], $merge);
}

/**
 * @return array<string, mixed>
 */
function openedPullRequest(string $fullName, ?int $repoId): array
{
    $repository = array_filter(['full_name' => $fullName, 'id' => $repoId]);

    return [
        'action' => 'opened',
        'number' => 7,
        'pull_request' => [
            'html_url' => "https://github.com/{$fullName}/pull/7", 'number' => 7, 'title' => '', 'body' => '', 'draft' => false, 'state' => 'open',
            'user' => ['login' => 'dev'],
            'head' => ['ref' => 'feat/x', 'sha' => 'abcd1234', 'repo' => $repository],
            'base' => ['ref' => 'main', 'sha' => 'base', 'repo' => $repository],
        ],
        'repository' => $repository,
    ];
}

it('finds the repository of a webhook by id, then by name, then by slug', function (array $attributes, string $fullName, ?int $repoId) {
    $deployable = ['deployments_enabled' => true, 'current_template_version' => 1];
    $repository = Repository::factory()->create([...$deployable, ...$attributes]);
    // Holds the same name, so only the right order picks the other one.
    if ($fullName !== $repository->slug && $repoId !== null) {
        Repository::factory()->create([...$deployable, 'slug' => $fullName, 'github_repo_id' => 777, 'github_full_name' => $fullName]);
    }

    postRepositoryDelivery(openedPullRequest($fullName, $repoId), 'pull_request')->assertOk();

    Bus::assertDispatched(DeployBranchJob::class);
    expect(BranchDeployment::query()->sole()->only('repository_id', 'branch_name'))->toBe(['repository_id' => $repository->id, 'branch_name' => 'feat/x']);
})->with([
    'the id, although the name differs from the slug' => [['slug' => 'acme/old-name', 'github_repo_id' => 555, 'github_full_name' => 'acme/new-name'], 'acme/new-name', 555],
    'the GitHub name without an id' => [['slug' => 'acme/old-name', 'github_repo_id' => null, 'github_full_name' => 'acme/new-name'], 'acme/new-name', null],
    'the slug when no GitHub identity is stored' => [['slug' => 'acme/legacy', 'github_repo_id' => null, 'github_full_name' => null], 'acme/legacy', 999],
]);

it('renames the slug everywhere, keeps the old one as an alias and lets no new repository take over', function () {
    $repository = Repository::factory()->create(['slug' => 'acme/old-name', 'github_repo_id' => 555, 'github_full_name' => 'acme/old-name']);
    $task = YakTask::factory()->create(['repo' => 'acme/old-name']);
    $thread = Thread::factory()->create(['repo' => 'acme/old-name']);
    $suggestion = ReviewTuningSuggestion::factory()->create(['scope' => 'acme/old-name']);
    Storage::fake('artifacts');
    $file = ProjectFile::factory()->containing('x')->create(['repositories' => ['acme/app', 'acme/old-name']]);

    postRepositoryDelivery(repositoryRenamed('acme/new-name'))->assertOk();

    expect($repository->refresh()->only('slug', 'github_full_name', 'git_url'))->toBe(['slug' => 'acme/new-name', 'github_full_name' => 'acme/new-name', 'git_url' => 'https://github.com/acme/new-name.git'])
        ->and([$task->refresh()->repo, $thread->refresh()->repo, $suggestion->refresh()->scope])->toBe(['acme/new-name', 'acme/new-name', 'acme/new-name'])
        ->and([$file->refresh()->repositories, $file->versions()->sole()->repositories])->toBe([['acme/app', 'acme/new-name'], ['acme/app', 'acme/new-name']])
        ->and(RepositorySlugAlias::query()->pluck('repository_id', 'slug')->all())->toBe(['acme/old-name' => $repository->id])
        ->and(Repository::findBySlugOrAlias('acme/old-name')?->id)->toBe($repository->id)
        ->and(Repository::resolveFromGitHub(999, 'acme/old-name'))->toBeNull()
        ->and(Repository::resolveFromGitHub(555, 'acme/old-name')?->id)->toBe($repository->id)
        ->and(Repository::resolveFromGitHub(null, 'acme/old-name')?->id)->toBe($repository->id);

    $this->actingAs(User::factory()->create())->get('/repos/acme/old-name/edit')->assertOk();

    postRepositoryDelivery(repositoryRenamed('acme/old-name'))->assertOk();

    expect($repository->refresh()->slug)->toBe('acme/old-name')
        ->and(RepositorySlugAlias::query()->pluck('repository_id', 'slug')->all())->toBe(['acme/new-name' => $repository->id]);
});

it('keeps a slug that is plain or whose new name is taken, and still records the name', function (string $slug) {
    $repository = Repository::factory()->create(['slug' => $slug, 'github_repo_id' => 555, 'github_full_name' => 'acme/old-name']);
    Repository::factory()->create(['slug' => 'acme/new-name', 'github_repo_id' => 777, 'github_full_name' => 'acme/other']);

    postRepositoryDelivery(repositoryRenamed('acme/new-name'))->assertOk();

    expect($repository->refresh()->only('slug', 'github_full_name'))->toBe(['slug' => $slug, 'github_full_name' => 'acme/new-name']);
})->with(['new name taken' => 'acme/old-name', 'plain slug' => 'my-app']);

it('changes nothing for another action, an untracked repository or a bad signature', function (int $id, string $action, string $secret, int $status) {
    $repository = Repository::factory()->create(['slug' => 'acme/api', 'github_repo_id' => 555, 'github_full_name' => 'acme/api']);

    postRepositoryDelivery(repositoryRenamed('acme/elsewhere', $id, $action), secret: $secret)->assertStatus($status);

    expect($repository->refresh()->github_full_name)->toBe('acme/api')
        ->and(Repository::query()->where('github_full_name', 'acme/elsewhere')->exists())->toBeFalse();
})->with([
    'edited' => [555, 'edited', 'secret', 200],
    'untracked' => [4242, 'renamed', 'secret', 200],
    'bad signature' => [555, 'renamed', 'wrong', 403],
]);

it('follows a repository that moves to another account with the installation there', function (?int $stored, int $installationId, int $ownerId, ?int $expected) {
    config()->set('yak.channels.github.installation_id', 42);
    User::factory()->create(['github_id' => 101]);
    $repository = Repository::factory()->create(['slug' => 'old-owner/widgets', 'github_repo_id' => 555, 'github_full_name' => 'old-owner/widgets', 'github_installation_id' => $stored]);

    postRepositoryDelivery(repositoryRenamed('new-owner/widgets', action: 'transferred', merge: ['repository' => ['owner' => ['id' => $ownerId]], 'installation' => ['id' => $installationId]]))->assertOk();

    expect($repository->refresh()->only('github_installation_id', 'github_full_name'))->toBe(['github_installation_id' => $expected, 'github_full_name' => 'new-owner/widgets']);
})->with([
    'a person to the company' => [7, 42, 50, null],
    'the company to a person on Yak' => [null, 7, 101, 7],
    'the company to a stranger' => [null, 8, 666, null],
    'a person to a stranger' => [7, 8, 666, 7],
]);

it('does nothing for an account that installed the app and has no repository on Yak', function (int $installationId, string $fullName, int $repoId, bool $isHandled) {
    config()->set('yak.channels.github.installation_id', 42);
    Repository::factory()->create(['slug' => 'jane/widgets', 'github_repo_id' => 555, 'github_full_name' => 'jane/widgets', 'github_installation_id' => 7]);

    $response = postRepositoryDelivery([...openedPullRequest($fullName, $repoId), 'installation' => ['id' => $installationId]], 'pull_request')->assertOk();

    if ($isHandled) {
        Bus::assertDispatched(RefreshPullRequestMergeabilityJob::class);
    } else {
        Bus::assertNothingDispatched();
        $response->assertJsonPath('skipped', 'account not on Yak');
    }
})->with([
    'a stranger' => [8, 'stranger/widgets', 666, false],
    'a personal repository on Yak' => [7, 'jane/widgets', 555, true],
    'the company' => [42, 'acme/new', 666, true],
]);

it('lists every table with a repo column in the rename action', function () {
    $tables = collect(Schema::getTables())->pluck('name')->unique()
        ->reject(fn (string $table): bool => in_array($table, ['repositories', 'repository_slug_aliases', 'migrations'], true))
        ->filter(fn (string $table): bool => Schema::hasColumn($table, 'repo'));

    expect($tables->sort()->values()->all())->toBe(collect(RenameRepositorySlug::REPO_TABLES)->sort()->values()->all());
});

it('takes the slug as the GitHub name when none is stored', function () {
    expect(Repository::factory()->make(['slug' => 'acme/api', 'github_full_name' => null])->github_full_name)->toBe('acme/api');
});

it('moves the memory and per-repository settings of automations to the new slug', function () {
    $repository = Repository::factory()->create(['slug' => 'acme/old']);
    $automation = Automation::factory()->active()->create([
        'repository' => 'acme/old',
        'repositories' => ['acme/old', 'acme/other'],
        'repository_notes' => ['acme/old' => 'Tests run with make test'],
        'guardrails' => ['runs_per_day' => 4, 'repositories' => ['acme/old' => ['runs_per_day' => 2]]],
    ]);
    $memory = AutomationMemoryVersion::query()->create(['automation_id' => $automation->id, 'repository' => 'acme/old', 'number' => 1, 'content' => 'notes', 'sha256' => hash('sha256', 'notes'), 'is_public' => false]);

    expect(app(RenameRepositorySlug::class)->handle($repository, 'acme/new'))->toBeTrue();

    $automation->refresh();
    expect($automation->repository)->toBe('acme/new')
        ->and($automation->repositories)->toBe(['acme/new', 'acme/other'])
        ->and($automation->repository_notes)->toBe(['acme/new' => 'Tests run with make test'])
        ->and($automation->guardrails['repositories'])->toBe(['acme/new' => ['runs_per_day' => 2]])
        ->and($automation->is_active)->toBeTrue()
        ->and($memory->fresh()->repository)->toBe('acme/new');
});

it('moves the agreed version and a waiting draft of an automation to the new slug', function () {
    $repository = Repository::factory()->create(['slug' => 'acme/old']);
    $owner = User::factory()->create();
    $automation = Automation::factory()->active()->create(['repository' => 'acme/old', 'repository_mode' => 'list', 'repositories' => ['acme/old'], 'created_by_user_id' => $owner->id]);
    $versions = app(AutomationVersions::class);
    $agreed = $versions->snapshot($automation, $owner, 'Turned on');
    $automation->forceFill(['consented_version_id' => $agreed->id])->save();
    $draft = AutomationDraft::factory()->create(['automation_id' => $automation->id, 'payload' => ['what' => 'Fix it', 'repo' => 'acme/old']]);

    app(RenameRepositorySlug::class)->handle($repository, 'acme/new');

    expect($versions->needsConsent($agreed->fresh()->card, $versions->card($automation->fresh())))->toBeFalse()
        ->and($agreed->fresh()->card_hash)->toBe($versions->cardHash($automation->fresh()))
        ->and($draft->fresh()->payload)->toBe(['repo' => 'acme/new', 'what' => 'Fix it']);
});

it('moves work asked for on an issue to the new slug, also after it moved to another repository', function () {
    $repository = Repository::factory()->create(['slug' => 'acme/old']);
    $task = YakTask::factory()->create(['source' => 'github', 'repo' => 'acme/old', 'external_id' => 'acme/old#12']);
    $moved = YakTask::factory()->create(['source' => 'dashboard', 'repo' => 'acme/api', 'external_id' => 'acme/old#12-followup-9']);
    $other = YakTask::factory()->create(['source' => 'github', 'repo' => 'acme/older', 'external_id' => 'acme/older#12']);

    app(RenameRepositorySlug::class)->handle($repository, 'acme/new');

    expect([$task->fresh()->external_id, $moved->fresh()->external_id, $other->fresh()->external_id])->toBe(['acme/new#12', 'acme/new#12-followup-9', 'acme/older#12']);
});
