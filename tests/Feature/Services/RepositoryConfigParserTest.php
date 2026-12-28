<?php

use App\Services\RepositoryConfigParser;

function parseYak(string $file, string $content): array
{
    return (new RepositoryConfigParser)->parse($file, $content);
}

function fullYakConfig(): string
{
    return <<<'YAML'
version: 1
description: Geocoding API, customer dashboard and billing
ci: github_actions
walkthrough:
  public_site_url: https://dash.geocod.io
pull_requests:
  large_change_lines: 200
co_owner_gate:
  mode: enforce
review:
  enabled: true
  exclude_paths: [ "public/build/**", "*.min.js" ]
  approval:
    mode: shadow
    allowed_paths: [ "resources/views/docs/**" ]
    blocked_paths: [ "app/Billing/**" ]
    required_checks: [ tests, phpstan ]
    max_files: 5
    max_lines: 150
    max_risk_score: 30
    min_confidence: 80
YAML;
}

it('accepts the full config.yml from the approved mock', function () {
    $result = parseYak('config.yml', fullYakConfig());

    expect($result['errors'])->toBe([])
        ->and($result['data']['review']['approval']['required_checks'])->toBe(['tests', 'phpstan'])
        ->and($result['data']['co_owner_gate']['mode'])->toBe('enforce');
});

it('accepts a config.yml with only a version', function () {
    expect(parseYak('config.yml', "version: 1\n")['errors'])->toBe([]);
});

it('accepts destroy_after_hours as a positive integer', function () {
    $result = parseYak('config.yml', "version: 1\ndestroy_after_hours: 48\n");

    expect($result['errors'])->toBe([])
        ->and($result['data']['destroy_after_hours'])->toBe(48);
});

it('rejects invalid config.yml values', function (string $yaml, string $expectedKey) {
    $result = parseYak('config.yml', $yaml);

    expect($result['data'])->toBeNull()
        ->and(collect($result['errors'])->contains(fn (string $error): bool => str_starts_with($error, "{$expectedKey}: ")))->toBeTrue();
})->with([
    'unknown top-level key' => ["version: 1\nreveiw: {}\n", 'reveiw'],
    'unknown nested key' => ["version: 1\nreview:\n  enabeld: true\n", 'review.enabeld'],
    'missing version' => ["ci: none\n", 'version'],
    'wrong version' => ["version: 2\n", 'version'],
    'destroy_after_hours zero' => ["version: 1\ndestroy_after_hours: 0\n", 'destroy_after_hours'],
    'destroy_after_hours string' => ["version: 1\ndestroy_after_hours: soon\n", 'destroy_after_hours'],
    'bad ci' => ["version: 1\nci: jenkins\n", 'ci'],
    'empty required check name' => ["version: 1\nreview:\n  approval:\n    mode: shadow\n    required_checks: ['']\n", 'review.approval.required_checks.0'],
    'max_lines over limit' => ["version: 1\nreview:\n  approval:\n    mode: shadow\n    max_lines: 8000\n", 'review.approval.max_lines'],
    'min_confidence under limit' => ["version: 1\nreview:\n  approval:\n    mode: shadow\n    min_confidence: 50\n", 'review.approval.min_confidence'],
    'bad comment style' => ["version: 1\nreview:\n  comment_style: fancy\n", 'review.comment_style'],
    'bad gate mode' => ["version: 1\nco_owner_gate:\n  mode: shadow\n", 'co_owner_gate.mode'],
    'bad url' => ["version: 1\nwalkthrough:\n  public_site_url: not-a-url\n", 'walkthrough.public_site_url'],
    'exclude path with spaces' => ["version: 1\nreview:\n  exclude_paths: [ \"a b/**\" ]\n", 'review.exclude_paths.0'],
    'empty allowed path' => ["version: 1\nreview:\n  approval:\n    mode: shadow\n    allowed_paths: [ \"\" ]\n", 'review.approval.allowed_paths.0'],
    'exclude path with a trailing newline' => ["version: 1\nreview:\n  exclude_paths: [ \"a/**\\n\" ]\n", 'review.exclude_paths.0'],
    'path glob with spaces' => ["version: 1\nreview:\n  approval:\n    mode: shadow\n    allowed_paths: [ \"a b/**\" ]\n", 'review.approval.allowed_paths.0'],
]);

it('accepts both review comment styles', function (string $style) {
    expect(parseYak('config.yml', "version: 1\nreview:\n  comment_style: {$style}\n")['errors'])->toBe([]);
})->with(['labels', 'plain']);

it('accepts the refresh map', function () {
    expect(parseYak('config.yml', "version: 1\nrefresh:\n  \"composer.lock\": composer install\n")['errors'])->toBe([]);
});

it('names a nested unknown key', function () {
    $errors = parseYak('config.yml', "version: 1\nreview:\n  enabeld: true\n  approval:\n    mode: shadow\n    max_file: 3\n")['errors'];

    expect($errors)->toBe(['review.enabeld: unknown key', 'review.approval.max_file: unknown key']);
});

it('rejects a risk profile without version 2', function (string $yaml) {
    $errors = parseYak('risk-profile.yml', $yaml)['errors'];

    expect(implode("\n", $errors))->toContain('version: The version must be 2.');
})->with([
    'version 1 with areas' => ["version: 1\nareas:\n  - name: A\n    paths: [ \"a/**\" ]\n    symbols: []\n    risk: low\n    rationale: r\n    evidence: [ x ]\nunknowns: []\n"],
    'no version' => ["concerns:\n  - name: Billing\n    approval: always_human\n    description: Money moves here.\n"],
]);

it('rejects files that are not a YAML mapping', function (string $content) {
    $result = parseYak('config.yml', $content);

    expect($result['data'])->toBeNull()
        ->and($result['errors'])->toContain('config.yml: must be a YAML mapping');
})->with(['empty file' => [''], 'list' => ["- a\n- b\n"], 'scalar' => ["hello\n"]]);

it('reports YAML syntax errors', function () {
    $result = parseYak('config.yml', "version: 1\n  bad: [\n");

    expect($result['data'])->toBeNull()
        ->and($result['errors'][0])->toStartWith('config.yml: ');
});

it('rejects files over 1 MiB without parsing them', function () {
    $result = parseYak('config.yml', 'version: 1' . str_repeat(' ', 1048577));

    expect($result['errors'])->toBe(['config.yml: must be at most 1 MiB']);
});

it('validates preview.yml like the manifest form', function () {
    expect(parseYak('preview.yml', "port: 80\nhealth_probe_path: /up\ncold_start: docker compose up -d\n")['errors'])->toBe([])
        ->and(parseYak('preview.yml', "port: 70000\nhealth_probe_path: up\n")['errors'])->toHaveCount(2)
        ->and(parseYak('preview.yml', "port: 80\nhealth_probe_path: /up\nimage: php\n")['errors'])->toContain('image: unknown key');
});

it('validates risk-profile.yml concerns and unique names', function () {
    $concern = "  - name: Billing\n    approval: always_human\n    description: Money moves here.\n";

    expect(parseYak('risk-profile.yml', "version: 2\nconcerns:\n{$concern}")['errors'])->toBe([])
        ->and(implode("\n", parseYak('risk-profile.yml', "version: 2\nconcerns:\n{$concern}{$concern}")['errors']))->toContain('concerns.1.name: ')
        ->and(parseYak('risk-profile.yml', "version: 2\nconcerns: []\n")['errors'])->toBe([])
        ->and(implode("\n", parseYak('risk-profile.yml', "version: 2\nareas: []\nconcerns: []\n")['errors']))->toContain('areas: unknown key');
});

it('limits AGENTS.md to 10000 characters and passes preview.sh through', function () {
    expect(parseYak('AGENTS.md', '# Rules')['data'])->toBe('# Rules')
        ->and(parseYak('AGENTS.md', str_repeat('a', 10001))['errors'])->toBe(['AGENTS.md: must be at most 10000 characters'])
        ->and(parseYak('preview.sh', "#!/bin/sh\nmake\n")['data'])->toBe("#!/bin/sh\nmake\n");
});

it('caps the error list and counts the rest', function () {
    $yaml = "version: 1\n" . implode('', array_map(fn (int $index): string => "unknown_{$index}: 1\n", range(1, 5000)));

    $errors = parseYak('config.yml', $yaml)['errors'];

    expect($errors)->toHaveCount(RepositoryConfigParser::MAX_ERRORS + 1)
        ->and(end($errors))->toBe('… and 4900 more errors');
});

it('accepts a mac setup command', function () {
    $result = parseYak('config.yml', "version: 1\nmac: {setup: \"brew install xcodegen\"}\n");

    expect($result['errors'])->toBe([])
        ->and($result['data']['mac']['setup'])->toBe('brew install xcodegen');
});

it('rejects an empty or too long mac setup and other mac keys', function (string $mac, string $expectedKey) {
    $errors = parseYak('config.yml', "version: 1\nmac: {$mac}\n")['errors'];

    expect(collect($errors)->contains(fn (string $error): bool => str_starts_with($error, "{$expectedKey}: ")))->toBeTrue();
})->with([
    'empty' => ['{setup: ""}', 'mac.setup'],
    'too long' => ['{setup: ' . str_repeat('a', 2001) . '}', 'mac.setup'],
    'unknown key' => ['{image: x}', 'mac.image'],
    'not a mapping' => ['xcode', 'mac'],
]);
