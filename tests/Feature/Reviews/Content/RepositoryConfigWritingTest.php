<?php

use App\DataTransferObjects\ConfigSnapshot;
use App\Models\Repository;
use App\Services\ConfigPullRequests;
use App\Services\YakConfigFiles;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/** GitHub for acme/api; `$pulls` holds the open pull request of each branch. */
function reviewsG5GitHub(array $pulls = [], int $createRefStatus = 201): void
{
    configureFakeGitHubApp();
    $github = 'api.github.com/repos/acme/api';

    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response(['token' => 't', 'expires_at' => now()->addHour()->toIso8601String()]),
        "{$github}/branches/main" => Http::response(['commit' => ['sha' => 'base', 'commit' => ['tree' => ['sha' => 'tree']]]]),
        "{$github}/git/blobs" => Http::response(['sha' => 'blob'], 201),
        "{$github}/git/trees" => Http::response(['sha' => 'tree2'], 201),
        "{$github}/compare/*" => Http::response(['commits' => []]),
        "{$github}/git/commits" => Http::response(['sha' => 'commit'], 201),
        "{$github}/git/refs" => Http::response($createRefStatus === 201 ? ['ref' => 'x'] : ['message' => 'Reference already exists'], $createRefStatus),
        "{$github}/git/refs/heads/*" => Http::response(['ref' => 'x']),
        "{$github}/pulls?*" => function (Request $request) use ($pulls) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $pull = $pulls[substr($query['head'], strlen('acme:'))] ?? null;

            return Http::response($pull === null ? [] : [['number' => $pull, 'title' => "PR {$pull}", 'html_url' => "https://github.com/acme/api/pull/{$pull}"]]);
        },
        "{$github}/pulls" => Http::response(['number' => 12, 'html_url' => 'https://github.com/acme/api/pull/12'], 201),
        "{$github}/pulls/9" => Http::response(['number' => 9]),
        "{$github}/issues/12/labels" => Http::response([]),
    ]);
}

function reviewsG5Repository(): Repository
{
    return Repository::factory()->create(['github_full_name' => 'acme/api', 'default_branch' => 'main']);
}

function reviewsG5Open(bool $updateExisting = false): array
{
    return app(ConfigPullRequests::class)->open(reviewsG5Repository(), 'yak/setup-config', ['.yak/config.yml' => "version: 1\n"], 'Add .yak/', 'New body', 'Add .yak/', $updateExisting);
}

it('opens a labelled pull request on the default branch, over a branch left from before', function (): void {
    reviewsG5GitHub(createRefStatus: 422);

    expect(reviewsG5Open())->toBe(['number' => 12, 'url' => 'https://github.com/acme/api/pull/12', 'created' => true]);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'PATCH' && str_contains($request->url(), '/git/refs/heads/') && $request['force'] === true);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/pulls')
        && $request['head'] === 'yak/setup-config' && $request['base'] === 'main' && $request['title'] === 'Add .yak/');
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/issues/12/labels') && $request['labels'] === ['yak']);
});

it('writes nothing when the branch already has a pull request, and finds it', function (): void {
    reviewsG5GitHub(['yak/setup-config' => 9]);

    expect(reviewsG5Open())->toBe(['number' => 9, 'url' => 'https://github.com/acme/api/pull/9', 'created' => false])
        ->and(app(ConfigPullRequests::class)->openPullRequest(reviewsG5Repository()))->toBe(['number' => 9, 'title' => 'PR 9', 'url' => 'https://github.com/acme/api/pull/9']);
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/git/') || ($request->method() !== 'GET' && str_contains($request->url(), '/pulls')));
});

it('commits again and rewrites the body of an open pull request when asked to update it', function (): void {
    reviewsG5GitHub(['yak/setup-config' => 9]);

    expect(reviewsG5Open(updateExisting: true))->toBe(['number' => 9, 'url' => 'https://github.com/acme/api/pull/9', 'created' => false]);
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/git/commits'));
    Http::assertSent(fn (Request $request): bool => $request->method() === 'PATCH' && str_ends_with($request->url(), '/pulls/9') && $request['body'] === 'New body');
    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/pulls'));
});

it('looks for the migration pull request first, and refuses without a GitHub app', function (): void {
    reviewsG5GitHub(['yak/config-migration' => 5, 'yak/setup-config' => 9]);

    expect(app(ConfigPullRequests::class)->openPullRequest(reviewsG5Repository())['number'])->toBe(5);

    config()->set('yak.channels.github.installation_id', 0);

    expect(fn () => reviewsG5Open())->toThrow(RuntimeException::class, 'GitHub App is not configured');
});

it('moves every setting of the database into files that read back the same', function (): void {
    $repository = Repository::factory()->create([
        'description' => 'Billing API', 'ci_system' => 'drone', 'public_site_url' => 'https://acme.test',
        'pr_review_enabled' => true, 'pr_review_path_excludes' => ['docs/**', '*.lock'],
        'agent_instructions' => "Use tabs.\nRun tests.",
        'preview_manifest' => ['port' => 8080, 'health_probe_path' => '/up'],
        'pr_review_policy' => [
            'mode' => 'shadow', 'allowed_paths' => ['docs/**'], 'blocked_paths' => ['app/Billing/**'],
            'required_checks' => [['name' => 'tests', 'app_id' => 7], ['name' => 'lint']],
            'required_statuses' => [['name' => 'drone', 'creator_id' => 3]],
            'max_files' => 4, 'max_lines' => 120, 'max_risk_score' => 20, 'min_confidence' => 90,
        ],
    ]);
    $expectedPolicy = $repository->reviewPolicy();

    $result = app(YakConfigFiles::class)->forMigration($repository, ConfigSnapshot::unavailable());

    expect(array_keys($result['files']))->toEqualCanonicalizing(['.yak/config.yml', '.yak/preview.yml', '.yak/AGENTS.md'])
        ->and($result['checksLostAppPin'])->toBe(['tests', 'drone'])
        ->and($result['files']['.yak/config.yml'])->not->toContain('approval');
    foreach (['.yak/config.yml', '.yak/preview.yml'] as $path) {
        expect($result['files'][$path])->toStartWith('# yaml-language-server: $schema=https://');
    }

    fakeYakFiles(collect($result['files'])->mapWithKeys(fn ($content, $path) => [basename($path) => $content])->all());
    $settings = $repository->fresh()->settings();

    expect([$settings->ciSystem(), $settings->description(), $settings->publicSiteUrl(), $settings->reviewEnabled(), $settings->reviewPathExcludes(), $settings->agentInstructions(), $settings->previewManifest()])
        ->toBe(['drone', 'Billing API', 'https://acme.test', true, ['docs/**', '*.lock'], "Use tabs.\nRun tests.", ['port' => 8080, 'health_probe_path' => '/up']])
        ->and($settings->largeChangeLines())->toBe((int) config('yak.large_change_threshold'))
        ->and($settings->reviewPolicy())->toBe($expectedPolicy);
});

it('writes only what is set, keeps empty lists as lists and refuses a file it could not read', function (): void {
    $migrate = fn (array $attributes): array => app(YakConfigFiles::class)->forMigration(Repository::factory()->create($attributes + ['agent_instructions' => null, 'preview_manifest' => null]), ConfigSnapshot::unavailable());

    $bare = $migrate(['description' => null, 'public_site_url' => null, 'pr_review_path_excludes' => null]);

    expect(array_keys($bare['files']))->toBe(['.yak/config.yml'])
        ->and($bare['checksLostAppPin'])->toBe([])
        ->and($bare['files']['.yak/config.yml'])->not->toContain('approval')->not->toContain('pull_requests')->not->toContain('exclude_paths')->not->toContain('description:')->not->toContain('walkthrough')
        ->and($migrate(['pr_review_path_excludes' => []])['files']['.yak/config.yml'])->toContain('exclude_paths: []')->not->toContain('{}')
        ->and(fn () => $migrate(['ci_system' => 'bogus']))->toThrow(RuntimeException::class, 'Generated config.yml is invalid');
});

it('leaves an AGENTS.md that the repository has', function (): void {
    $repository = Repository::factory()->create(['agent_instructions' => 'Use tabs.', 'preview_manifest' => null]);
    fakeYakFiles(['AGENTS.md' => '# Own rules']);

    expect(array_keys(app(YakConfigFiles::class)->forMigration($repository, $repository->settings()->snapshot)['files']))->toBe(['.yak/config.yml']);
});

it('builds setup files from a manifest, a risk profile from concerns and edits the review rules', function (): void {
    $files = app(YakConfigFiles::class);
    $repository = Repository::factory()->create(['description' => 'Thing', 'ci_system' => 'github_actions']);
    $setup = $files->forSetup($repository, ['port' => 3000, 'health_probe_path' => '/health']);
    $concerns = $files->concerns([['name' => 'Billing', 'approval' => 'always_human', 'description' => 'Money moves here.']]);

    expect(array_keys($setup))->toBe(['.yak/config.yml', '.yak/preview.yml'])
        ->and($setup['.yak/config.yml'])->toContain('ci: github_actions', 'description: Thing')
        ->and($concerns)->toStartWith('# yaml-language-server: $schema=https://')->toContain('version: 2', 'name: Billing')
        ->and($files->withReviewExcludes(['version' => 1, 'review' => ['enabled' => true]], ['docs/**']))->toContain('enabled: true', 'docs/**')
        ->and($files->withReviewRule("# Rules\n", '- Be kind.'))->toBe("# Rules\n\n## Pull request reviews\n\n- Be kind.\n")
        ->and($files->withReviewRule("## Pull request reviews\n\n- Old.\n", '- New.'))->toBe("## Pull request reviews\n\n- New.\n- Old.\n")
        ->and($files->withoutReviewRule("# Rules\n\n## Pull request reviews\n\n- Be kind.\n", '- Be kind.'))->toBe("# Rules\n")
        ->and($files->withoutReviewRule("## Pull request reviews\n\n- A.\n- B.\n", '- A.'))->toBe("## Pull request reviews\n\n- B.\n");
});
