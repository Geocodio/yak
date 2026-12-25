<?php

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Yaml\Yaml;

$role = fn (string $path): string => base_path("ansible/roles/redis/{$path}");

$withoutAnsible = fn () => Process::run('command -v ansible-playbook')->failed();

/**
 * Runs tasks with real Ansible on this machine, with stand-ins for commands first on the PATH.
 *
 * @return array<string, string> the files of the folder, by name
 */
$ansible = function (array $tasks, array $vars, array $stubs = []): array {
    $dir = storage_path('framework/testing/redis-runner-' . uniqid());
    File::ensureDirectoryExists("{$dir}/bin");
    File::put("{$dir}/play.yml", Yaml::dump([[
        'hosts' => 'localhost', 'gather_facts' => false, 'tasks' => $tasks,
    ]], 8));
    File::put("{$dir}/ansible.cfg", "[defaults]\n");
    // Extra variables, since they beat the files of a role test.
    $vars += Arr::only(Yaml::parseFile(base_path('ansible/group_vars/yak.yml')), ['yak_link_interface', 'yak_link_main_address', 'redis_maxmemory']);
    File::put("{$dir}/vars.json", json_encode($vars));

    foreach ($stubs as $name => $script) {
        File::put("{$dir}/bin/{$name}", "#!/bin/sh\n{$script}\n");
        chmod("{$dir}/bin/{$name}", 0755);
    }

    try {
        $result = Process::env([
            'ANSIBLE_CONFIG' => "{$dir}/ansible.cfg",
            'ANSIBLE_HOME' => "{$dir}/home",
            'PATH' => "{$dir}/bin:" . getenv('PATH'),
        ])->run(['ansible-playbook', '-i', 'localhost,', '-c', 'local', "{$dir}/play.yml", '-e', "out={$dir}", '-e', "@{$dir}/vars.json", '-e', "ansible_remote_tmp={$dir}/tmp", '-e', 'ansible_python_interpreter=' . trim(Process::run('command -v python3')->output())]);

        expect($result->successful())->toBeTrue($result->output() . $result->errorOutput());

        return collect(File::files($dir))->mapWithKeys(fn (SplFileInfo $file): array => [$file->getFilename() => file_get_contents($file->getPathname())])->all();
    } finally {
        File::deleteDirectory($dir);
    }
};

$render = fn (array $runners) => $ansible(
    [['name' => 'Render', 'ansible.builtin.template' => ['src' => $role('templates/redis.conf.j2'), 'dest' => '{{ out }}/redis.conf']]],
    ['redis_password' => 'main-secret', 'yak_runner_names' => $runners, 'yak_runner_redis_passwords' => ['runner-1' => 'one', 'runner-2' => 'two']],
)['redis.conf'];

it('leaves the Redis config as it is without runners', function () use ($render, $role) {
    $plain = (string) preg_replace('/\{% for .*\{% endfor %\}\n/s', '', file_get_contents($role('templates/redis.conf.j2')));
    $expected = str_replace(['{{ redis_maxmemory }}', '{{ redis_password }}'], ['1gb', 'main-secret'], $plain);

    expect($expected)->toEndWith("\nrequirepass main-secret\n")
        ->and($render([]))->toBe($expected);
})->skip($withoutAnsible);

it('gives every runner one user limited to its own keys, with the hash of its password', function () use ($render) {
    $rules = '-@all +ping +hello +client|setinfo +client|setname +smembers +sismember +set +hget +hset +hdel +del +xgroup|create +xreadgroup +xrange +xadd +xack +xdel';
    $user = fn (string $name, string $password): string => "user {$name} on #" . hash('sha256', $password) . " ~*@{$name} resetchannels {$rules}\n";

    expect($render(['runner-1', 'runner-2']))->toEndWith("requirepass main-secret\n" . $user('runner-1', 'one') . $user('runner-2', 'two'));
})->skip($withoutAnsible);

it('checks a new config and hides the diff only when runners exist', function () use ($role) {
    $tasks = collect(Yaml::parseFile($role('tasks/main.yml')))->keyBy('name');
    $write = $tasks['Write Redis config'];

    expect($write['ansible.builtin.template']['validate'])->toBe("{{ '/usr/local/sbin/yak-redis-check %s' if yak_runner_names | length > 0 else omit }}")
        ->and($write['diff'])->toBe('{{ false if yak_runner_names | length > 0 else omit }}')
        ->and($tasks['Install the check of a new Redis config']['when'])->toBe('yak_runner_names | length > 0')
        ->and($tasks['Offer Redis to the runners over the link']['when'])->toBe('yak_runner_names | length > 0')
        ->and(file_get_contents($role('files/yak-redis-check')))->toContain('image=' . $tasks['Run Redis container']['community.docker.docker_container']['image'] . "\n");
});

it('says why Redis refused a config without showing a password or hash', function () use ($role) {
    $dir = storage_path('framework/testing/redis-check-' . uniqid());
    File::ensureDirectoryExists($dir);
    $hash = str_repeat('ab', 32);
    File::put("{$dir}/config", "requirepass main-secret\n");
    File::put("{$dir}/docker", "#!/bin/sh\n[ \"\$1\" = run ] || exit 0\necho \">>> 'requirepass main-secret'\"\necho \"Error loading ACL rule '#{$hash}'\"\nexit 1\n");
    chmod("{$dir}/docker", 0755);

    try {
        $result = Process::env(['PATH' => "{$dir}:" . getenv('PATH')])->run([$role('files/yak-redis-check'), "{$dir}/config"]);
    } finally {
        File::deleteDirectory($dir);
    }

    expect($result->exitCode())->toBe(1)
        ->and($result->errorOutput())->toContain('Error loading ACL rule')
        ->not->toContain('main-secret')
        ->not->toContain($hash);
});

it('closes Redis to every address but those of the runners', function () use ($ansible, $role) {
    $rule = fn (string $from): string => "ufw allow in on wg-yak from {$from} to 10.90.0.1 port 6379 proto tcp comment 'Yak Redis link'";
    $added = implode("\n", [$rule('10.90.0.2'), $rule('10.90.0.3'), "ufw allow from 198.51.100.2 to any port 51820 proto udp comment 'Yak link'"]);
    $stubs = ['ufw' => "if [ \"\$1\" = show ]; then cat <<'END'\n{$added}\nEND\nelse echo \"\$*\" >> \"\$(dirname \"\$0\")/../deleted\"; fi"];
    $close = fn (array $sources) => $ansible(
        [['ansible.builtin.include_tasks' => $role('tasks/ufw-close.yml')]],
        ['yak_redis_link_sources' => $sources],
        $stubs,
    )['deleted'];

    expect($close(['10.90.0.2']))->toBe("delete allow in on wg-yak from 10.90.0.3 to 10.90.0.1 port 6379 proto tcp\n")
        ->and($close([]))->toContain('from 10.90.0.2 ')->toContain('from 10.90.0.3 ')->not->toContain('51820');
})->skip($withoutAnsible);

it('lets the link proxy hold 2048 connections to the Redis on loopback without its own user', function () use ($role) {
    $service = file_get_contents($role('templates/yak-redis-link.service.j2'));
    preg_match('/^LimitNOFILE=(\d+)$/m', $service, $limit);

    expect($service)->toContain('systemd-socket-proxyd --connections-max=2048 127.0.0.1:6379')
        ->toContain('DynamicUser=true')
        // Two sockets and two pipes per connection.
        ->and((int) $limit[1])->toBeGreaterThan(2048 * 6)
        ->and(file_get_contents($role('templates/yak-redis-link.socket.j2')))
        ->toContain('ListenStream={{ yak_link_main_address }}:6379')
        ->toContain('FreeBind=true');
});

it('removes the Redis link with the last runner', function () {
    $remove = collect(Yaml::parseFile(base_path('ansible/roles/yak-link/tasks/remove.yml')))->keyBy('name');

    expect(array_column($remove['Stop the Redis link']['loop'], 'name'))->toBe(['yak-redis-link.socket', 'yak-redis-link.service'])
        ->and($remove['Close Redis to the runners']['vars'])->toBe(['yak_redis_link_sources' => []])
        ->and($remove['Remove the files of the link']['ansible.builtin.file'])->toBeArray()
        ->and($remove['Remove the files of the link']['loop'])->toContain('/etc/systemd/system/yak-redis-link.socket', '/etc/systemd/system/yak-redis-link.service', '/usr/local/sbin/yak-redis-check');
});
