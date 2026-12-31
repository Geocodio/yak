<?php

it('runs every process when the container gets no command or the old supervisord one', function () {
    $entrypoint = (string) file_get_contents(dirname(__DIR__, 3) . '/docker/entrypoint.sh');
    $dockerfile = (string) file_get_contents(dirname(__DIR__, 3) . '/Dockerfile');

    expect($entrypoint)->toContain('case "${1:-all}" in')
        ->toContain('all | supervisord) role=all ;;')
        ->and($dockerfile)->toContain('CMD ["all"]');
});

it('holds the jobs of a new worker container only when the deploy asks for it, before it notes the time of the deploy', function () {
    $entrypoint = (string) file_get_contents(dirname(__DIR__, 3) . '/docker/entrypoint.sh');
    $hold = '[ "$role" = worker ] && [ "${YAK_HOLD_JOBS:-false}" = true ] && [ ! -e /etc/yak-deployed-at ]';

    expect($entrypoint)->toContain("if {$hold}; then\n    touch /etc/yak-holds-jobs\nfi")
        ->and(strpos($entrypoint, $hold))->toBeLessThan((int) strpos($entrypoint, '> /etc/yak-deployed-at'));
});

it('stops a container that is told to stop while it still starts', function () {
    $entrypoint = (string) file_get_contents(dirname(__DIR__, 3) . '/docker/entrypoint.sh');

    // PID 1 ignores a SIGTERM without a trap, so the trap comes before the first command that takes time.
    expect($entrypoint)->toContain("\ntrap 'exit 143' TERM\n")
        ->and(strpos($entrypoint, "trap 'exit 143' TERM"))->toBeLessThan((int) strpos($entrypoint, 'chown'));
});

it('migrates only in the all-in-one container and the one-off migrate command', function () {
    $entrypoint = (string) file_get_contents(dirname(__DIR__, 3) . '/docker/entrypoint.sh');

    expect($entrypoint)->toMatch('/if \[ "\$role" = all \] \|\| \[ "\$role" = migrate \]; then\n    php artisan migrate --force/')
        ->toMatch('/if \[ "\$role" = migrate \]; then\n    exit 0\nfi/')
        ->and(substr_count($entrypoint, 'php artisan migrate --force'))->toBe(1);
});

it('hands orphaned jobs back on start only in the all-in-one container', function () {
    $entrypoint = (string) file_get_contents(dirname(__DIR__, 3) . '/docker/entrypoint.sh');

    expect($entrypoint)->toMatch('/if \[ "\$role" = all \]; then\n    php artisan yak:queue:requeue-orphans/');
});

it('gives cbox-init the graph of the container role', function () {
    $entrypoint = (string) file_get_contents(dirname(__DIR__, 3) . '/docker/entrypoint.sh');
    $dockerfile = (string) file_get_contents(dirname(__DIR__, 3) . '/Dockerfile');

    expect($entrypoint)->toContain('export CBOX_INIT_CONFIG="/etc/cbox-init/yak/$role.yaml"')
        ->and($dockerfile)->toContain('COPY docker/cbox-init /etc/cbox-init/yak');
});

it('fixes the credential directory once as root and never touches the socket file', function () {
    $script = file_get_contents(dirname(__DIR__, 3) . '/docker/entrypoint.sh');

    expect($script)->toContain('groupadd -g "$CRED_GID" yak-broker')
        ->toContain('usermod -aG "$CRED_GID" www-data')
        ->toContain('chown root:"$CRED_GID" "$CRED_DIR"')
        ->toContain('chmod 2770 "$CRED_DIR"')
        ->toContain('export YAK_THREADS_CREDENTIAL_SOCKET_DIRECTORY_GID')
        ->not->toMatch('/(chown|chmod)[^\n]*redeem\.sock/');
});

it('learns unknown repository visibility after migrating without stopping on a failure', function () {
    $script = file_get_contents(dirname(__DIR__, 3) . '/docker/entrypoint.sh');

    expect($script)->toMatch('/artisan migrate[^\n]*\n( *#[^\n]*\n)? *php artisan yak:sync-repository-visibility --unknown --no-interaction \|\| true/');
});

it('sends the embedded pages to Laravel and every other /app/ path to the websocket server', function () {
    $config = file_get_contents(dirname(__DIR__, 3) . '/docker/nginx-locations.conf');

    preg_match('/location \/app\/embed\/ \{(.*?)\}/s', $config, $embed);
    preg_match('/location \/app\/ \{(.*?)\}/s', $config, $websocket);

    expect($embed[1] ?? '')->toContain('/index.php?$query_string')
        ->not->toContain('proxy_pass')
        ->and($websocket[1] ?? '')->toContain('proxy_pass http://127.0.0.1:8080');
});

it('never serves dotfiles', function () {
    expect(file_get_contents(dirname(__DIR__, 3) . '/docker/nginx-locations.conf'))->toContain("location ~ /\\.(?!well-known).* {\n    deny all;\n}");
});

it('lets the browser revalidate files whose URL stays the same across builds', function () {
    expect(file_get_contents(dirname(__DIR__, 3) . '/docker/nginx-locations.conf'))->toContain("location ^~ /vendor/ {\n    add_header Cache-Control \"no-cache\" always;");
});
