<?php

use App\Actions\Repositories\RenameRepositorySlug;
use App\Jobs\Deployments\DeployBranchJob;
use App\Jobs\RefreshPullRequestMergeabilityJob;
use App\Jobs\Webhooks\ProcessWebhookJob;
use App\Models\Automation;
use App\Models\AutomationDraft;
use App\Models\AutomationMemoryVersion;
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
    config()->set('yak.channels.github', [
        'app_id' => '123',
        'private_key' => 'key',
        'webhook_secret' => 'secret',
        'app_bot_login' => 'yak-bot[bot]',
    ]);
    (new ChannelServiceProvider(app()))->boot();
    Bus::fake()->except(ProcessWebhookJob::class);
});

function signRenamePayload(string $body): string
{
    return 'sha256=' . hash_hmac('sha256', $body, 'secret');
}

/**
 * @param  array<string, mixed>  $payload
 */
function postGitHubEvent(array $payload, string $event): TestResponse
{
    return test()->postJson('/webhooks/ci/github', $payload, [
        'X-GitHub-Event' => $event,
        'X-Hub-Signature-256' => signRenamePayload((string) json_encode($payload)),
    ]);
}

/**
 * @return array<string, mixed>
 */
function pullRequestOpenedPayload(string $fullName, ?int $repoId): array
{
    $repository = ['full_name' => $fullName];

    if ($repoId !== null) {
        $repository['id'] = $repoId;
    }

    return [
        'action' => 'opened',
        'number' => 7,
        'pull_request' => [
            'html_url' => "https://github.com/{$fullName}/pull/7",
            'number' => 7, 'title' => '', 'body' => '', 'draft' => false,
            'user' => ['login' => 'dev'],
            'head' => ['ref' => 'feat/x', 'sha' => 'abcd1234', 'repo' => ['full_name' => $fullName, 'id' => $repoId]],
            'base' => ['ref' => 'main', 'sha' => 'base', 'repo' => ['full_name' => $fullName, 'id' => $repoId]],
            'state' => 'open',
        ],
        'repository' => $repository,
    ];
}

it('resolves a repository by github_repo_id when the GitHub name no longer matches the slug', function () {
    $repo = Repository::factory()->create([
        'slug' => 'example-org/old-name',
        'github_repo_id' => 555,
        'github_full_name' => 'example-org/new-name',
        'is_active' => true,
        'deployments_enabled' => true,
        'current_template_version' => 1,
    ]);

    postGitHubEvent(pullRequestOpenedPayload('example-org/new-name', 555), 'pull_request')->assertOk();

    Bus::assertDispatched(DeployBranchJob::class);
    $this->assertDatabaseHas('branch_deployments', [
        'repository_id' => $repo->id,
        'branch_name' => 'feat/x',
    ]);
});

it('resolves a repository by github_full_name when the payload carries no repo id', function () {
    $repo = Repository::factory()->create([
        'slug' => 'example-org/old-name',
        'github_repo_id' => null,
        'github_full_name' => 'example-org/new-name',
        'is_active' => true,
        'deployments_enabled' => true,
        'current_template_version' => 1,
    ]);

    postGitHubEvent(pullRequestOpenedPayload('example-org/new-name', null), 'pull_request')->assertOk();

    $this->assertDatabaseHas('branch_deployments', ['repository_id' => $repo->id]);
});

it('still resolves a repository by slug when no GitHub identity has been recorded', function () {
    $repo = Repository::factory()->create([
        'slug' => 'example-org/legacy-repo',
        'github_repo_id' => null,
        'github_full_name' => null,
        'is_active' => true,
        'deployments_enabled' => true,
        'current_template_version' => 1,
    ]);

    postGitHubEvent(pullRequestOpenedPayload('example-org/legacy-repo', 999), 'pull_request')->assertOk();

    $this->assertDatabaseHas('branch_deployments', ['repository_id' => $repo->id]);
});

it('prefers the github_repo_id match over a slug match on a different repository', function () {
    $renamed = Repository::factory()->create([
        'slug' => 'example-org/old-name',
        'github_repo_id' => 555,
        'github_full_name' => 'example-org/new-name',
        'deployments_enabled' => true,
        'current_template_version' => 1,
    ]);

    $imposter = Repository::factory()->create([
        'slug' => 'example-org/new-name',
        'github_repo_id' => 777,
        'github_full_name' => 'example-org/new-name',
        'deployments_enabled' => true,
        'current_template_version' => 1,
    ]);

    postGitHubEvent(pullRequestOpenedPayload('example-org/new-name', 555), 'pull_request')->assertOk();

    $this->assertDatabaseHas('branch_deployments', ['repository_id' => $renamed->id]);
    $this->assertDatabaseMissing('branch_deployments', ['repository_id' => $imposter->id]);
});

it('records the new GitHub name and clone URL on a repository.renamed event', function () {
    $repo = Repository::factory()->create([
        'slug' => 'acme/installer',
        'github_repo_id' => 555,
        'github_full_name' => 'acme/installer',
        'git_url' => 'https://github.com/acme/installer.git',
    ]);

    postGitHubEvent([
        'action' => 'renamed',
        'changes' => ['repository' => ['name' => ['from' => 'installer']]],
        'repository' => [
            'id' => 555,
            'name' => 'infrastructure',
            'full_name' => 'acme/infrastructure',
            'clone_url' => 'https://github.com/acme/infrastructure.git',
        ],
    ], 'repository')->assertOk();

    $repo->refresh();

    expect($repo->github_full_name)->toBe('acme/infrastructure')
        ->and($repo->git_url)->toBe('https://github.com/acme/infrastructure.git');
});

function renamePayload(string $fullName): array
{
    return [
        'action' => 'renamed',
        'repository' => [
            'id' => 555,
            'name' => basename($fullName),
            'full_name' => $fullName,
            'clone_url' => "https://github.com/{$fullName}.git",
        ],
    ];
}

it('renames the slug and moves tasks, threads and the old URL to the new slug', function () {
    $repo = Repository::factory()->create([
        'slug' => 'acme/old-name',
        'github_repo_id' => 555,
        'github_full_name' => 'acme/old-name',
    ]);
    $task = YakTask::factory()->create(['repo' => 'acme/old-name']);
    $thread = Thread::factory()->create(['repo' => 'acme/old-name']);
    $suggestion = ReviewTuningSuggestion::factory()->create(['scope' => 'acme/old-name']);
    Storage::fake('artifacts');
    $file = ProjectFile::factory()->containing('x')->create(['repositories' => ['acme/app', 'acme/old-name']]);

    postGitHubEvent(renamePayload('acme/new-name'), 'repository')->assertOk();

    expect($repo->refresh()->slug)->toBe('acme/new-name')
        ->and($task->refresh()->repo)->toBe('acme/new-name')
        ->and($suggestion->refresh()->scope)->toBe('acme/new-name')
        ->and($thread->refresh()->repo)->toBe('acme/new-name')
        ->and($file->refresh()->repositories)->toBe(['acme/app', 'acme/new-name'])
        ->and($file->versions()->sole()->repositories)->toBe(['acme/app', 'acme/new-name'])
        ->and(RepositorySlugAlias::where('slug', 'acme/old-name')->value('repository_id'))->toBe($repo->id)
        ->and(Repository::findBySlugOrAlias('acme/old-name')?->id)->toBe($repo->id);

    $this->actingAs(User::factory()->create())
        ->get('/repos/acme/old-name/edit')
        ->assertOk();
});

it('does not route a webhook from a new repository that took the old name to the renamed one', function () {
    $repo = Repository::factory()->create(['slug' => 'acme/old-name', 'github_repo_id' => 555, 'github_full_name' => 'acme/old-name']);

    postGitHubEvent(renamePayload('acme/new-name'), 'repository')->assertOk();

    expect(Repository::resolveFromGitHub(999, 'acme/old-name'))->toBeNull()
        ->and(Repository::resolveFromGitHub(555, 'acme/old-name')?->id)->toBe($repo->id)
        ->and(Repository::resolveFromGitHub(null, 'acme/old-name')?->id)->toBe($repo->id);
});

it('keeps the old slug when the new name belongs to another repository', function () {
    $repo = Repository::factory()->create(['slug' => 'acme/old-name', 'github_repo_id' => 555, 'github_full_name' => 'acme/old-name']);
    Repository::factory()->create(['slug' => 'acme/new-name', 'github_repo_id' => 777, 'github_full_name' => 'acme/other']);

    postGitHubEvent(renamePayload('acme/new-name'), 'repository')->assertOk();

    expect($repo->refresh()->slug)->toBe('acme/old-name')
        ->and($repo->github_full_name)->toBe('acme/new-name');
});

it('does not rename a plain slug', function () {
    $repo = Repository::factory()->create(['slug' => 'my-app', 'github_repo_id' => 555, 'github_full_name' => 'acme/my-app']);

    postGitHubEvent(renamePayload('acme/renamed-app'), 'repository')->assertOk();

    expect($repo->refresh()->slug)->toBe('my-app');
});

it('renames back to a former slug', function () {
    $repo = Repository::factory()->create(['slug' => 'acme/old-name', 'github_repo_id' => 555, 'github_full_name' => 'acme/old-name']);

    postGitHubEvent(renamePayload('acme/new-name'), 'repository')->assertOk();
    postGitHubEvent(renamePayload('acme/old-name'), 'repository')->assertOk();

    expect($repo->refresh()->slug)->toBe('acme/old-name')
        ->and(RepositorySlugAlias::where('slug', 'acme/old-name')->exists())->toBeFalse()
        ->and(RepositorySlugAlias::where('slug', 'acme/new-name')->value('repository_id'))->toBe($repo->id);
});

it('lists every table with a repo column in the rename action', function () {
    $tables = collect(Schema::getTables())
        ->pluck('name')
        ->unique()
        ->reject(fn (string $table): bool => in_array($table, ['repositories', 'repository_slug_aliases', 'migrations'], true))
        ->filter(fn (string $table): bool => Schema::hasColumn($table, 'repo'))
        ->sort()->values()->all();

    $listed = RenameRepositorySlug::REPO_TABLES;
    sort($listed);

    expect($listed)->toBe($tables);
});

it('records the new owner on a repository.transferred event', function () {
    $repo = Repository::factory()->create([
        'slug' => 'old-org/widgets',
        'github_repo_id' => 555,
        'github_full_name' => 'old-org/widgets',
    ]);

    postGitHubEvent([
        'action' => 'transferred',
        'changes' => ['owner' => ['from' => ['user' => ['login' => 'old-org']]]],
        'repository' => [
            'id' => 555,
            'name' => 'widgets',
            'full_name' => 'new-org/widgets',
            'clone_url' => 'https://github.com/new-org/widgets.git',
        ],
    ], 'repository')->assertOk();

    expect($repo->refresh()->github_full_name)->toBe('new-org/widgets');
});

it('ignores a repository event for a repository Yak does not track', function () {
    postGitHubEvent([
        'action' => 'renamed',
        'changes' => ['repository' => ['name' => ['from' => 'whatever']]],
        'repository' => [
            'id' => 4242,
            'name' => 'unknown',
            'full_name' => 'someone-else/unknown',
            'clone_url' => 'https://github.com/someone-else/unknown.git',
        ],
    ], 'repository')->assertOk();

    expect(Repository::where('github_full_name', 'someone-else/unknown')->exists())->toBeFalse();
});

it('follows a repository that moves to another account with the installation there', function (?int $stored, int $installationId, int $ownerId, ?int $expected) {
    config()->set('yak.channels.github.installation_id', 42);
    User::factory()->create(['github_id' => 101]);
    $repo = Repository::factory()->create(['slug' => 'old-owner/widgets', 'github_repo_id' => 555, 'github_full_name' => 'old-owner/widgets', 'github_installation_id' => $stored]);
    $payload = renamePayload('new-owner/widgets');

    postGitHubEvent([...$payload, 'action' => 'transferred', 'repository' => [...$payload['repository'], 'owner' => ['id' => $ownerId]], 'installation' => ['id' => $installationId]], 'repository')->assertOk();

    expect($repo->refresh()->github_installation_id)->toBe($expected)->and($repo->github_full_name)->toBe('new-owner/widgets');
})->with([
    'a person to the company' => [7, 42, 50, null],
    'the company to a person on Yak' => [null, 7, 101, 7],
    'the company to a stranger' => [null, 8, 666, null],
    'a person to a stranger' => [7, 8, 666, 7],
]);

it('does nothing for an account that installed the app and has no repository on Yak', function (int $installationId, string $fullName, bool $isHandled) {
    config()->set('yak.channels.github.installation_id', 42);
    Repository::factory()->create(['slug' => 'jane/widgets', 'github_repo_id' => 555, 'github_full_name' => 'jane/widgets', 'github_installation_id' => 7]);

    $response = postGitHubEvent([...pullRequestOpenedPayload($fullName, $fullName === 'jane/widgets' ? 555 : 666), 'installation' => ['id' => $installationId]], 'pull_request')->assertOk();

    if ($isHandled) {
        Bus::assertDispatched(RefreshPullRequestMergeabilityJob::class);
    } else {
        Bus::assertNothingDispatched();
        $response->assertJsonPath('skipped', 'account not on Yak');
    }
})->with(['a stranger' => [8, 'stranger/widgets', false], 'a personal repository on Yak' => [7, 'jane/widgets', true], 'the company' => [42, 'acme/new', true]]);

it('ignores repository events other than renamed and transferred', function () {
    $repo = Repository::factory()->create([
        'slug' => 'acme/api',
        'github_repo_id' => 555,
        'github_full_name' => 'acme/api',
    ]);

    postGitHubEvent([
        'action' => 'edited',
        'repository' => [
            'id' => 555,
            'name' => 'api',
            'full_name' => 'acme/renamed-behind-our-back',
            'clone_url' => 'https://github.com/acme/renamed-behind-our-back.git',
        ],
    ], 'repository')->assertOk();

    expect($repo->refresh()->github_full_name)->toBe('acme/api');
});

it('falls back to the slug when no GitHub name has been recorded', function () {
    $repo = Repository::factory()->create([
        'slug' => 'acme/api',
        'github_full_name' => null,
    ]);

    expect($repo->github_full_name)->toBe('acme/api');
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
