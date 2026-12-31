<?php

use Symfony\Component\Yaml\Yaml;

it('keeps the values that the deploy files repeat in step with the app', function () {
    $groupVars = Yaml::parseFile(base_path('ansible/group_vars/yak.yml'));
    $entrypoint = (string) file_get_contents(base_path('docker/entrypoint.sh'));
    $worker = Yaml::parseFile(base_path('ansible/roles/yak-container/tasks/worker.yml'));
    $release = collect($worker)->firstWhere('name', 'Let the workers of this release take jobs');
    $handBack = collect($worker)->firstWhere('name', 'Hand back the jobs that killed workers left');
    $holdFile = config('yak.hold_jobs_file');

    expect($groupVars['yak_sandbox_base_version'])->toBe(15)
        ->and(config('yak.sandbox.base_version'))->toBe(15)
        ->and(config('yak.ssh.jump_port'))->toBe(2222)
        ->and(file_get_contents(base_path('ansible/roles/github-app/tasks/main.yml')))->toContain('Callback URL: https://{{ yak_domain }}' . route('settings.github.callback', absolute: false))
        ->and($release['ansible.builtin.command']['cmd'])->toBe("docker exec {{ yak_worker_container_name }} rm -f {$holdFile}")
        ->and($handBack['ansible.builtin.command']['cmd'])->toContain("$(find {$holdFile} -mmin")
        ->and($entrypoint)->toContain("    touch {$holdFile}\n")
        ->and(config('yak.threads.app_notes'))->toBeFalse()
        ->and($groupVars['yak_thread_app_notes'])->toBeFalse();
});

it('keeps every embedded page route under the prefix the web server sends to Laravel', function () {
    $uris = collect(app('router')->getRoutes()->getRoutes())
        ->map(fn ($route) => $route->uri())
        ->filter(fn (string $uri) => str_starts_with($uri, 'app/'));

    expect($uris)->not->toBeEmpty()
        ->and($uris->reject(fn (string $uri) => str_starts_with($uri, 'app/embed/'))->values()->all())->toBe([]);
});

it('sends the review of a repository whose name starts with a dot to Laravel', function (string $route, string $prefix) {
    expect(route($route, ['acme/.github', 41], absolute: false))->toStartWith($prefix)
        ->and(file_get_contents(base_path('docker/nginx-locations.conf')))->toContain("location ^~ {$prefix} {\n    try_files \$uri /index.php?\$query_string;\n}")
        ->and(file_exists(public_path($prefix)))->toBeFalse();
})->with([['reviews.show', '/reviews/'], ['pr-reviews.for-pr', '/pr-reviews/for/']]);
