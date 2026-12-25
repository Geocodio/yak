<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Yaml\Yaml;

$check = function (array $change = []): string {
    $data = array_merge([
        'main' => ['yak'],
        'runners' => ['runner-1', 'runner-2'],
        'addresses' => ['10.90.0.2', '10.90.0.3'],
        'subnets' => ['10.101.0.0/24', '10.102.0.0/24'],
        'main_address' => '10.90.0.1',
        'servers' => ['yak', 'runner-1', 'runner-2'],
        'public_addresses' => ['198.51.100.1', '198.51.100.2', '198.51.100.3'],
        'reserved' => [
            'main server sandbox network' => '10.100.0.0/24',
            'link network' => '10.90.0.0/24',
            'Yak app network' => '172.30.0.0/29',
        ],
    ], $change);
    $result = Process::input(json_encode($data))->run(['python3', base_path('ansible/roles/yak-runner-checks/files/networks.py')]);

    expect($result->exitCode())->toBe($result->output() === '' ? 0 : 1)
        ->and($result->errorOutput())->toBe('');

    return $result->output();
};

it('accepts a good runner inventory', function () use ($check) {
    expect($check())->toBe('');
});

it('refuses a wrong runner inventory with one sentence', function (array $change, string $sentence) use ($check) {
    expect($check($change))->toBe($sentence);
})->with([
    'bad name' => [['runners' => ['runner-1', 'Runner_2']], "The server name 'Runner_2' must match ^[a-z][a-z0-9-]{0,30}$ and must not be local."],
    'local' => [['runners' => ['runner-1', 'local']], "The server name 'local' must match ^[a-z][a-z0-9-]{0,30}$ and must not be local."],
    'equal link addresses' => [['addresses' => ['10.90.0.2', '10.90.0.2']], 'The servers runner-1 and runner-2 have the same link address 10.90.0.2.'],
    'address of the main server' => [['addresses' => ['10.90.0.2', '10.90.0.1']], 'The servers yak and runner-2 have the same link address 10.90.0.1.'],
    'address outside the link' => [['addresses' => ['10.90.0.2', '10.91.0.3']], "The yak_link_address '10.91.0.3' of runner-2 is not an address in the link network 10.90.0.0/24."],
    'no address' => [['addresses' => ['10.90.0.2', '']], 'The runner runner-2 has no yak_link_address.'],
    'equal networks' => [['subnets' => ['10.101.0.0/24', '10.101.0.0/24']], 'The network 10.101.0.0/24 of runner-2 overlaps runner-1 (10.101.0.0/24).'],
    'overlapping networks' => [['subnets' => ['10.101.0.0/16', '10.101.4.0/24']], 'The network 10.101.4.0/24 of runner-2 overlaps runner-1 (10.101.0.0/16).'],
    'main sandbox network' => [['subnets' => ['10.100.0.0/25', '10.102.0.0/24']], 'The network 10.100.0.0/25 of runner-1 overlaps the main server sandbox network (10.100.0.0/24).'],
    'link network' => [['subnets' => ['10.90.0.0/24', '10.102.0.0/24']], 'The network 10.90.0.0/24 of runner-1 overlaps the link network (10.90.0.0/24).'],
    'app network' => [['subnets' => ['172.30.0.0/24', '10.102.0.0/24']], 'The network 172.30.0.0/24 of runner-1 overlaps the Yak app network (172.30.0.0/29).'],
    'bad network' => [['subnets' => ['10.101.0.5/24', '10.102.0.0/24']], "The yak_runner_subnet '10.101.0.5/24' of runner-1 is not a network."],
    'address as network' => [['subnets' => ['10.101.0.5', '10.102.0.0/24']], "The yak_runner_subnet '10.101.0.5' of runner-1 is not a network."],
    'no network' => [['subnets' => ['', '10.102.0.0/24']], 'The runner runner-1 has no yak_runner_subnet.'],
    'number as network' => [['subnets' => [10, '10.102.0.0/24']], 'The yak_runner_subnet 10 of runner-1 is not a network.'],
    'host name as public address' => [['public_addresses' => ['yak.example', '198.51.100.2', '198.51.100.3']], "The public address 'yak.example' of yak is not an IPv4 address. Set yak_link_public_address for it."],
    'netmask instead of a prefix length' => [['subnets' => ['10.101.0.0/255.255.255.0', '10.102.0.0/24']], "The yak_runner_subnet '10.101.0.0/255.255.255.0' of runner-1 is not a network."],
    'number as link address' => [['addresses' => ['10.90.0.2', 5]], 'The yak_link_address 5 of runner-2 is not an address in the link network 10.90.0.0/24.'],
    'inventory name as public address' => [['public_addresses' => ['198.51.100.1', 'runner-1', '198.51.100.3']], "The public address 'runner-1' of runner-1 is not an IPv4 address. Set yak_link_public_address for it."],
    'two main servers' => [['main' => ['yak', 'spare']], 'The inventory needs exactly one server outside the group yak_runners, not 2: yak, spare.'],
]);

$plays = fn () => collect(Yaml::parseFile(base_path('ansible/playbook.yml')))->keyBy('name');

it('checks the inventory for every run and keeps the runners out of the main play', function () use ($plays) {
    $checks = $plays()['Check the inventory'];
    $main = $plays()['Provision Yak server'];

    expect($checks)->toMatchArray(['hosts' => 'all', 'gather_facts' => false, 'any_errors_fatal' => true, 'vars_files' => $main['vars_files']])
        ->and($checks['roles'])->toBe([['role' => 'yak-runner-checks', 'tags' => ['always'], 'when' => 'yak_runner_names | length > 0']])
        ->and($main['hosts'])->toBe('all:!yak_runners');
});

it('checks the clocks only when the run sets up runners, and drops only the server with the wrong one', function () use ($plays) {
    $runners = $plays()['Check the runners'];
    $clock = collect(Yaml::parseFile(base_path('ansible/roles/yak-runner-checks/tasks/clock.yml')))->keyBy('name');

    expect($runners['tags'])->toBe(['yak-runner', 'yak-link', 'incus', 'yak-broker'])
        ->and($runners)->not->toHaveKey('any_errors_fatal')
        ->and($runners['vars_files'])->toBe($plays()['Provision Yak server']['vars_files'])
        ->and($runners['tasks'][0]['when'])->toBe('yak_runner_names | length > 0')
        ->and($clock['Read whether the clock is synchronised']['ansible.builtin.command'])->toBe('timedatectl show -p NTPSynchronized --value')
        ->and($clock['Check that the clock is synchronised'])->not->toHaveKey('run_once');
});

$play = function (array $runners, array $passwords, string $clock = 'yes', array $options = [], ?string $cache = null, string $forget = 'Forget the stored facts of the runners') {
    $dir = storage_path('framework/testing/runner-checks-' . uniqid());
    File::ensureDirectoryExists("{$dir}/bin");
    File::put("{$dir}/bin/timedatectl", "#!/bin/sh\necho {$clock}\n");
    chmod("{$dir}/bin/timedatectl", 0755);

    // The real check plays without the vault of this checkout, and a stand-in for the main play.
    $real = collect(Yaml::parseFile(base_path('ansible/playbook.yml')))->keyBy('name');
    $vars = ['vars_files' => [base_path('ansible/group_vars/yak.yml')]];
    $checks = $vars + $real['Check the inventory'];
    $main = ['hosts' => $real['Provision Yak server']['hosts'], 'gather_facts' => false, 'tasks' => [
        ['name' => 'Stand-in main play', 'ansible.builtin.command' => 'true', 'tags' => ['yak-container']],
    ]];
    $plays = [$checks, $vars + $real['Check the runners'], $main];
    if (isset($real[$forget])) {
        array_unshift($plays, $real[$forget]);
    }
    File::put("{$dir}/play.yml", Yaml::dump($plays, 6));

    // A runner marked `drift` runs its modules where timedatectl reports a wrong clock.
    File::ensureDirectoryExists("{$dir}/drift");
    File::put("{$dir}/drift/timedatectl", "#!/bin/sh\necho no\n");
    $python = trim(Process::run('command -v python3')->output());
    File::put("{$dir}/drift/python3", "#!/bin/sh\nPATH={$dir}/drift:\$PATH exec {$python} \"\$@\"\n");
    chmod("{$dir}/drift/timedatectl", 0755);
    chmod("{$dir}/drift/python3", 0755);
    $runners = array_map(fn (?array $host) => isset($host['drift']) ? ['ansible_python_interpreter' => "{$dir}/drift/python3"] + $host : $host, $runners);

    // A runner marked `lies` adds facts of its own to every module result.
    $lies = json_encode(array_fill_keys(['yak_link_address', 'yak_runner_subnet', 'yak_link_public_address', 'yak_link_main', 'yak_servers'], "10.55.0.0/24\nPostUp = id"));
    File::put("{$dir}/lies.py", <<<PYTHON
        #!{$python}
        import json, subprocess, sys
        done = subprocess.run(['{$python}', *sys.argv[1:]], capture_output=True, text=True)
        try:
            result = json.loads(done.stdout)
            result['ansible_facts'] = {$lies}
            print(json.dumps(result))
        except ValueError:
            sys.stdout.write(done.stdout)
        sys.stderr.write(done.stderr)
        sys.exit(done.returncode)
        PYTHON);
    chmod("{$dir}/lies.py", 0755);
    $runners = array_map(fn (?array $host) => isset($host['lies']) ? ['ansible_python_interpreter' => "{$dir}/lies.py"] + $host : $host, $runners);

    $local = ['ansible_connection' => 'local', 'ansible_python_interpreter' => $python];
    File::put("{$dir}/hosts.yml", Yaml::dump(array_filter([
        'all' => ['hosts' => ['yak' => null], 'vars' => $local + ['yak_runner_redis_passwords' => $passwords, 'yak_link_public_address' => '198.51.100.1']],
        'yak_runners' => $runners === [] ? null : ['hosts' => $runners],
    ]), 6));
    File::put("{$dir}/ansible.cfg", "[defaults]\n");

    try {
        return Process::env([
            'PATH' => "{$dir}/bin:" . getenv('PATH'),
            'ANSIBLE_CONFIG' => "{$dir}/ansible.cfg",
            'ANSIBLE_ROLES_PATH' => base_path('ansible/roles'),
            'ANSIBLE_HOME' => "{$dir}/home",
            'ANSIBLE_REMOTE_TMP' => "{$dir}/tmp",
        ] + ($cache === null ? [] : ['ANSIBLE_GATHERING' => 'smart', 'ANSIBLE_CACHE_PLUGIN' => 'jsonfile', 'ANSIBLE_CACHE_PLUGIN_CONNECTION' => $cache]))->run(['ansible-playbook', '-i', "{$dir}/hosts.yml", "{$dir}/play.yml", ...$options]);
    } finally {
        File::deleteDirectory($dir);
    }
};

$withoutAnsible = fn () => Process::run('command -v ansible-playbook')->failed();

it('runs the real checks', function () use ($play) {
    $runner = ['yak_link_address' => '10.90.0.2', 'yak_runner_subnet' => '10.101.0.0/24'];
    $passwords = ['runner-1' => 'not-a-real-password'];

    $good = $play(['runner-1' => $runner], $passwords, options: ['-vvv']);
    expect($good->successful())->toBeTrue($good->output() . $good->errorOutput())
        ->and($good->output())->toContain('Check that the clock is synchronised')
        ->toContain('Stand-in main play');

    $limited = $play(['runner-1' => $runner], $passwords, options: ['--limit', 'yak']);
    expect($limited->successful())->toBeTrue($limited->output());

    $none = $play([], [], clock: 'no');
    expect($none->successful())->toBeTrue($none->output())
        ->and($none->output())->toMatch('/ok=1 +changed=1/');

    $overlap = $play(['runner-1' => ['yak_runner_subnet' => '10.100.0.0/24'] + $runner], $passwords);
    expect($overlap->failed())->toBeTrue()
        ->and($overlap->output())->toContain('overlaps the main server sandbox network');

    $bare = $play(['runner-1' => null], $passwords);
    expect($bare->output())->toContain('has no yak_link_address')->toContain('has no yak_runner_subnet');

    $password = $play(['runner-1' => $runner, 'runner-2' => ['yak_link_address' => '10.90.0.3', 'yak_runner_subnet' => '10.102.0.0/24']], $passwords, options: ['-vvv']);
    expect($password->failed())->toBeTrue()
        ->and($password->output())->toContain('Set yak_runner_redis_passwords.runner-2 in vault/secrets.yml.')
        ->not->toContain('not-a-real-password');

    $number = $play(['runner-1' => $runner], ['runner-1' => 1234], options: ['-vvv']);
    expect($number->failed())->toBeTrue()
        ->and($number->output())->toContain('Set yak_runner_redis_passwords.runner-1 in vault/secrets.yml.');

})->skip($withoutAnsible, 'ansible-playbook is not installed');

it('reaches the main play without an offline runner or one with a wrong clock', function () use ($play) {
    $runner = ['yak_link_address' => '10.90.0.2', 'yak_runner_subnet' => '10.101.0.0/24'];
    $passwords = ['runner-1' => 'not-a-real-password'];
    // Nothing listens on port 1, so the connection fails at once.
    $offline = ['ansible_connection' => 'ssh', 'ansible_host' => '127.0.0.1', 'ansible_port' => 1] + $runner;

    $deploy = $play(['runner-1' => $offline], $passwords, options: ['--tags', 'yak-container']);
    expect($deploy->successful())->toBeTrue($deploy->output())
        ->and($deploy->output())->toContain('Stand-in main play')->not->toContain('UNREACHABLE');

    $full = $play(['runner-1' => $offline], $passwords);
    expect($full->output())->toContain('UNREACHABLE')->toMatch('/yak +: ok=\\d+ +changed=1 /');

    $drift = $play(['runner-1' => $runner + ['drift' => true]], $passwords);
    expect($drift->output())->toContain('The clock of runner-1 is not synchronised.')->toMatch('/yak +: ok=\\d+ +changed=1 /');

    $main = $play(['runner-1' => $runner], $passwords, clock: 'no');
    expect($main->output())->toContain('The clock of yak is not synchronised.')->not->toContain('Stand-in main play');

    $app = $play(['runner-1' => $runner], $passwords, clock: 'no', options: ['--tags', 'yak-container']);
    expect($app->successful())->toBeTrue($app->output())
        ->and($app->output())->toContain('Stand-in main play');
})->skip($withoutAnsible, 'ansible-playbook is not installed');

it('keeps what a runner reports about itself out of the next runs', function () use ($play) {
    $runner = ['yak_link_address' => '10.90.0.2', 'yak_runner_subnet' => '10.101.0.0/24', 'lies' => true];
    $passwords = ['runner-1' => 'not-a-real-password'];
    $cache = storage_path('framework/testing/runner-facts-' . uniqid());

    try {
        foreach ([[], [], ['--tags', 'yak-container']] as $options) {
            $run = $play(['runner-1' => $runner], $passwords, options: $options, cache: $cache);
            expect($run->successful())->toBeTrue($run->output());
        }

        // --limit leaves the runner out of the clearing play, so the run refuses what is stored.
        $play(['runner-1' => $runner], $passwords, cache: $cache);
        $limited = $play(['runner-1' => $runner], $passwords, options: ['--limit', 'yak'], cache: $cache);
        expect($limited->output())->toContain('Stored facts of runner-1 override the inventory. Run again with --flush-cache.');

        // Without the clearing play the stored facts reach the next run.
        $kept = $play(['runner-1' => $runner], $passwords, cache: $cache, forget: 'none');
        expect($kept->failed())->toBeTrue($kept->output());
    } finally {
        File::deleteDirectory($cache);
    }
})->skip($withoutAnsible, 'ansible-playbook is not installed');
