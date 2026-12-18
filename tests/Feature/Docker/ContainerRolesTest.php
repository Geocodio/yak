<?php

use Symfony\Component\Yaml\Yaml;

$webProcesses = ['nginx', 'php-fpm', 'reverb', 'scheduler', 'yak-credential-socket', 'yak-thread-drivers'];

$workerProcesses = [
    'default-worker',
    'yak-api-requests-worker',
    'yak-claude-worker',
    'yak-deployments-worker',
    'yak-interactive-worker',
    'yak-poll-worker',
    'yak-render-worker',
    'yak-thread-worker',
];

it('starts the web server, websockets, scheduler and thread drivers in a web container', function () use ($webProcesses) {
    expect(array_keys(containerProcesses('web')))->toEqualCanonicalizing($webProcesses);
});

it('starts every queue worker and nothing else in a worker container', function () use ($workerProcesses) {
    expect(array_keys(containerProcesses('worker')))->toEqualCanonicalizing($workerProcesses);
});

it('starts exactly the web and worker processes in the all-in-one container', function () {
    expect(containerProcesses('all'))->toBe(containerProcesses('web') + containerProcesses('worker'));
});

it('switches every process on or off with its role', function () {
    // A process without a switch would run in the web and the worker container alike.
    $processes = Yaml::parseFile(base_path('docker/cbox-init/yak.yaml'))['processes'];

    foreach ($processes as $name => $process) {
        expect($process['enabled'] ?? null)->toBeIn(['${YAK_WEB_PROCESSES:-true}', '${YAK_WORKER_PROCESSES:-true}'], "{$name} needs a role switch");
    }
});

it('runs every process when the container gets no command or the old supervisord one', function () {
    $entrypoint = (string) file_get_contents(base_path('docker/entrypoint.sh'));
    $dockerfile = (string) file_get_contents(base_path('Dockerfile'));

    expect($entrypoint)->toContain('case "${1:-all}" in')
        ->toContain('all | supervisord) role=all ;;')
        ->and($dockerfile)->toContain('CMD ["all"]');
});

it('migrates only in the all-in-one container and the one-off migrate command', function () {
    $entrypoint = (string) file_get_contents(base_path('docker/entrypoint.sh'));

    expect($entrypoint)->toMatch('/if \[ "\$role" = all \] \|\| \[ "\$role" = migrate \]; then\n    php artisan migrate --force/')
        ->toMatch('/if \[ "\$role" = migrate \]; then\n    exit 0\nfi/')
        ->and(substr_count($entrypoint, 'php artisan migrate --force'))->toBe(1);
});

it('hands orphaned jobs back only in containers that start queue workers', function () {
    $entrypoint = (string) file_get_contents(base_path('docker/entrypoint.sh'));

    expect($entrypoint)->toMatch('/if \[ "\$role" = all \] \|\| \[ "\$role" = worker \]; then\n    php artisan yak:queue:requeue-orphans/');
});

it('gives cbox-init the graph every role reads', function () {
    $entrypoint = (string) file_get_contents(base_path('docker/entrypoint.sh'));
    $dockerfile = (string) file_get_contents(base_path('Dockerfile'));

    expect($entrypoint)->toContain('export CBOX_INIT_CONFIG=/etc/cbox-init/yak.yaml')
        ->and($dockerfile)->toContain('COPY docker/cbox-init/yak.yaml /etc/cbox-init/yak.yaml');
});
