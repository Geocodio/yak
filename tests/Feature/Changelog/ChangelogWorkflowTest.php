<?php

use Symfony\Component\Yaml\Yaml;

it('warns on pull requests without an entry and keeps the body out of the script', function () {
    $workflow = Yaml::parse(file_get_contents(base_path('.github/workflows/changelog.yml')));

    // YAML parses the bare key `on` as boolean true.
    $trigger = $workflow['on'] ?? $workflow[true];
    expect($trigger['pull_request']['types'])->toContain('edited');

    expect($workflow['jobs']['changelog']['if'])->toBe("github.event.pull_request.user.login != 'dependabot[bot]'");

    $step = collect($workflow['jobs']['changelog']['steps'])->firstWhere('id', 'entries');
    expect($step['env']['PULL_REQUEST_BODY'])->toBe('${{ github.event.pull_request.body }}')
        ->and($step['run'])->not->toContain('github.event.pull_request.body')
        ->and($step['run'])->not->toContain('${{')
        ->and($workflow['permissions'])->toBe(['contents' => 'read']);

    $validate = collect($workflow['jobs']['changelog']['steps'])->firstWhere('name', 'Validate entries');
    expect($validate['run'])->toBe('php artisan changelog:check');
});

it('stamps release dates from full git history before the Docker build', function () {
    $workflow = Yaml::parse(file_get_contents(base_path('.github/workflows/docker.yml')));
    $steps = collect($workflow['jobs'])->first()['steps'];

    $checkout = collect($steps)->first(fn ($step) => str_starts_with($step['uses'] ?? '', 'actions/checkout'));
    $stampIndex = collect($steps)->search(fn ($step) => str_contains($step['run'] ?? '', 'scripts/changelog-released.sh'));
    $buildIndex = collect($steps)->search(fn ($step) => $step['name'] === 'Build and push');

    expect($checkout['with']['fetch-depth'])->toBe(0)
        ->and($stampIndex)->not->toBeFalse()
        ->and($stampIndex)->toBeLessThan($buildIndex);
});

it('tells agents how to write a changelog entry', function () {
    $agents = file_get_contents(base_path('AGENTS.md'));

    expect($agents)->toContain('No changelog:')->toContain('changelog/');
});

it('uses the first parent when it dates entries from git', function () {
    expect(file_get_contents(base_path('scripts/changelog-released.sh')))->toContain('--first-parent')
        ->and(file_get_contents(base_path('app/Support/Changelog/ChangelogReleaseDates.php')))->toContain("'--first-parent'");
});
