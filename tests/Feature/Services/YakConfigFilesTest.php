<?php

use App\DataTransferObjects\ConfigSnapshot;
use App\Models\Repository;
use App\Services\YakConfigFiles;

it('round trips every moved setting through fakeYakFiles', function () {
    $repository = Repository::factory()->create([
        'description' => 'Billing API', 'ci_system' => 'drone', 'public_site_url' => 'https://acme.test',
        'pr_review_enabled' => true, 'pr_review_path_excludes' => ['docs/**', '*.lock'],
        'agent_instructions' => "Use tabs.\nRun tests.",
        'preview_manifest' => ['port' => 8080, 'health_probe_path' => '/up'],
        'pr_review_policy' => [
            'mode' => 'shadow', 'allowed_paths' => ['docs/**'], 'blocked_paths' => ['app/Billing/**'],
            'required_checks' => [['name' => 'tests', 'app_id' => 7]],
            'required_statuses' => [['name' => 'drone', 'creator_id' => 3]],
            'max_files' => 4, 'max_lines' => 120, 'max_risk_score' => 20, 'min_confidence' => 90,
        ],
    ]);
    $expectedPolicy = $repository->reviewPolicy();

    $result = app(YakConfigFiles::class)->forMigration($repository, ConfigSnapshot::unavailable());
    expect(array_keys($result['files']))->toEqualCanonicalizing(
        ['.yak/config.yml', '.yak/preview.yml', '.yak/AGENTS.md'],
    );
    fakeYakFiles(collect($result['files'])->mapWithKeys(fn ($content, $path) => [basename($path) => $content])->all());

    $settings = $repository->fresh()->settings();
    expect($settings->ciSystem())->toBe('drone')
        ->and($settings->description())->toBe('Billing API')
        ->and($settings->publicSiteUrl())->toBe('https://acme.test')
        ->and($settings->reviewEnabled())->toBeTrue()
        ->and($settings->reviewPathExcludes())->toBe(['docs/**', '*.lock'])
        ->and($settings->agentInstructions())->toBe("Use tabs.\nRun tests.")
        ->and($settings->previewManifest())->toBe(['port' => 8080, 'health_probe_path' => '/up'])
        ->and($settings->largeChangeLines())->toBe((int) config('yak.large_change_threshold'));

    expect($settings->reviewPolicy())->toBe($expectedPolicy)
        ->and($result['files']['.yak/config.yml'])->not->toContain('approval')
        ->and($result['checksLostAppPin'])->toBe(['tests', 'drone'])
        ->and($result['files'])->not->toHaveKey('.yak/risk-profile.yml');
});

it('starts every YAML file with the schema header', function () {
    $repository = Repository::factory()->create(['preview_manifest' => ['port' => 80, 'health_probe_path' => '/']]);
    $generator = app(YakConfigFiles::class);
    $files = $generator->forMigration($repository, ConfigSnapshot::unavailable())['files'] + ['.yak/risk-profile.yml' => $generator->concerns([['name' => 'Billing', 'approval' => 'always_human', 'description' => 'Money moves here.']])];

    foreach ($files as $path => $content) {
        expect($content)->toStartWith('# yaml-language-server: $schema=https://');
    }
});

it('produces only config.yml when nothing else is set', function () {
    $repository = Repository::factory()->create(['agent_instructions' => null, 'preview_manifest' => null]);

    $result = app(YakConfigFiles::class)->forMigration($repository, ConfigSnapshot::unavailable());

    expect(array_keys($result['files']))->toBe(['.yak/config.yml'])
        ->and($result['checksLostAppPin'])->toBe([])
        ->and($result['files']['.yak/config.yml'])->not->toContain('approval')->not->toContain('pull_requests');
});

it('builds setup files from a manifest', function () {
    $repository = Repository::factory()->create(['description' => 'Thing', 'ci_system' => 'github_actions']);

    $files = app(YakConfigFiles::class)->forSetup($repository, ['port' => 3000, 'health_probe_path' => '/health']);

    expect(array_keys($files))->toBe(['.yak/config.yml', '.yak/preview.yml'])
        ->and($files['.yak/config.yml'])->toContain('ci: github_actions');
});

it('refuses to render a file the parser rejects', function () {
    $repository = Repository::factory()->create(['ci_system' => 'bogus']);

    expect(fn () => app(YakConfigFiles::class)->forMigration($repository, ConfigSnapshot::unavailable()))->toThrow(RuntimeException::class);
});

it('writes empty lists as YAML sequences', function () {
    $repository = Repository::factory()->create([
        'pr_review_enabled' => true, 'pr_review_path_excludes' => [],
        'pr_review_policy' => ['mode' => 'shadow', 'allowed_paths' => [], 'blocked_paths' => [], 'required_checks' => [], 'required_statuses' => []],
    ]);

    $files = app(YakConfigFiles::class)->forMigration($repository, ConfigSnapshot::unavailable())['files'];

    foreach ($files as $content) {
        expect($content)->toContain('[]')->not->toContain('{}');
    }
    fakeYakFiles(collect($files)->mapWithKeys(fn ($content, $path) => [basename($path) => $content])->all());
    expect($repository->settings()->reviewPathExcludes())->toBe([]);
});

it('omits exclude_paths when null and writes an empty list when empty', function () {
    $generator = app(YakConfigFiles::class);
    $unset = Repository::factory()->create(['pr_review_path_excludes' => null]);
    $empty = Repository::factory()->create(['pr_review_path_excludes' => []]);

    expect($generator->forMigration($unset, ConfigSnapshot::unavailable())['files']['.yak/config.yml'])->not->toContain('exclude_paths')
        ->and($generator->forMigration($empty, ConfigSnapshot::unavailable())['files']['.yak/config.yml'])->toContain('exclude_paths: []');
});

it('never writes a risk-profile.yml during migration', function () {
    $repository = Repository::factory()->create();

    expect(array_keys(app(YakConfigFiles::class)->forMigration($repository, ConfigSnapshot::unavailable())['files']))->not->toContain('.yak/risk-profile.yml');
});
