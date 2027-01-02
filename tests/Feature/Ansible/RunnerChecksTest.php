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

it('allows only networks that the access list of the sandboxes drops', function () {
    $ranges = fn (string $file): array => preg_match('/(?:RANGES|PRIVATE) = .*/', file_get_contents(base_path("ansible/roles/{$file}")), $line) === 1
        && preg_match_all('/"([0-9.\/]+)"/', $line[0], $cidrs) > 0 ? $cidrs[1] : [];

    expect($ranges('yak-runner-checks/files/networks.py'))->toBe($ranges('incus/files/private_ranges.py'))->toHaveCount(5);
});

it('takes a disk by its id', function () use ($check) {
    expect($check(['zfs_devices' => ['/dev/disk/by-id/nvme-A_B.1:0-part2', '/dev/sdb'], 'zfs_pool_sizes' => ['250G', ''], 'zfs_arc_maxes' => [8589934592, '']]))->toBe('');
});

it('refuses a wrong runner inventory with one sentence', function (array $change, string $sentence) use ($check) {
    expect($check($change))->toBe($sentence);
})->with([
    'bad name' => [['runners' => ['runner-1', 'Runner_2']], "The server name 'Runner_2' must match ^[a-z][a-z0-9-]{0,30}$ and must not be local."],
    'local' => [['runners' => ['runner-1', 'local']], "The server name 'local' must match ^[a-z][a-z0-9-]{0,30}$ and must not be local."],
    'default' => [['runners' => ['runner-1', 'default']], 'A runner server must not be named default.'],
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
    'public network' => [['subnets' => ['203.0.113.0/24', '10.102.0.0/24']], 'The network 203.0.113.0/24 of runner-1 is not private, so sandboxes of other servers could reach it.'],
    'address as network' => [['subnets' => ['10.101.0.5', '10.102.0.0/24']], "The yak_runner_subnet '10.101.0.5' of runner-1 is not a network."],
    'no network' => [['subnets' => ['', '10.102.0.0/24']], 'The runner runner-1 has no yak_runner_subnet.'],
    'number as network' => [['subnets' => [10, '10.102.0.0/24']], 'The yak_runner_subnet 10 of runner-1 is not a network.'],
    'host name as public address' => [['public_addresses' => ['yak.example', '198.51.100.2', '198.51.100.3']], "The public address 'yak.example' of yak is not an IPv4 address. Set yak_link_public_address for it."],
    'netmask instead of a prefix length' => [['subnets' => ['10.101.0.0/255.255.255.0', '10.102.0.0/24']], "The yak_runner_subnet '10.101.0.0/255.255.255.0' of runner-1 is not a network."],
    'number as link address' => [['addresses' => ['10.90.0.2', 5]], 'The yak_link_address 5 of runner-2 is not an address in the link network 10.90.0.0/24.'],
    'inventory name as public address' => [['public_addresses' => ['198.51.100.1', 'runner-1', '198.51.100.3']], "The public address 'runner-1' of runner-1 is not an IPv4 address. Set yak_link_public_address for it."],
    'device outside /dev' => [['zfs_devices' => ['/tmp/disk', '']], "The yak_runner_zfs_device '/tmp/disk' of runner-1 is not a device path under /dev."],
    'device with a command' => [['zfs_devices' => ['', '/dev/sdb; id']], "The yak_runner_zfs_device '/dev/sdb; id' of runner-2 is not a device path under /dev."],
    'device that leaves /dev' => [['zfs_devices' => ['/dev/../tmp/disk', '']], "The yak_runner_zfs_device '/dev/../tmp/disk' of runner-1 is not a device path under /dev."],
    'pool size with a command' => [['zfs_pool_sizes' => ['1G x', '']], "The yak_runner_zfs_pool_size '1G x' of runner-1 is not a size such as 250G."],
    'ARC limit with a unit' => [['zfs_arc_maxes' => ['8G', '']], "The yak_runner_zfs_arc_max '8G' of runner-1 is not a number of bytes."],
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

$play = function (array $runners, array $passwords, string $clock = 'yes', array $options = [], array $env = [], bool $checked = true) {
    $dir = storage_path('framework/testing/runner-checks-' . uniqid());
    File::ensureDirectoryExists($dir);

    // The real check plays without the vault of this checkout, and a stand-in for the main play.
    $real = collect(Yaml::parseFile(base_path('ansible/playbook.yml')))->keyBy('name');
    $vars = ['vars_files' => [base_path('ansible/group_vars/yak.yml')]];
    $checks = $vars + $real['Check the inventory'];
    $main = ['hosts' => $real['Provision Yak server']['hosts'], 'gather_facts' => false, 'tasks' => [
        ['name' => 'Stand-in main play', 'ansible.builtin.debug' => ['msg' => 'reached'], 'changed_when' => true, 'tags' => ['yak-container']],
    ]];
    // What a later play sees of a runner, after that runner answered a module.
    $later = ['hosts' => 'all', 'gather_facts' => false, 'tasks' => [
        ['name' => 'Answer', 'ansible.builtin.command' => 'true', 'changed_when' => false, 'when' => 'lies is defined'],
        ['name' => 'Show', 'ansible.builtin.debug' => ['msg' => "seen {{ inventory_hostname }} {{ yak_link_address | default('-') }} {{ groups['all'] | length }}{{ (' ' ~ yak_servers[inventory_hostname].subnet) if yak_servers | default('') is mapping else '' }}"]],
    ]];
    $plays = $checked ? [$checks, $vars + $real['Check the runners'], $main] : [];
    $plays[] = $vars + $later;
    File::put("{$dir}/play.yml", Yaml::dump($plays, 6));

    // Each server answers every module with the state of its clock, since a real module costs 0.2 s of processor time.
    // A runner marked `drift` has a wrong clock, and one marked `lies` adds facts of its own.
    $python = trim(Process::run('command -v python3')->output());
    $lies = array_fill_keys(['inventory_hostname', 'groups', 'yak_link_address', 'yak_runner_subnet', 'yak_link_public_address', 'yak_link_main', 'yak_servers'], 'faked');
    $answer = function (string $server, string $clock, array $more = []) use ($dir): array {
        $result = json_encode(['changed' => false, 'rc' => 0, 'stdout' => $clock, 'stderr' => ''] + $more);
        File::put("{$dir}/{$server}-python3", "#!/bin/sh\ncat <<'JSON'\n{$result}\nJSON\n");
        chmod("{$dir}/{$server}-python3", 0755);

        return ['ansible_python_interpreter' => "{$dir}/{$server}-python3"];
    };
    foreach ($runners as $name => $host) {
        $runners[$name] = $answer($name, isset($host['drift']) ? 'no' : $clock, isset($host['lies']) ? ['ansible_facts' => $lies] : []) + ($host ?? []);
    }

    // As in a real inventory: root on the servers, while the person who deploys is not root here.
    $local = ['ansible_connection' => 'local', 'ansible_python_interpreter' => $python, 'ansible_user' => 'root', 'ansible_remote_tmp' => "{$dir}/tmp"];
    File::put("{$dir}/hosts.yml", Yaml::dump(array_filter([
        'all' => ['hosts' => ['yak' => $answer('yak', $clock)], 'vars' => $local + ['yak_runner_redis_passwords' => $passwords, 'yak_link_public_address' => '198.51.100.1']],
        'yak_runners' => $runners === [] ? null : ['hosts' => $runners],
    ]), 6));

    try {
        return Process::env([
            'ANSIBLE_CONFIG' => base_path('ansible/ansible.cfg'),
            'ANSIBLE_CACHE_PLUGIN_CONNECTION' => "{$dir}/facts",
            'ANSIBLE_ROLES_PATH' => base_path('ansible/roles'),
            'ANSIBLE_HOME' => "{$dir}/home",
        ] + $env)->run(['ansible-playbook', '-i', "{$dir}/hosts.yml", "{$dir}/play.yml", ...$options]);
    } finally {
        File::deleteDirectory($dir);
    }
};

$withoutAnsible = fn () => Process::run('command -v ansible-playbook')->failed();

$runner = ['yak_link_address' => '10.90.0.2', 'yak_runner_subnet' => '10.101.0.0/24'];
$passwords = ['runner-1' => 'not-a-real-password'];
// Nothing listens on port 1, so the connection fails at once.
$offline = ['ansible_connection' => 'ssh', 'ansible_host' => '127.0.0.1', 'ansible_port' => 1] + $runner;

it('passes a good runner inventory and checks the clock', function () use ($play, $runner, $passwords) {
    $good = $play(['runner-1' => $runner], $passwords);

    expect($good->successful())->toBeTrue($good->output() . $good->errorOutput())
        ->and($good->output())->toContain('Check that the clock is synchronised')
        ->toContain('Stand-in main play');
})->skip($withoutAnsible, 'ansible-playbook is not installed');

it('passes a run that is limited to the main server', function () use ($play, $runner, $passwords) {
    $limited = $play(['runner-1' => $runner], $passwords, options: ['--limit', 'yak']);

    expect($limited->successful())->toBeTrue($limited->output());
})->skip($withoutAnsible, 'ansible-playbook is not installed');

it('checks nothing without runners', function () use ($play) {
    $none = $play([], [], clock: 'no');

    expect($none->successful())->toBeTrue($none->output() . $none->errorOutput())
        ->and($none->output())->toMatch('/ok=2 +changed=1/');
})->skip($withoutAnsible, 'ansible-playbook is not installed');

it('stops on a runner network that overlaps', function () use ($play, $runner, $passwords) {
    $overlap = $play(['runner-1' => ['yak_runner_subnet' => '10.100.0.0/24'] + $runner], $passwords);

    expect($overlap->failed())->toBeTrue()
        ->and($overlap->output())->toContain('overlaps the main server sandbox network');
})->skip($withoutAnsible, 'ansible-playbook is not installed');

it('names what a runner lacks', function () use ($play, $passwords) {
    $bare = $play(['runner-1' => null], $passwords);

    expect($bare->output())->toContain('has no yak_link_address')->toContain('has no yak_runner_subnet');
})->skip($withoutAnsible, 'ansible-playbook is not installed');

it('stops on a runner without a Redis password and shows no other one', function () use ($play, $runner, $passwords) {
    $password = $play(['runner-1' => $runner, 'runner-2' => ['yak_link_address' => '10.90.0.3', 'yak_runner_subnet' => '10.102.0.0/24']], $passwords, options: ['-vvv']);

    expect($password->failed())->toBeTrue()
        ->and($password->output())->toContain('Set yak_runner_redis_passwords.runner-2 in vault/secrets.yml.')
        ->not->toContain('not-a-real-password');
})->skip($withoutAnsible, 'ansible-playbook is not installed');

it('stops on a Redis password that is a number', function () use ($play, $runner) {
    $number = $play(['runner-1' => $runner], ['runner-1' => 1234], options: ['-vvv']);

    expect($number->failed())->toBeTrue()
        ->and($number->output())->toContain('Set yak_runner_redis_passwords.runner-1 in vault/secrets.yml.');
})->skip($withoutAnsible, 'ansible-playbook is not installed');

it('reaches the main play of an app deploy without an offline runner', function () use ($play, $offline, $passwords) {
    $deploy = $play(['runner-1' => $offline], $passwords, options: ['--tags', 'yak-container']);

    expect($deploy->successful())->toBeTrue($deploy->output())
        ->and($deploy->output())->toContain('Stand-in main play')->not->toContain('UNREACHABLE');
})->skip($withoutAnsible, 'ansible-playbook is not installed');

it('drops only the runner that cannot be set up', function (string $state, string $says) use ($play, $runner, $offline, $passwords) {
    $run = $play(['runner-1' => $state === 'offline' ? $offline : $runner + ['drift' => true]], $passwords);

    expect($run->output())->toContain($says)->toMatch('/yak +: ok=\\d+ +changed=1 /');
})->with([
    'offline' => ['offline', 'UNREACHABLE'],
    'wrong clock' => ['drift', 'The clock of runner-1 is not synchronised.'],
])->skip($withoutAnsible, 'ansible-playbook is not installed');

it('stops before the main play when the main server has a wrong clock', function () use ($play, $runner, $passwords) {
    $main = $play(['runner-1' => $runner], $passwords, clock: 'no');

    expect($main->output())->toContain('The clock of yak is not synchronised.')->not->toContain('Stand-in main play');
})->skip($withoutAnsible, 'ansible-playbook is not installed');

it('deploys the app although the main server has a wrong clock', function () use ($play, $runner, $passwords) {
    $app = $play(['runner-1' => $runner], $passwords, clock: 'no', options: ['--tags', 'yak-container']);

    expect($app->successful())->toBeTrue($app->output())
        ->and($app->output())->toContain('Stand-in main play');
})->skip($withoutAnsible, 'ansible-playbook is not installed');

$lying = $runner + ['lies' => true];
// With this setting on, what a runner reports does replace the inventory values.
$injected = ['ANSIBLE_INJECT_FACT_VARS' => 'true'];

it('keeps what a runner reports about itself away from the inventory values', function () use ($play, $lying, $passwords) {
    $run = $play(['runner-1' => $lying], $passwords);

    expect($run->successful())->toBeTrue($run->output())
        ->and($run->output())->toContain('seen runner-1 10.90.0.2 2 10.101.0.0/24');
})->skip($withoutAnsible, 'ansible-playbook is not installed');

it('lets the same runner replace them when facts are injected', function () use ($play, $lying, $passwords, $injected) {
    expect($play(['runner-1' => $lying], $passwords, env: $injected, checked: false)->output())->toContain('seen faked faked 2');
})->skip($withoutAnsible, 'ansible-playbook is not installed');

it('stops a run with injected facts', function () use ($play, $lying, $passwords, $injected) {
    $refused = $play(['runner-1' => $lying], $passwords, env: $injected);

    expect($refused->failed())->toBeTrue()
        ->and($refused->output())->toContain('Set inject_facts_as_vars = False under [defaults] in your ansible.cfg.')
        ->not->toContain('Stand-in main play');
})->skip($withoutAnsible, 'ansible-playbook is not installed');

it('turns off injected facts and reads none', function () {
    foreach (['ansible.cfg', 'ansible/ansible.cfg'] as $config) {
        expect(file_get_contents(base_path($config)))->toContain("\ninject_facts_as_vars = False\n");
    }

    // Every other name with this prefix would be a fact read the old way.
    $allowed = ['ansible_check_mode', 'ansible_connection', 'ansible_facts', 'ansible_failed_result', 'ansible_failed_task', 'ansible_host', 'ansible_pipelining', 'ansible_playbook_python', 'ansible_python_interpreter', 'ansible_user'];

    foreach (File::allFiles(base_path('ansible')) as $file) {
        if (! in_array($file->getExtension(), ['yml', 'yaml', 'j2'], true)) {
            continue;
        }

        preg_match_all('/\bansible_[a-z0-9_]+/', $file->getContents(), $names);
        expect(array_values(array_diff($names[0], $allowed)))->toBe([], $file->getRelativePathname())
            // Modules also inject facts without the prefix.
            ->and($file->getContents())->not->toMatch('/(?<!ansible_facts\.)\bgetent_passwd\[/');
    }
});
