<?php

use App\Services\RepositoryConfigParser;

/** @return array{data: mixed, errors: list<string>} */
function reviewsG5Parse(string $content, string $file = 'config.yml'): array
{
    return (new RepositoryConfigParser)->parse($file, $content);
}

function reviewsG5Approval(string $line): string
{
    return "version: 1\nreview:\n  approval:\n    mode: shadow\n    {$line}\n";
}

it('accepts every setting of config.yml', function (): void {
    $full = <<<'YAML'
version: 1
description: Geocoding API
ci: github_actions
destroy_after_hours: 48
refresh:
  "composer.lock": composer install
walkthrough:
  public_site_url: https://dash.example.com
pull_requests:
  large_change_lines: 200
co_owner_gate:
  mode: enforce
review:
  enabled: true
  comment_style: labels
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
    $result = reviewsG5Parse($full);

    expect($result['errors'])->toBe([])
        ->and($result['data']['destroy_after_hours'])->toBe(48)
        ->and($result['data']['review']['approval']['required_checks'])->toBe(['tests', 'phpstan'])
        ->and($result['data']['co_owner_gate']['mode'])->toBe('enforce')
        ->and(reviewsG5Parse("version: 1\n")['errors'])->toBe([])
        ->and(reviewsG5Parse("version: 1\nreview:\n  comment_style: plain\n")['errors'])->toBe([]);
});

it('names the key of a value it refuses', function (): void {
    $cases = [
        'reveiw' => "version: 1\nreveiw: {}\n",
        'review.enabeld' => "version: 1\nreview:\n  enabeld: true\n",
        'version' => "ci: none\n",
        'destroy_after_hours' => "version: 1\ndestroy_after_hours: 0\n",
        'ci' => "version: 1\nci: jenkins\n",
        'review.approval.required_checks.0' => reviewsG5Approval("required_checks: ['']"),
        'review.approval.max_files' => reviewsG5Approval('max_files: 101'),
        'review.approval.max_lines' => reviewsG5Approval('max_lines: 8000'),
        'review.approval.max_risk_score' => reviewsG5Approval('max_risk_score: 31'),
        'review.approval.min_confidence' => reviewsG5Approval('min_confidence: 50'),
        'review.approval.mode' => "version: 1\nreview:\n  approval:\n    max_files: 2\n",
        'review.approval.allowed_paths.0' => reviewsG5Approval('allowed_paths: [ "a b/**" ]'),
        'review.approval.blocked_paths.0' => reviewsG5Approval('blocked_paths: [ "" ]'),
        'review.comment_style' => "version: 1\nreview:\n  comment_style: fancy\n",
        'review.exclude_paths.0' => "version: 1\nreview:\n  exclude_paths: [ \"a/**\\n\" ]\n",
        'review.exclude_paths.1' => "version: 1\nreview:\n  exclude_paths: [ \"a/**\", \"a b/**\" ]\n",
        'co_owner_gate.mode' => "version: 1\nco_owner_gate:\n  mode: shadow\n",
        'walkthrough.public_site_url' => "version: 1\nwalkthrough:\n  public_site_url: not-a-url\n",
    ];
    $accepted = [];

    foreach ($cases as $key => $yaml) {
        $result = reviewsG5Parse($yaml);

        if ($result['data'] !== null || array_filter($result['errors'], fn (string $error): bool => str_starts_with($error, "{$key}: ")) === []) {
            $accepted[$key] = $result['errors'];
        }
    }

    expect($accepted)->toBe([])
        ->and(reviewsG5Parse("version: 2\n")['errors'])->toHaveCount(1)
        ->and(reviewsG5Parse("version: 1\ndestroy_after_hours: soon\n")['data'])->toBeNull()
        ->and(reviewsG5Parse("version: 1\nreview:\n  enabeld: true\n  approval:\n    mode: shadow\n    max_file: 3\n")['errors'])
        ->toBe(['review.enabeld: unknown key', 'review.approval.max_file: unknown key']);
});

it('refuses a file that is no YAML mapping, is broken or is larger than 1 MiB', function (): void {
    foreach (['', "- a\n- b\n", "hello\n", "{}\n"] as $content) {
        expect(reviewsG5Parse($content))->toBe(['data' => null, 'errors' => ['config.yml: must be a YAML mapping']]);
    }

    expect(reviewsG5Parse("version: 1\n  bad: [\n")['errors'][0])->toStartWith('config.yml: ')
        ->and(reviewsG5Parse('version: 1' . str_repeat(' ', RepositoryConfigParser::MAX_BYTES))['errors'])->toBe(['config.yml: must be at most 1 MiB']);
});

it('checks preview.yml like the manifest form', function (): void {
    $errors = fn (string $yaml): array => reviewsG5Parse($yaml, 'preview.yml')['errors'];

    expect($errors("port: 80\nhealth_probe_path: /up\ncold_start: docker compose up -d\n"))->toBe([])
        ->and($errors("port: 70000\nhealth_probe_path: up\n"))->toHaveCount(2)
        ->and($errors("port: 80\nhealth_probe_path: /up\nimage: php\n"))->toContain('image: unknown key')
        ->and($errors("port: 80\nhealth_probe_path: /up\napps:\n  - name: web\n    default: true\n  - name: admin\n    default: true\n"))->toBe(['apps: at most one app can be the default'])
        ->and($errors("port: 80\nhealth_probe_path: /up\napi:\n  base_path: v1\n"))->toBe(['api.base_path: must start with /'])
        ->and($errors("port: 80\nhealth_probe_path: /up\napi: {}\napps:\n  - name: web\n"))->toBe(['api: put the api block under one of the apps'])
        ->and($errors("port: 80\nhealth_probe_path: /up\napi:\n  test_keys:\n    - label: None\n      in: query\n      value: abcd\n      command: echo\n"))
        ->toContain('api.test_keys.0.label: must not be none', 'api.test_keys.0.command: and value cannot both be set', 'api.test_keys.0.name: is required when in is query or header');
});

it('checks the concerns of a risk profile, which must be version 2', function (): void {
    $errors = fn (string $yaml): string => implode("\n", reviewsG5Parse($yaml, 'risk-profile.yml')['errors']);
    $concern = "  - name: Billing\n    approval: always_human\n    description: Money moves here.\n";

    expect($errors("version: 2\nconcerns:\n{$concern}"))->toBe('')
        ->and($errors("version: 2\nconcerns: []\n"))->toBe('')
        ->and($errors("version: 2\nconcerns:\n{$concern}{$concern}"))->toContain('concerns.1.name: ')
        ->and($errors("version: 2\nareas: []\nconcerns: []\n"))->toContain('areas: unknown key')
        ->and($errors("version: 1\nareas: []\n"))->toContain('version: The version must be 2.')
        ->and($errors("concerns:\n{$concern}"))->toContain('version: The version must be 2.');
});

it('limits AGENTS.md to 10000 characters and passes preview.sh through', function (): void {
    expect(reviewsG5Parse('# Rules', 'AGENTS.md'))->toBe(['data' => '# Rules', 'errors' => []])
        ->and(reviewsG5Parse(str_repeat('é', 10000), 'AGENTS.md')['errors'])->toBe([])
        ->and(reviewsG5Parse(str_repeat('a', 10001), 'AGENTS.md')['errors'])->toBe(['AGENTS.md: must be at most 10000 characters'])
        ->and(reviewsG5Parse("#!/bin/sh\nmake\n", 'preview.sh')['data'])->toBe("#!/bin/sh\nmake\n");
});

it('accepts a mac setup command', function () {
    $result = reviewsG5Parse("version: 1\nmac: {setup: \"brew install xcodegen\"}\n");

    expect($result['errors'])->toBe([])
        ->and($result['data']['mac']['setup'])->toBe('brew install xcodegen');
});

it('rejects an empty or too long mac setup and other mac keys', function (string $mac, string $expectedKey) {
    $errors = reviewsG5Parse("version: 1\nmac: {$mac}\n")['errors'];

    expect(collect($errors)->contains(fn (string $error): bool => str_starts_with($error, "{$expectedKey}: ")))->toBeTrue();
})->with([
    'empty' => ['{setup: ""}', 'mac.setup'],
    'too long' => ['{setup: ' . str_repeat('a', 2001) . '}', 'mac.setup'],
    'unknown key' => ['{image: x}', 'mac.image'],
    'not a mapping' => ['xcode', 'mac'],
]);
