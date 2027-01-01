<?php

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Yaml\Yaml;

$role = fn (string $path): string => base_path("ansible/roles/redis/{$path}");

$withoutAnsible = fn () => Process::run('command -v ansible-playbook')->failed();

afterEach(fn () => stopStartedLocalRedis());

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
    $plain = (string) preg_replace('/\{% for .*\{% endif %\}\n/s', '', file_get_contents($role('templates/redis.conf.j2')));
    $expected = str_replace(['{{ redis_maxmemory }}', '{{ redis_password }}'], ['1gb', 'main-secret'], $plain);

    expect($expected)->toEndWith("\nrequirepass main-secret\n")
        ->and($render([]))->toBe($expected);
})->skip($withoutAnsible);

it('gives every runner one user with each command tied to its own keys, and limits unread replies', function () use ($render) {
    $user = fn (string $name, string $password): string => "user {$name} on #" . hash('sha256', $password) . ' resetchannels -@all +ping +hello +client|setinfo +client|setname'
        . " (~threads:*@{$name} ~runs:*@{$name} +xgroup|create +xreadgroup +xrange +xadd +xack +xdel +del)"
        . " (~broker:channels@{$name} +smembers +sismember) (~broker:containers@{$name} +hget +hset +hdel)"
        . " (~broker:alive@{$name} ~broker:host@{$name} +set)\n";

    $config = $render(['runner-1', 'runner-2']);

    expect($config)->toContain("requirepass main-secret\n" . $user('runner-1', 'one') . $user('runner-2', 'two'))
        ->toEndWith("\nmaxmemory-clients 256mb\n");
})->skip($withoutAnsible);

it('checks a new config only when runners exist and never shows its diff', function () use ($role) {
    $tasks = collect(Yaml::parseFile($role('tasks/main.yml')))->keyBy('name');
    $write = $tasks['Write Redis config'];

    expect($write['ansible.builtin.template']['validate'])->toBe("{{ '/usr/local/sbin/yak-redis-check %s' if yak_runner_names | length > 0 else omit }}")
        ->and($write['diff'])->toBeFalse()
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

it('takes only a Redis that asks for a password as started', function (string $reply, int $exit) use ($role) {
    $dir = storage_path('framework/testing/redis-check-' . uniqid());
    File::ensureDirectoryExists($dir);
    File::put("{$dir}/config", '');
    File::put("{$dir}/docker", "#!/bin/sh\ncase \$1 in run) sleep 1 ;; exec) echo '{$reply}' ;; esac\n");
    chmod("{$dir}/docker", 0755);

    try {
        $result = Process::env(['PATH' => "{$dir}:" . getenv('PATH')])->run([$role('files/yak-redis-check'), "{$dir}/config"]);
    } finally {
        File::deleteDirectory($dir);
    }

    expect($result->exitCode())->toBe($exit);
})->with([['NOAUTH Authentication required.', 0], ['PONG', 1]]);

it('closes Redis to every address but those of the runners', function (array $sources, array $gone) use ($ansible, $role) {
    $rule = fn (string $from): string => "ufw allow in on wg-yak from {$from} to 10.90.0.1 port 6379 proto tcp comment 'Yak Redis link'";
    $added = implode("\n", [$rule('10.90.0.2'), $rule('10.90.0.3'), "ufw allow from 198.51.100.2 to any port 51820 proto udp comment 'Yak link'"]);
    $stubs = ['ufw' => "if [ \"\$1\" = show ]; then cat <<'END'\n{$added}\nEND\nelse echo \"\$*\" >> \"\$(dirname \"\$0\")/../deleted\"; fi"];
    $close = fn (array $sources) => $ansible(
        [['ansible.builtin.include_tasks' => $role('tasks/ufw-close.yml')]],
        ['yak_redis_link_sources' => $sources],
        $stubs,
    )['deleted'];

    // The rules are deleted in no fixed order.
    expect(explode("\n", trim($close($sources))))->toEqualCanonicalizing(array_map(fn (string $from): string => "delete allow in on wg-yak from {$from} to 10.90.0.1 port 6379 proto tcp", $gone));
})->with([
    'one runner left' => [['10.90.0.2'], ['10.90.0.3']],
    'no runner left' => [[], ['10.90.0.2', '10.90.0.3']],
])->skip($withoutAnsible);

it('keeps Redis open to exactly the link addresses of the runners', function () use ($ansible, $role) {
    $tasks = collect(Yaml::parseFile($role('tasks/runners.yml')))->keyBy('name');
    $open = $tasks['Open Redis to the runners'];
    $close = [...$tasks['Close Redis to addresses that are gone'], 'ansible.builtin.include_tasks' => $role('tasks/ufw-close.yml')];
    $rule = fn (string $from): string => "ufw allow in on wg-yak from {$from} to 10.90.0.1 port 6379 proto tcp comment 'Yak Redis link'";
    $added = implode("\n", array_map($rule, ['10.90.0.2', '10.90.0.3', '10.90.0.4']));

    $deleted = $ansible([$close], [
        'yak_runner_names' => ['runner-1', 'runner-2'],
        'yak_servers' => [
            'runner-1' => ['link' => '10.90.0.2', 'subnet' => '10.101.0.0/24', 'public' => '198.51.100.2'],
            'runner-2' => ['link' => '10.90.0.3', 'subnet' => '10.102.0.0/24', 'public' => '198.51.100.3'],
        ],
    ], ['ufw' => "if [ \"\$1\" = show ]; then cat <<'END'\n{$added}\nEND\nelse echo \"\$*\" >> \"\$(dirname \"\$0\")/../deleted\"; fi"])['deleted'];

    expect($deleted)->toBe("delete allow in on wg-yak from 10.90.0.4 to 10.90.0.1 port 6379 proto tcp\n")
        ->and($open['community.general.ufw']['from_ip'])->toBe('{{ yak_servers[item].link }}');
})->skip($withoutAnsible);

it('lets a runner use its own keys in a real Redis and nothing else', function () use ($render) {
    $admin = localRedisClient();
    $rule = (string) collect(explode("\n", $render(['runner-1'])))->first(fn (string $line): bool => str_starts_with($line, 'user runner-1 '));

    // Redis before 7.2 does not know this command and refuses a rule that names it.
    if (version_compare($admin->info('server')['redis_version'], '7.2', '<')) {
        $rule = str_replace(' +client|setinfo', '', $rule);
    }

    // The parentheses of a selector belong to one argument.
    preg_match_all('/\([^)]*\)|\S+/', substr($rule, strlen('user ')), $arguments);
    expect($admin->rawCommand('ACL', 'SETUSER', ...$arguments[0]))->toBeTrue();

    $runner = new Redis;
    $runner->connect('127.0.0.1', (int) config('database.redis.streams_test.port'));
    $runner->auth(['runner-1', 'one']);
    $refused = function (string ...$command) use ($runner): bool {
        try {
            $runner->clearLastError();
            $runner->rawCommand(...$command);
        } catch (RedisException $exception) {
            return str_starts_with($exception->getMessage(), 'NOPERM');
        }

        return str_starts_with((string) $runner->getLastError(), 'NOPERM');
    };

    // What the broker sends.
    foreach ([
        ['XGROUP', 'CREATE', 'threads:5:in@runner-1', 'broker', '0', 'MKSTREAM'],
        ['XREADGROUP', 'GROUP', 'broker', 'b', 'COUNT', '1', 'STREAMS', 'threads:5:in@runner-1', '>'],
        ['XRANGE', 'threads:5:in@runner-1', '-', '+'],
        ['XADD', 'runs:7:out@runner-1', '*', 'line', '{}'],
        ['XACK', 'threads:5:in@runner-1', 'broker', '1-1'],
        ['XDEL', 'threads:5:in@runner-1', '1-1'],
        ['DEL', 'threads:5:in@runner-1', 'threads:5:out@runner-1', 'threads:5:dead@runner-1'],
        ['SMEMBERS', 'broker:channels@runner-1'],
        ['SISMEMBER', 'broker:channels@runner-1', 'threads:5'],
        ['HSET', 'broker:containers@runner-1', 'threads:5', 'c'],
        ['HGET', 'broker:containers@runner-1', 'threads:5'],
        ['HDEL', 'broker:containers@runner-1', 'threads:5'],
        ['SET', 'broker:alive@runner-1', '1', 'EX', '15'],
        ['SET', 'broker:host@runner-1', '{}', 'EX', '30'],
    ] as $command) {
        expect($refused(...$command))->toBeFalse(implode(' ', $command));
    }

    foreach ([
        ['XADD', 'threads:5:out', '*', 'line', '{}'],
        ['XADD', 'threads:5:out@runner-10', '*', 'line', '{}'],
        ['SET', 'threads:5:out@runner-1', 'not a stream'],
        ['HSET', 'runs:7:out@runner-1', 'not', 'a stream'],
        ['SADD', 'broker:channels@runner-1', 'threads:5'],
        ['GET', 'broker:host@runner-1'],
        ['KEYS', '*'],
        ['CONFIG', 'GET', 'requirepass'],
    ] as $command) {
        expect($refused(...$command))->toBeTrue(implode(' ', $command));
    }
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
        ->toContain('FreeBind=true')
        ->toContain('KeepAlive=true');
});

it('removes the Redis link with the last runner', function () {
    $remove = collect(Yaml::parseFile(base_path('ansible/roles/yak-link/tasks/remove.yml')))->keyBy('name');

    $look = collect(Yaml::parseFile(base_path('ansible/roles/yak-link/tasks/main.yml')))->firstWhere('name', 'Look for a link that no runner needs');

    expect($look['loop'])->toContain('/etc/systemd/system/yak-redis-link.socket')
        ->and($remove['Remove a left check of the Redis config']['ansible.builtin.command'])->toBe('docker rm -f -v yak-redis-check')
        ->and(array_column($remove['Stop the Redis link']['loop'], 'name'))->toBe(['yak-redis-link.socket', 'yak-redis-link.service'])
        ->and($remove['Close Redis to the runners']['vars'])->toBe(['yak_redis_link_sources' => []])
        ->and($remove['Remove the files of the link']['ansible.builtin.file'])->toBeArray()
        ->and($remove['Remove the files of the link']['loop'])->toContain('/etc/systemd/system/yak-redis-link.socket', '/etc/systemd/system/yak-redis-link.service', '/usr/local/sbin/yak-redis-check');
});
