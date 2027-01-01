<?php

use App\DataTransferObjects\TemplateSnapshotRef;

it('formats a snapshot name with a safe slug', function (string $slug, int $version, string $name) {
    expect((new TemplateSnapshotRef($slug, $version))->name())->toBe($name);
})->with([
    ['example-repo', 5, 'yak-tpl-example-repo/ready-v5'],
    ['Acme/acme', 1, 'yak-tpl-acme-acme/ready-v1'],
    ['Acme Corp/My_Repo.v2', 3, 'yak-tpl-acme-corp-my-repo-v2/ready-v3'],
]);

it('parses a snapshot name, taking the last slash as the separator', function (string $name, string $slug, int $version) {
    $ref = TemplateSnapshotRef::parse($name);

    expect($ref?->repoSlug)->toBe($slug)
        ->and($ref->version)->toBe($version);
})->with([
    ['yak-tpl-example-repo/ready-v7', 'example-repo', 7],
    ['yak-tpl-example-org/example-repo/ready-v3', 'example-org/example-repo', 3],
]);

it('returns null on malformed names', function (string $name) {
    expect(TemplateSnapshotRef::parse($name))->toBeNull();
})->with(['yak-tpl-foo/ready', 'random-string', 'yak-tpl-foo/ready-vABC']);
