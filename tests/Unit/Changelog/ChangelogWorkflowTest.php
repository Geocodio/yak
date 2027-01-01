<?php

use Symfony\Component\Yaml\Yaml;

it('asks for an entry or a reason on every pull request and keeps the body out of the script', function () {
    $workflow = Yaml::parse(file_get_contents(dirname(__DIR__, 3) . '/.github/workflows/changelog.yml'));
    // YAML parses the bare key `on` as boolean true.
    $trigger = $workflow['on'] ?? $workflow[true];
    $steps = $workflow['jobs']['changelog']['steps'];
    $step = array_column($steps, null, 'id')['entries'];

    expect($trigger['pull_request']['types'])->toContain('edited')
        ->and($workflow['jobs']['changelog']['if'])->toBe("github.event.pull_request.user.login != 'dependabot[bot]'")
        ->and($step['env']['PULL_REQUEST_BODY'])->toBe('${{ github.event.pull_request.body }}')
        ->and($step['run'])->not->toContain('github.event.pull_request.body')
        ->and($step['run'])->not->toContain('${{')
        ->and($workflow['permissions'])->toBe(['contents' => 'read'])
        ->and(array_column($steps, null, 'name')['Validate entries']['run'])->toBe('php artisan changelog:check');
});

it('stamps release dates from the first parent of the full history before the Docker build', function () {
    $root = dirname(__DIR__, 3);
    $steps = array_values(Yaml::parse(file_get_contents("{$root}/.github/workflows/docker.yml"))['jobs'])[0]['steps'];
    $positionOf = fn (Closure $matches): int|string|null => array_key_first(array_filter($steps, $matches));
    $checkout = $steps[$positionOf(fn (array $step): bool => str_starts_with($step['uses'] ?? '', 'actions/checkout'))];
    $stamp = $positionOf(fn (array $step): bool => str_contains($step['run'] ?? '', 'scripts/changelog-released.sh'));

    expect($checkout['with']['fetch-depth'])->toBe(0)
        ->and($stamp)->toBeLessThan($positionOf(fn (array $step): bool => ($step['name'] ?? '') === 'Build and push'))
        ->and($stamp)->not->toBeNull()
        ->and(file_get_contents("{$root}/scripts/changelog-released.sh"))->toContain('--first-parent');
});

it('tells agents how to write a changelog entry', function () {
    expect(file_get_contents(dirname(__DIR__, 3) . '/AGENTS.md'))->toContain('No changelog:')->toContain('changelog/');
});
