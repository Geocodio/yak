<?php

use App\DataTransferObjects\ConfigFile;
use App\DataTransferObjects\ConfigSnapshot;
use App\DataTransferObjects\RepositorySettings;
use App\Models\Repository;
use App\Services\RepositoryConfigParser;
use App\Services\YakConfigFiles;

function concernsSettings(string $content): RepositorySettings
{
    $parsed = (new RepositoryConfigParser)->parse('risk-profile.yml', $content)['data'];
    $file = new ConfigFile('risk-profile.yml', $parsed, $content, str_repeat('a', 40), null, null, null);

    return new RepositorySettings(Repository::factory()->make(), new ConfigSnapshot('read', str_repeat('a', 40), now()->toImmutable(), null, ['risk-profile.yml' => $file]));
}

function concernsErrors(string $yaml): array
{
    return (new RepositoryConfigParser)->parse('risk-profile.yml', $yaml)['errors'];
}

it('returns the concerns of a version 2 file, which render back to the same list', function () {
    $settings = concernsSettings(concernsYaml());

    expect($settings->concerns())->toHaveCount(2)
        ->and($settings->concerns()[1]['approval'])->toBe('when_tested')
        ->and($settings->concernsVersion())->toBe(hash('sha256', concernsYaml()))
        ->and(concernsSettings(app(YakConfigFiles::class)->concerns($settings->concerns()))->concerns())->toBe($settings->concerns());
});

it('tells an empty concerns list from a version 1 file without one', function () {
    $empty = concernsSettings("version: 2\nconcerns: []\n");
    $first = concernsSettings("version: 1\nareas: []\n");

    expect($empty->concerns())->toBe([])
        ->and($first->concerns())->toBeNull()
        ->and($first->concernsVersion())->toBeNull();
});

it('rejects invalid concerns', function (string $yaml) {
    expect(concernsErrors($yaml))->not->toBeEmpty();
})->with([
    'extra key' => ["version: 2\nconcerns:\n  - {name: A, approval: always_human, description: d, risk: high}\n"],
    'missing approval' => ["version: 2\nconcerns:\n  - {name: A, description: d}\n"],
    'unknown approval' => ["version: 2\nconcerns:\n  - {name: A, approval: never, description: d}\n"],
    'duplicate names' => ["version: 2\nconcerns:\n  - {name: A, approval: always_human, description: d}\n  - {name: A, approval: when_tested, description: d}\n"],
    'areas in version 2' => ["version: 2\nconcerns: []\nareas: []\n"],
    'version 1' => ["version: 1\nconcerns: []\n"],
    'no version' => ["concerns: []\n"],
    'missing concerns' => ["version: 2\n"],
]);
