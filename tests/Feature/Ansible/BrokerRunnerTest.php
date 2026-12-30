<?php

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Yaml\Yaml;

$role = fn (string $path): string => base_path("ansible/roles/yak-broker/{$path}");

$withoutAnsible = fn () => Process::run('command -v ansible-playbook')->failed();

/**
 * Runs tasks as one server with real Ansible on this machine, with stand-ins for commands first on the PATH.
 *
 * @return array{ok: bool, output: string, files: array<string, string>}
 */
$run = function (string $host, array $tasks, array $vars, array $stubs = []): array {
    $dir = storage_path('framework/testing/broker-runner-' . uniqid());
    File::ensureDirectoryExists("{$dir}/bin");
    File::put("{$dir}/play.yml", Yaml::dump([['hosts' => $host, 'gather_facts' => false, 'tasks' => $tasks]], 8));
    File::put("{$dir}/ansible.cfg", "[defaults]\n");
    File::put("{$dir}/hosts.yml", Yaml::dump(['all' => ['hosts' => [$host => [
        'ansible_connection' => 'local',
        'ansible_python_interpreter' => trim(Process::run('command -v python3')->output()),
        'ansible_remote_tmp' => "{$dir}/tmp",
    ]]]], 6));
    // Extra variables, since they beat the files of a role test.
    $vars += Arr::only(Yaml::parseFile(base_path('ansible/group_vars/yak.yml')), [
        'yak_link_interface', 'yak_link_main_address', 'yak_auth_proxy_address', 'yak_auth_proxy_host_cidrs',
        'yak_credentials_path', 'yak_broker_user', 'redis_container_name',
    ]);
    File::put("{$dir}/vars.json", json_encode($vars));

    foreach ($stubs as $name => $script) {
        File::put("{$dir}/bin/{$name}", "#!/bin/sh\n{$script}\n");
        chmod("{$dir}/bin/{$name}", 0755);
    }

    try {
        $result = Process::env([
            'ANSIBLE_CONFIG' => "{$dir}/ansible.cfg",
            'ANSIBLE_HOME' => "{$dir}/home",
            'ANSIBLE_ROLES_PATH' => base_path('ansible/roles'),
            // For delegated tasks, which take no variables of the host.
            'ANSIBLE_REMOTE_TMP' => "{$dir}/tmp",
            'PATH' => "{$dir}/bin:" . getenv('PATH'),
        ])->run(['ansible-playbook', '-i', "{$dir}/hosts.yml", "{$dir}/play.yml", '-e', "out={$dir}", '-e', "@{$dir}/vars.json", '-vvv', '--diff']);

        return [
            'ok' => $result->successful(),
            'output' => $result->output() . $result->errorOutput(),
            'files' => collect(File::files($dir))->mapWithKeys(fn (SplFileInfo $file): array => [$file->getFilename() => file_get_contents($file->getPathname())])->all(),
        ];
    } finally {
        File::deleteDirectory($dir);
    }
};

$render = function (string $host, array $runners) use ($run, $role): array {
    static $rendered = [];
    $case = $host . ' ' . implode(' ', $runners);
    if (isset($rendered[$case])) {
        return $rendered[$case];
    }

    $result = $run($host, array_map(fn (string $name): array => [
        'ansible.builtin.template' => ['src' => $role("templates/{$name}.j2"), 'dest' => "{{ out }}/{$name}"],
    ], ['broker.env', 'yak-broker.service']), [
        'redis_password' => 'main-secret',
        'yak_runner_names' => $runners,
        'yak_runner_redis_passwords' => ['runner-1' => 'one-secret', 'runner-2' => 'two-secret'],
    ] + ($runners === [] ? [] : ['yak_servers' => ['runner-1' => ['subnet' => '10.101.0.0/24'], 'runner-2' => ['subnet' => '10.102.0.0/24']]]));

    expect($result['ok'])->toBeTrue($result['output']);

    return $rendered[$case] = $result['files'];
};

$mainEnv = "YAK_BROKER_REDIS_ADDR=127.0.0.1:6379\nYAK_BROKER_REDIS_PASSWORD=main-secret\n"
    . "YAK_BROKER_CREDENTIAL_SOCKET=/var/lib/yak/credentials/redeem.sock\nYAK_BROKER_PROXY_ADDR=10.100.0.1:8787\n"
    . 'YAK_BROKER_PROXY_HOST_CIDRS=172.16.0.0/12';

it('adds only the runner networks to the broker of the main server', function () use ($render, $mainEnv) {
    $alone = $render('yak', []);
    $with = $render('yak', ['runner-1', 'runner-2']);

    expect($alone['broker.env'])->toBe("{$mainEnv}\n")
        ->and($with['broker.env'])->toBe("{$mainEnv},10.101.0.0/24,10.102.0.0/24\n")
        ->and($with['yak-broker.service'])->toBe($alone['yak-broker.service'])
        ->toContain("Description=Yak pipe broker\nAfter=network-online.target docker.service incus.service\nWants=network-online.target\n\n[Service]\n");
})->skip($withoutAnsible);

it('gives the broker of a runner its own Redis user and nothing of the main server', function () use ($render) {
    $files = $render('runner-1', ['runner-1', 'runner-2']);
    $main = $render('yak', []);
    $service = fn (string $unit): string => substr($unit, (int) strpos($unit, '[Service]'));

    expect($files['broker.env'])->toBe("YAK_BROKER_SERVER=runner-1\nYAK_BROKER_REDIS_ADDR=10.90.0.1:6379\nYAK_BROKER_REDIS_USER=runner-1\nYAK_BROKER_REDIS_PASSWORD=one-secret\n")
        ->and($files['yak-broker.service'])
        ->toContain("After=network-online.target wg-quick@wg-yak.service incus.service time-sync.target\n")
        ->toContain("Wants=network-online.target wg-quick@wg-yak.service time-sync.target\n")
        ->not->toContain('Requires=')
        // It exits without Redis, so systemd must never give up on it.
        ->toContain("StartLimitIntervalSec=0\n")
        ->and($main['yak-broker.service'])->not->toContain('StartLimit')
        ->and($service($files['yak-broker.service']))->toBe($service($main['yak-broker.service']));
})->skip($withoutAnsible);

it('keeps the credential folder and the proxy rules off a runner and shows no environment diff', function () use ($role) {
    $tasks = collect(Yaml::parseFile($role('tasks/main.yml')))->keyBy('name');

    foreach (['Create the credential socket directory', 'Allow sandboxes and the Yak container to reach the auth proxy', 'Allow the sandboxes of the runners to reach the auth proxy'] as $name) {
        expect($tasks[$name]['when'])->toBe('inventory_hostname not in yak_runner_names');
    }
    expect($tasks['Write the broker environment'])->toMatchArray([
        'no_log' => '{{ inventory_hostname in yak_runner_names }}',
        'diff' => false,
    ])
        ->and($tasks['Limit the wait for the clock at boot']['ansible.builtin.copy']['content'])->toBe("[Service]\nTimeoutStartSec=120\n")
        ->and($tasks['Let the broker of a runner wait for the clock at boot']['ansible.builtin.systemd'])->toBe(['name' => 'systemd-time-wait-sync', 'enabled' => true])
        ->and($tasks['Let the broker of a runner wait for the clock at boot']['when'])->toContain("yak_broker_timesyncd.stdout | default('') == 'active'");
});

it('closes the auth proxy to the networks of runners that left and keeps other rules', function () use ($run) {
    $rule = fn (string $from, string $comment): string => "ufw allow in on wg-yak from {$from} to 10.100.0.1 port 8787 proto tcp comment '{$comment}'";
    $added = implode("\n", [
        $rule('10.101.0.0/24', 'Yak auth proxy for runner sandboxes'),
        $rule('10.102.0.0/24', 'Yak auth proxy for runner sandboxes'),
        "ufw allow from 172.16.0.0/12 to any port 8787 proto tcp comment 'Yak auth proxy (account validation)'",
    ]);
    $result = $run('yak', [['ansible.builtin.include_tasks' => base_path('ansible/roles/redis/tasks/ufw-close.yml')]], [
        'yak_ufw_sources' => ['10.101.0.0/24'],
        'yak_ufw_to' => '10.100.0.1',
        'yak_ufw_port' => '8787',
        'yak_ufw_comment' => 'Yak auth proxy for runner sandboxes',
    ], ['ufw' => "if [ \"\$1\" = show ]; then cat <<'END'\n{$added}\nEND\nelse echo \"\$*\" >> \"\$(dirname \"\$0\")/../deleted\"; fi"]);

    expect($result['ok'])->toBeTrue($result['output'])
        ->and($result['files']['deleted'])->toBe("delete allow in on wg-yak from 10.102.0.0/24 to 10.100.0.1 port 8787 proto tcp\n");
})->skip($withoutAnsible);

it('closes the auth proxy to every runner when the last one leaves', function () use ($run) {
    $added = "ufw allow in on wg-yak from 10.101.0.0/24 to 10.100.0.1 port 8787 proto tcp comment 'Yak auth proxy for runner sandboxes'\n"
        . "ufw allow from 172.16.0.0/12 to any port 8787 proto tcp comment 'Yak auth proxy (account validation)'";
    $step = collect(Yaml::parseFile(base_path('ansible/roles/yak-link/tasks/remove.yml')))->firstWhere('name', 'Close the auth proxy to the runners');

    expect($step)->not->toBeNull();

    $result = $run('yak', [$step], [], ['ufw' => "if [ \"\$1\" = show ]; then cat <<'END'\n{$added}\nEND\nelse echo \"\$*\" >> \"\$(dirname \"\$0\")/../deleted\"; fi"]);

    expect($result['ok'])->toBeTrue($result['output'])
        ->and($result['files']['deleted'])->toBe("delete allow in on wg-yak from 10.101.0.0/24 to 10.100.0.1 port 8787 proto tcp\n");
})->skip($withoutAnsible);

it('checks the reading and the restarts of a runner without showing the Redis password', function (string $restarts, bool $ok) use ($run, $role) {
    $result = $run('runner-1', [['ansible.builtin.include_tasks' => $role('tasks/check.yml')]], [
        'redis_password' => 'main-secret',
        'yak_link_main' => 'localhost',
    ], [
        // The key is there on the second look.
        'docker' => "cat > \"\$(dirname \"\$0\")/../stdin\"\necho \"\$*\" >> \"\$(dirname \"\$0\")/../args\"\necho OK\n[ \$(wc -l < \"\$(dirname \"\$0\")/../args\") -gt 1 ] && echo 1 || echo 0",
        'systemctl' => "[ \"\$1\" = show ] && {$restarts}\nexit 0",
        'sleep' => 'exit 0',
    ]);

    expect($result['ok'])->toBe($ok, $result['output'])
        ->and($result['output'])->not->toContain('main-secret')
        ->and($result['files']['args'])->toBe(str_repeat("exec -i yak-redis redis-cli\n", 2))
        ->and($result['files']['stdin'])->toBe("AUTH main-secret\nEXISTS broker:host@runner-1\n\n")
        ->and(str_contains($result['output'], 'The broker of runner-1 does not stay up'))->toBe(! $ok);
})->with([
    'steady' => ['echo 3', true],
    'restart loop' => ['date +%N', false],
])->skip($withoutAnsible);

it('fails a runner whose broker never writes its reading', function (string $answer) use ($run, $role) {
    $tasks = Yaml::parseFile($role('tasks/check.yml'));
    // The same tasks without the wait between two looks.
    $tasks = array_map(fn (array $task): array => isset($task['retries']) ? [...$task, 'retries' => 1, 'delay' => 0] : $task, $tasks);
    $result = $run('runner-1', $tasks, ['redis_password' => 'main-secret', 'yak_link_main' => 'localhost'], [
        'docker' => "cat > /dev/null\n{$answer}",
        'systemctl' => '[ "$1" = show ] && echo 3; exit 0',
        'sleep' => 'exit 0',
    ]);

    expect($result['ok'])->toBeFalse()
        ->and($result['output'])->toContain('The broker of runner-1 writes no reading')
        ->not->toContain('main-secret');
})->with([
    'no key' => ['printf "OK\n0\n"'],
    'Redis refuses the password' => ['echo "WRONGPASS invalid username-password pair"; exit 1'],
    'no answer' => ['exit 124'],
])->skip($withoutAnsible);

it('runs the broker last on a runner, checks it after the main play and builds it once', function () use ($role) {
    $plays = collect(Yaml::parseFile(base_path('ansible/playbook.yml')))->keyBy('name');
    $runners = $plays['Set up the runners'];
    $check = $plays['Check the brokers of the runners'];

    expect(Arr::last($runners['roles']))->toBe(['role' => 'yak-broker', 'tags' => ['yak-broker']])
        ->and($runners['pre_tasks'][1]['tags'])->toBe(['yak-broker'])
        ->and($check['name'])->toBe('Check the brokers of the runners')
        ->and($check)->toMatchArray(['hosts' => 'all', 'tags' => ['yak-runner', 'yak-broker']])
        ->and($check['tasks'][0])->toMatchArray(['ansible.builtin.meta' => 'end_host', 'when' => 'inventory_hostname not in yak_runner_names', 'tags' => 'always'])
        ->and(collect(Yaml::parseFile($role('tasks/main.yml')))->firstWhere('name', 'Build the broker on the controller')['run_once'])->toBeTrue();
});
