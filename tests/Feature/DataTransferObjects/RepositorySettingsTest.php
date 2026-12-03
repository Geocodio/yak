<?php

use App\DataTransferObjects\ConfigFile;
use App\DataTransferObjects\ConfigSnapshot;
use App\DataTransferObjects\RepositorySettings;
use App\Models\Repository;
use App\Services\RepositoryConfigParser;

function yakSettingsWith(Repository $repository, array $files): RepositorySettings
{
    $parsed = [];
    foreach ($files as $name => $content) {
        $parsed[$name] = new ConfigFile($name, (new RepositoryConfigParser)->parse($name, $content)['data'], $content, str_repeat('a', 40), null, null, null);
    }

    return new RepositorySettings($repository, new ConfigSnapshot('read', str_repeat('a', 40), now()->toImmutable(), null, $parsed));
}

it('ignores the review approval block in the file and keeps the database policy', function () {
    $repository = Repository::factory()->make(['pr_review_policy' => [
        'mode' => 'enforce', 'allowed_paths' => ['db/**'],
        'required_checks' => [['name' => 'ci', 'app_id' => 7]],
    ]]);

    $policy = yakSettingsWith($repository, ['config.yml' => "version: 1\nreview:\n  approval:\n    mode: shadow\n    required_checks: [ tests ]\n"])->reviewPolicy();

    expect($policy)->toBe($repository->reviewPolicy());
});

it('falls back per key to the database', function () {
    $repository = Repository::factory()->make(['public_site_url' => 'https://db.example', 'pr_review_enabled' => true]);

    $settings = yakSettingsWith($repository, ['config.yml' => "version: 1\nreview:\n  enabled: false\n"]);

    expect($settings->publicSiteUrl())->toBe('https://db.example')
        ->and($settings->reviewEnabled())->toBeFalse()
        ->and($settings->largeChangeLines())->toBe((int) config('yak.large_change_threshold'));
});

it('has deep review off by default', function () {
    expect(yakSettingsWith(Repository::factory()->make(), [])->deepReviewEnabled())->toBeFalse();
});

it('the config file key turns deep review on over the column', function () {
    $repository = Repository::factory()->make(['pr_review_deep_enabled' => false]);

    expect(yakSettingsWith($repository, ['config.yml' => "version: 1\nreview:\n  deep:\n    enabled: true\n"])->deepReviewEnabled())->toBeTrue();
});

it('the file key can turn deep review off over the column', function () {
    $repository = Repository::factory()->make(['pr_review_deep_enabled' => true]);

    expect(yakSettingsWith($repository, ['config.yml' => "version: 1\nreview:\n  deep:\n    enabled: false\n"])->deepReviewEnabled())->toBeFalse();
});

it('the column turns deep review on when the file has no key', function () {
    $repository = Repository::factory()->make(['pr_review_deep_enabled' => true]);

    expect(yakSettingsWith($repository, ['config.yml' => "version: 1\n"])->deepReviewEnabled())->toBeTrue();
});

it('builds a stable risk profile version from the file content', function () {
    $content = "version: 1\nareas:\n  - name: Billing\n    risk: critical\n    paths: [ \"app/Billing/**\" ]\n    symbols: []\n    rationale: Charges cards.\n    evidence: [ \"x\" ]\n";
    $profile = yakSettingsWith(Repository::factory()->make(['slug' => 'acme/api']), ['risk-profile.yml' => $content])->riskProfile();

    expect($profile['version'])->toBe(hash('sha256', $content))
        ->and($profile['unknowns'])->toBe([])
        ->and($profile['areas'][0]['name'])->toBe('Billing');
});

it('reads AGENTS.md and the preview manifest from files', function () {
    $settings = yakSettingsWith(Repository::factory()->make(['agent_instructions' => 'db', 'preview_manifest' => ['port' => 1]]), [
        'AGENTS.md' => "# Rules\n", 'preview.yml' => "port: 80\nhealth_probe_path: /up\n", 'preview.sh' => "make\n",
    ]);

    expect($settings->agentInstructions())->toBe('# Rules')
        ->and($settings->previewManifest()['port'])->toBe(80)
        ->and($settings->hasPreviewScript())->toBeTrue();
});

it('reports a preview script whenever its data is present', function () {
    $repository = Repository::factory()->make();
    $file = new ConfigFile('preview.sh', 'make', 'make', str_repeat('a', 40), 'preview.sh: broken', str_repeat('b', 40), null);
    $snapshot = new ConfigSnapshot('read', str_repeat('b', 40), now()->toImmutable(), null, ['preview.sh' => $file]);

    expect((new RepositorySettings($repository, $snapshot))->hasPreviewScript())->toBeTrue();
});

it('has the labels comment style by default', function () {
    expect(yakSettingsWith(Repository::factory()->make(), [])->reviewCommentStyle())->toBe('labels');
});

it('the config file key wins over the column for the comment style', function () {
    $repository = Repository::factory()->make(['pr_review_comment_style' => 'plain']);

    expect(yakSettingsWith($repository, ['config.yml' => "version: 1\nreview:\n  comment_style: labels\n"])->reviewCommentStyle())->toBe('labels')
        ->and(yakSettingsWith(Repository::factory()->make(), ['config.yml' => "version: 1\nreview:\n  comment_style: plain\n"])->reviewCommentStyle())->toBe('plain');
});

it('the column sets the comment style when the file has no key', function () {
    $repository = Repository::factory()->make(['pr_review_comment_style' => 'plain']);

    expect(yakSettingsWith($repository, ['config.yml' => "version: 1\n"])->reviewCommentStyle())->toBe('plain');
});
