<?php

$webProcesses = ['nginx', 'php-fpm', 'reverb', 'scheduler', 'yak-credential-socket', 'yak-thread-drivers'];

$workerProcesses = [
    'default-worker',
    'yak-api-requests-worker',
    'yak-claude-worker',
    'yak-deployments-worker',
    'yak-interactive-worker',
    'yak-poll-worker',
    'yak-render-worker',
    'yak-scripts-worker',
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

it('runs every process when the container gets no command or the old supervisord one', function () {
    $entrypoint = (string) file_get_contents(base_path('docker/entrypoint.sh'));
    $dockerfile = (string) file_get_contents(base_path('Dockerfile'));

    expect($entrypoint)->toContain('case "${1:-all}" in')
        ->toContain('all | supervisord) role=all ;;')
        ->and($dockerfile)->toContain('CMD ["all"]');
});

it('holds the jobs of a new worker container only when the deploy asks for it, before it notes the time of the deploy', function () {
    $entrypoint = (string) file_get_contents(base_path('docker/entrypoint.sh'));
    $hold = '[ "$role" = worker ] && [ "${YAK_HOLD_JOBS:-false}" = true ] && [ ! -e /etc/yak-deployed-at ]';

    expect($entrypoint)->toContain("if {$hold}; then\n    touch " . config('yak.hold_jobs_file') . "\nfi")
        ->and(strpos($entrypoint, $hold))->toBeLessThan((int) strpos($entrypoint, '> /etc/yak-deployed-at'));
});

it('stops a container that is told to stop while it still starts', function () {
    $entrypoint = (string) file_get_contents(base_path('docker/entrypoint.sh'));

    // PID 1 ignores a SIGTERM without a trap, so the trap comes before the first command that takes time.
    expect($entrypoint)->toContain("\ntrap 'exit 143' TERM\n")
        ->and(strpos($entrypoint, "trap 'exit 143' TERM"))->toBeLessThan((int) strpos($entrypoint, 'chown'));
});

it('migrates only in the all-in-one container and the one-off migrate command', function () {
    $entrypoint = (string) file_get_contents(base_path('docker/entrypoint.sh'));

    expect($entrypoint)->toMatch('/if \[ "\$role" = all \] \|\| \[ "\$role" = migrate \]; then\n    php artisan migrate --force/')
        ->toMatch('/if \[ "\$role" = migrate \]; then\n    exit 0\nfi/')
        ->and(substr_count($entrypoint, 'php artisan migrate --force'))->toBe(1);
});

it('hands orphaned jobs back only from the all-in-one container or a worker container the deploy allows', function () {
    $entrypoint = (string) file_get_contents(base_path('docker/entrypoint.sh'));

    expect($entrypoint)->toMatch('/if \[ "\$role" = all \] \|\| \{ \[ "\$role" = worker \] && \[ "\$\{YAK_REQUEUE_ORPHANS:-false\}" = true \]; \}; then\n    php artisan yak:queue:requeue-orphans/');
});

it('gives cbox-init the graph of the container role', function () {
    $entrypoint = (string) file_get_contents(base_path('docker/entrypoint.sh'));
    $dockerfile = (string) file_get_contents(base_path('Dockerfile'));

    expect($entrypoint)->toContain('export CBOX_INIT_CONFIG="/etc/cbox-init/yak/$role.yaml"')
        ->and($dockerfile)->toContain('COPY docker/cbox-init /etc/cbox-init/yak');
});
