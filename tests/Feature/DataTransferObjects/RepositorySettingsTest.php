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

it('takes each key from the file and falls back to the database per key', function () {
    $repository = Repository::factory()->make([
        'public_site_url' => 'https://db.example', 'pr_review_enabled' => true,
        'pr_review_policy' => ['mode' => 'enforce', 'allowed_paths' => ['db/**'], 'required_checks' => [['name' => 'ci', 'app_id' => 7]]],
    ]);

    $settings = yakSettingsWith($repository, ['config.yml' => "version: 1\nreview:\n  enabled: false\n  approval:\n    mode: shadow\n    required_checks: [ tests ]\n"]);

    expect($settings->publicSiteUrl())->toBe('https://db.example')
        ->and($settings->reviewEnabled())->toBeFalse()
        ->and($settings->largeChangeLines())->toBe((int) config('yak.large_change_threshold'))
        // The approval block of the file never changes who may approve.
        ->and($settings->reviewPolicy())->toBe($repository->reviewPolicy());
});

it('turns deep review on or off', function (bool $column, string $review, bool $expected) {
    $repository = Repository::factory()->make(['pr_review_deep_enabled' => $column]);

    expect(yakSettingsWith($repository, ['config.yml' => "version: 1\n{$review}"])->deepReviewEnabled())->toBe($expected);
})->with([
    'the file key over an off column' => [false, "review:\n  deep:\n    enabled: true\n", true],
    'the file key over an on column' => [true, "review:\n  deep:\n    enabled: false\n", false],
    'the column without a file key' => [true, '', true],
]);

it('picks the comment style', function (?string $column, string $review, string $expected) {
    $repository = Repository::factory()->make($column === null ? [] : ['pr_review_comment_style' => $column]);

    expect(yakSettingsWith($repository, ['config.yml' => "version: 1\n{$review}"])->reviewCommentStyle())->toBe($expected);
})->with([
    'the file key over the column' => ['plain', "review:\n  comment_style: labels\n", 'labels'],
    'the file key alone' => [null, "review:\n  comment_style: plain\n", 'plain'],
    'the column without a file key' => ['plain', '', 'plain'],
]);

it('has deep review off and the labels comment style by default', function () {
    $settings = yakSettingsWith(Repository::factory()->make(), []);

    expect($settings->deepReviewEnabled())->toBeFalse()
        ->and($settings->reviewCommentStyle())->toBe('labels');
});

it('reads the agent instructions, the preview manifest and the preview script from files', function () {
    $settings = yakSettingsWith(Repository::factory()->make(['agent_instructions' => 'db', 'preview_manifest' => ['port' => 1]]), [
        'AGENTS.md' => "# Rules\n", 'preview.yml' => "port: 80\nhealth_probe_path: /up\n", 'preview.sh' => "make\n",
    ]);

    expect($settings->agentInstructions())->toBe('# Rules')
        ->and($settings->previewManifest()['port'])->toBe(80)
        ->and($settings->hasPreviewScript())->toBeTrue();
});

it('reports a preview script whenever its data is present, also with an error', function () {
    $file = new ConfigFile('preview.sh', 'make', 'make', str_repeat('a', 40), 'preview.sh: broken', str_repeat('b', 40), null);
    $snapshot = new ConfigSnapshot('read', str_repeat('b', 40), now()->toImmutable(), null, ['preview.sh' => $file]);

    expect((new RepositorySettings(Repository::factory()->make(), $snapshot))->hasPreviewScript())->toBeTrue();
});
