<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\AnsibleRender;

$role = fn (string $path): string => base_path("ansible/roles/incus/{$path}");

$runnerPlay = fn (): array => collect(Yaml::parseFile(base_path('ansible/playbook.yml')))->firstWhere('name', 'Set up the runners');

$withoutAnsible = fn () => Process::run('command -v ansible-playbook')->failed();

/**
 * Renders the access list of the main server and of a runner with the tasks of the role and the
 * values of the runner play, for made-up facts.
 *
 * @param  array<string, list<string>>  $addresses  the IPv4 addresses that each server reports
 * @return array<string, string> the rendered file per server
 */
$renderAcl = function (array $addresses, bool $withRunner) use ($role, $runnerPlay): array {
    static $rendered = [];
    $case = json_encode([$addresses, $withRunner]);
    if (isset($rendered[$case])) {
        return $rendered[$case];
    }

    $dir = storage_path('framework/testing/incus-runner-' . uniqid());
    File::ensureDirectoryExists($dir);

    $runnerValues = collect($runnerPlay()['roles'])->firstWhere('role', 'incus')['vars'];
    $names = ['Compute the sandbox ACL address sets', 'Compute the private ranges without the addresses that sandboxes use', 'Set the private ranges fact'];
    $tasks = collect(Yaml::parseFile($role('tasks/main.yml')))->whereIn('name', $names)->map(function (array $task) use ($role): array {
        // A play outside the role does not find its files, and only gathered facts are in ansible_facts.
        $task = json_decode(str_replace('ansible_facts', 'reported', json_encode($task, JSON_UNESCAPED_SLASHES)), true);
        if (isset($task['ansible.builtin.script'])) {
            $task['ansible.builtin.script'] = str_replace('private_ranges.py', $role('files/private_ranges.py'), $task['ansible.builtin.script']);
        }

        return $task;
    })->values()->all();
    $tasks[] = AnsibleRender::template('{{ inventory_hostname }}', $role('templates/yak-sandbox-acl.yaml.j2'));

    $local = ['ansible_connection' => 'local', 'ansible_python_interpreter' => trim(Process::run('command -v python3')->output()), 'ansible_remote_tmp' => "{$dir}/tmp"];
    $hosts = [];
    foreach ($addresses as $name => $reported) {
        $hosts[$name] = ['reported' => ['all_ipv4_addresses' => $reported] + (in_array('10.90.0.1', $reported) ? ['wg_yak' => []] : [])];
    }
    $inventory = ['all' => [
        // Inventory values lose against everything else, as role defaults do.
        'vars' => $local + Yaml::parseFile($role('defaults/main.yml')),
        'hosts' => ['yak' => $hosts['yak']],
    ]];
    if ($withRunner) {
        $inventory['yak_runners'] = ['hosts' => ['runner-1' => $hosts['runner-1']]];
    }

    $base = ['gather_facts' => false, 'vars_files' => [base_path('ansible/group_vars/yak.yml')]];
    $plays = [$base + ['hosts' => 'yak', 'tasks' => $tasks]];
    if ($withRunner) {
        $servers = ['yak' => ['public' => '198.51.100.11'], 'runner-1' => ['public' => '198.51.100.12', 'link' => '10.90.0.2', 'subnet' => '10.101.0.0/24']];
        $plays[] = $base + ['hosts' => 'runner-1', 'tasks' => [
            ['name' => 'Pin', 'ansible.builtin.set_fact' => ['yak_servers' => $servers, 'yak_link_main' => 'yak']],
            ['name' => 'Access list', 'block' => $tasks, 'vars' => $runnerValues],
        ]];
    }

    File::put("{$dir}/hosts.yml", Yaml::dump($inventory, 8));
    File::put("{$dir}/play.yml", Yaml::dump($plays, 10, 2, Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK));
    File::put("{$dir}/ansible.cfg", "[defaults]\ninject_facts_as_vars = False\n");

    try {
        $result = Process::env(['ANSIBLE_CONFIG' => "{$dir}/ansible.cfg", 'ANSIBLE_HOME' => "{$dir}/home"])
            ->run(['ansible-playbook', '-i', "{$dir}/hosts.yml", "{$dir}/play.yml"]);
        expect($result->successful())->toBeTrue($result->output() . $result->errorOutput());

        return $rendered[$case] = AnsibleRender::files($result->output());
    } finally {
        File::deleteDirectory($dir);
    }
};

/**
 * What Incus does with a connection out of a sandbox: a drop rule beats every allow rule.
 */
$verdict = function (string $acl, string $address, string $protocol, int $port = 0): string {
    $matches = function (array $rule) use ($address, $protocol, $port): bool {
        if (isset($rule['protocol']) && $rule['protocol'] !== ($protocol === 'icmp' ? 'icmp4' : $protocol)) {
            return false;
        }
        $inRange = fn (string $range): bool => $port >= (int) explode('-', $range)[0] && $port <= (int) (explode('-', $range)[1] ?? $range);
        if (isset($rule['destination_port']) && collect(explode(',', $rule['destination_port']))->doesntContain($inRange)) {
            return false;
        }

        return ! isset($rule['destination']) || collect(explode(',', $rule['destination']))->contains(function (string $cidr) use ($address): bool {
            [$network, $bits] = explode('/', $cidr);

            return (ip2long($address) >> (32 - (int) $bits)) === (ip2long($network) >> (32 - (int) $bits));
        });
    };
    $hits = collect(Yaml::parse($acl)['egress'])->filter($matches)->pluck('action');

    return $hits->contains('drop') ? 'drop' : ($hits->first() ?? 'allow');
};

$unlinked = ['yak' => ['198.51.100.11', '10.100.0.1', '172.17.0.1']];

it('closes the addresses of the main server to its sandboxes', function () use ($renderAcl, $unlinked) {
    expect($renderAcl($unlinked, false)['yak'])->toContain("destination: 198.51.100.11/32,172.17.0.1/32\n")->not->toContain('10.90.0.1');
})->skip($withoutAnsible, 'ansible-playbook is not installed');

it('leaves the access list of the main server alone when it gets a link address', function (array $runners) use ($renderAcl, $unlinked) {
    $linked = ['yak' => ['198.51.100.11', '10.90.0.1', '10.100.0.1', '172.17.0.1']] + $runners;

    expect($renderAcl($linked, $runners !== [])['yak'])->toBe($renderAcl($unlinked, false)['yak']);
})->with([
    'with a runner' => [['runner-1' => ['198.51.100.12', '10.90.0.2']]],
    // Facts from the cache still name the link after the last runner left.
    'after the last runner left' => [[]],
])->skip($withoutAnsible, 'ansible-playbook is not installed');

it('gives the sandboxes of a runner only DNS, DHCP and the proxy', function () use ($renderAcl, $verdict) {
    $acl = $renderAcl(['yak' => ['198.51.100.11'], 'runner-1' => ['198.51.100.12', '10.90.0.2', '10.101.0.1']], true)['runner-1'];

    expect(collect(Yaml::parse($acl)['ingress'])->pluck('source')->all())->toBe(['10.101.0.1/32', '10.90.0.1/32']);

    foreach ([['10.101.0.1', 'udp', 53], ['10.101.0.1', 'udp', 67], ['10.101.0.1', 'tcp', 53], ['10.100.0.1', 'tcp', 8787], ['1.1.1.1', 'tcp', 443]] as $open) {
        expect($verdict($acl, ...$open))->toBe('allow', implode(' ', $open));
    }

    $closed = [
        ['10.101.0.1', 'tcp', 8787], ['10.101.0.1', 'tcp', 22], ['10.101.0.1', 'tcp', 8443], ['10.101.0.1', 'icmp'],
        ['10.100.0.1', 'tcp', 22], ['10.100.0.1', 'tcp', 53], ['10.100.0.1', 'tcp', 8786], ['10.100.0.1', 'tcp', 8788], ['10.100.0.1', 'udp', 53], ['10.100.0.1', 'icmp'],
        ['10.90.0.1', 'tcp', 22], ['10.90.0.1', 'tcp', 8787], ['10.90.0.2', 'tcp', 8443], ['10.100.0.2', 'tcp', 80], ['10.101.0.2', 'tcp', 80],
        ['198.51.100.11', 'tcp', 443], ['198.51.100.12', 'tcp', 22],
    ];
    foreach ($closed as $target) {
        expect($verdict($acl, ...$target))->toBe('drop', implode(' ', $target));
    }
})->skip($withoutAnsible, 'ansible-playbook is not installed');

it('lets the main server reach the sandboxes of a runner, and no sandbox those of another server', function () use ($renderAcl, $verdict) {
    $acls = $renderAcl(['yak' => ['198.51.100.11', '10.90.0.1', '10.100.0.1'], 'runner-1' => ['198.51.100.12', '10.90.0.2', '10.101.0.1']], true);

    // What the main server opens arrives from its link address: every port of a sandbox, as on the main server.
    $fromMain = collect(Yaml::parse($acls['runner-1'])['ingress'])->firstWhere('source', '10.90.0.1/32');
    expect($fromMain)->toBe(['action' => 'allow', 'state' => 'enabled', 'source' => '10.90.0.1/32']);

    // Out of the sandbox: another runner, the main server and the link are closed in both directions.
    $closed = [
        'yak' => ['10.101.0.5', '10.102.0.5', '10.100.0.5', '10.90.0.1', '10.90.0.2'],
        'runner-1' => ['10.100.0.5', '10.102.0.5', '10.101.0.5', '10.90.0.1', '10.90.0.3'],
    ];
    foreach ($closed as $server => $targets) {
        foreach ($targets as $target) {
            foreach ([['tcp', 22], ['tcp', 3000], ['tcp', 8787], ['udp', 53], ['icmp']] as $traffic) {
                expect($verdict($acls[$server], $target, ...$traffic))->toBe('drop', "{$server} to {$target} " . implode(' ', $traffic));
            }
        }

        // Into the sandbox: the gateway of its own server, and on a runner the main server.
        expect(collect(Yaml::parse($acls[$server])['ingress'])->pluck('source')->all())
            ->toBe($server === 'yak' ? ['10.100.0.1/32'] : ['10.101.0.1/32', '10.90.0.1/32']);
    }

    // The second barrier: the main server forwards only answers from the link, and a runner takes its address from the link only.
    $rules = fn (string $path): array => array_map(trim(...), explode("\n", str_replace(
        ['{{ yak_link_interface }}', '{{ yak_link_main_address }}'], ['wg-yak', '10.90.0.1'], File::get(base_path("ansible/roles/{$path}")),
    )));
    $forward = $rules('yak-link/templates/yak-link.nft.j2');
    $answers = array_search('iifname "wg-yak" ct state established,related accept', $forward);
    expect($answers)->toBeInt()
        ->and($forward[$answers + 1])->toBe('iifname "wg-yak" drop')
        ->and($rules('incus/templates/yak-runner.nft.j2'))->toContain('ip saddr 10.90.0.1 iifname != "wg-yak" drop');
})->skip($withoutAnsible, 'ansible-playbook is not installed');

it('carves several addresses out of the private ranges', function () use ($role) {
    $result = Process::run(['python3', $role('files/private_ranges.py'), '10.101.0.1', '10.100.0.1']);
    $cidrs = explode(',', trim($result->output()));
    $covers = fn (string $ip): int => collect($cidrs)->filter(function (string $cidr) use ($ip): bool {
        [$network, $bits] = explode('/', $cidr);

        return (ip2long($ip) >> (32 - (int) $bits)) === (ip2long($network) >> (32 - (int) $bits));
    })->count();

    expect($covers('10.101.0.1') + $covers('10.100.0.1'))->toBe(0)
        ->and([$covers('10.101.0.2'), $covers('10.100.0.2'), $covers('10.90.0.1'), $covers('192.168.1.1')])->toBe([1, 1, 1, 1]);
});

it('sets up the runners between the link and the main play', function () use ($runnerPlay) {
    $names = array_column(Yaml::parseFile(base_path('ansible/playbook.yml')), 'name');
    $play = $runnerPlay();

    expect(array_search('Set up the runners', $names))->toBe(array_search('Link the servers', $names) + 1)
        ->and($play)->toMatchArray(['hosts' => 'all', 'gather_facts' => false, 'force_handlers' => true, 'tags' => ['yak-runner', 'incus', 'sandbox']])
        ->and($play['pre_tasks'][0])->toMatchArray(['ansible.builtin.meta' => 'end_host', 'when' => 'inventory_hostname not in yak_runner_names', 'tags' => 'always'])
        ->and(array_column($play['roles'], 'role'))->toBe(['base', 'admin-users', 'incus', 'yak-broker'])
        ->and($play['roles'][0]['vars']['ufw_allowed_ports'])->toBe(['22']);
});

it('keeps the auth proxy rules on the main server and builds no base image on a runner', function () use ($role) {
    $tasks = collect(Yaml::parseFile($role('tasks/main.yml')))->keyBy('name');

    foreach (['Allow the sandbox bridge to reach the auth proxy', 'Allow the Yak container to reach the auth proxy'] as $name) {
        expect($tasks[$name]['when'])->toBe('inventory_hostname not in yak_runner_names');
    }
    expect($tasks['Check if base template exists at current version']['when'])->toBe('yak_sandbox_build_base')
        ->and($tasks['Set up what only a runner server needs']['when'])->toBe('inventory_hostname in yak_runner_names')
        ->and(substr_count(file_get_contents($role('tasks/main.yml')), 'base_template_check.rc != 0'))->toBe(0);
});

it('opens HTTP/3 only where port 443 is open', function () {
    $task = collect(Yaml::parseFile(base_path('ansible/roles/base/tasks/main.yml')))->firstWhere('name', 'Allow HTTP/3 through UFW');

    expect($task['when'])->toBe("'443' in (ufw_allowed_ports | map('string'))");
});

it('lets only the main server reach the Incus API and keeps the client key on it', function () use ($role) {
    $tasks = collect(Yaml::parseFile($role('tasks/runner.yml')))->keyBy('name');

    expect($tasks['Let only the main server reach the Incus API']['community.general.ufw'])->toMatchArray([
        'interface' => '{{ yak_link_interface }}', 'from_ip' => '{{ yak_link_main_address }}', 'to_port' => '{{ yak_incus_port }}',
    ]);

    $onMain = ['Make the client certificate of the main server', 'Set the rights of the client certificate and key', 'Read the client certificate of the main server'];
    foreach ($onMain as $name) {
        expect($tasks[$name]['delegate_to'])->toBe('{{ yak_link_main }}');
    }
    // Only the certificate is ever read, so the key cannot show up anywhere.
    expect($tasks[$onMain[2]]['ansible.builtin.slurp']['src'])->toEndWith('/client.crt')
        ->and($tasks[$onMain[0]]['throttle'])->toBe(1)
        ->and(file_get_contents(base_path('ansible/roles/yak-link/tasks/remove.yml')))->toContain('"{{ yak_incus_client_path }}"');
});

it('masquerades only what leaves for the internet and never sends the proxy traffic past the link', function () use ($role) {
    expect(file_get_contents($role('templates/yak-runner.nft.j2')))
        ->toContain('oifname != { "{{ yak_link_interface }}", "yak-sandbox" } masquerade')
        ->toContain('ip saddr {{ yak_link_main_address }} iifname != "{{ yak_link_interface }}" drop')
        ->toContain('ip daddr {{ yak_sandbox_proxy_host }} oifname != "{{ yak_link_interface }}" drop')
        ->toContain('ip daddr { {{ yak_link_main_address }}, {{ yak_sandbox_proxy_host }} } oifname != "{{ yak_link_interface }}" drop')
        ->toContain('iifname "{{ yak_link_interface }}" tcp flags syn tcp option maxseg size set rt mtu')
        ->toContain('oifname "{{ yak_link_interface }}" tcp flags syn tcp option maxseg size set rt mtu')
        ->not->toContain('flush ruleset');
});

/**
 * The ZFS commands of the role as each server would run them. Nothing runs them: they are only written out.
 */
$renderZfs = function (array $groupVars, array $zfs) use ($role, $runnerPlay): array {
    $dir = storage_path('framework/testing/incus-zfs-' . uniqid());
    File::ensureDirectoryExists($dir);

    $runnerValues = collect($runnerPlay()['roles'])->firstWhere('role', 'incus')['vars'];
    $tasks = collect(Yaml::parseFile($role('tasks/main.yml')))->keyBy('name');
    $render = [];
    foreach (['dedicated' => 'Create ZFS pool on dedicated disk', 'file' => 'Create ZFS pool using a file (fallback when no dedicated disk)', 'arc' => 'Apply ZFS ARC limit immediately'] as $key => $name) {
        $command = $tasks[$name]['ansible.builtin.command'] ?? $tasks[$name]['ansible.builtin.shell'];
        $when = implode(' and ', (array) str_replace('zpool_check.rc != 0 and ', '', $tasks[$name]['when'] ?? 'true'));
        $render[] = AnsibleRender::content("{{ inventory_hostname }}.{$key}", "={% if {$when} %}{$command}{% endif %}");
    }

    $local = ['ansible_connection' => 'local', 'ansible_python_interpreter' => trim(Process::run('command -v python3')->output()), 'ansible_remote_tmp' => "{$dir}/tmp"];
    File::put("{$dir}/hosts.yml", Yaml::dump(['all' => [
        'vars' => $local + Yaml::parseFile($role('defaults/main.yml')),
        'hosts' => ['yak' => null, 'runner-1' => null],
    ]], 8));
    File::put("{$dir}/group.yml", Yaml::dump($groupVars ?: new stdClass, 4, 2, Yaml::DUMP_OBJECT_AS_MAP));
    $base = ['gather_facts' => false, 'vars_files' => ["{$dir}/group.yml"]];
    File::put("{$dir}/play.yml", Yaml::dump([
        $base + ['hosts' => 'yak', 'tasks' => $render],
        $base + ['hosts' => 'runner-1', 'tasks' => [
            ['name' => 'Pin', 'ansible.builtin.set_fact' => ['yak_link_main' => 'yak', 'yak_servers' => [
                'yak' => ['public' => '198.51.100.11'],
                'runner-1' => ['public' => '198.51.100.12', 'subnet' => '10.101.0.0/24'] + $zfs + ['zfs_device' => '', 'zfs_pool_size' => '', 'zfs_arc_max' => ''],
            ]]],
            ['name' => 'ZFS', 'block' => $render, 'vars' => $runnerValues],
        ]],
    ], 10, 2, Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK));
    File::put("{$dir}/ansible.cfg", "[defaults]\n");

    try {
        $result = Process::env(['ANSIBLE_CONFIG' => "{$dir}/ansible.cfg", 'ANSIBLE_HOME' => "{$dir}/home"])
            ->run(['ansible-playbook', '-i', "{$dir}/hosts.yml", "{$dir}/play.yml"]);
        expect($result->successful())->toBeTrue($result->output() . $result->errorOutput());
        $files = AnsibleRender::files($result->output());

        return collect(['yak', 'runner-1'])->mapWithKeys(fn (string $host) => [$host => collect(['dedicated', 'file', 'arc'])
            ->mapWithKeys(fn (string $key) => [$key => $files["{$host}.{$key}"]])->all()])->all();
    } finally {
        File::deleteDirectory($dir);
    }
};

$mainDisk = ['incus_zfs_device' => '/dev/main-disk', 'incus_zfs_pool_size' => '250G', 'incus_zfs_arc_max' => '111'];

it('gives a runner its own disk and never the one of the main server', function () use ($renderZfs, $mainDisk) {
    $own = $renderZfs($mainDisk, ['zfs_device' => '/dev/runner-disk', 'zfs_arc_max' => '222']);
    expect($own['runner-1']['dedicated'])->toContain('incus-pool /dev/runner-disk')->not->toContain('main-disk')
        ->and($own['runner-1']['file'])->toBe('=')
        ->and($own['runner-1']['arc'])->toContain('echo 222 ')
        ->and($own['yak']['dedicated'])->toContain('incus-pool /dev/main-disk');
})->skip($withoutAnsible, 'ansible-playbook is not installed');

it('gives a runner without a disk a file pool and never the disk of the main server', function () use ($renderZfs, $mainDisk) {
    $none = $renderZfs($mainDisk, ['zfs_pool_size' => '40G']);
    expect($none['runner-1']['dedicated'])->toBe('=')
        ->and($none['runner-1']['file'])->toContain('truncate -s 40G ')->not->toContain('main-disk')
        ->and($none['runner-1']['arc'])->toContain('echo 111 ');
})->skip($withoutAnsible, 'ansible-playbook is not installed');

it('uses the file pool without a device, or with an empty one', function (array $groupVars) use ($renderZfs) {
    $rendered = $renderZfs($groupVars, []);

    foreach (['yak', 'runner-1'] as $host) {
        expect($rendered[$host]['dedicated'])->toBe('=')
            ->and($rendered[$host]['file'])->toContain('truncate -s 100G ')
            ->and($rendered[$host]['arc'])->toContain('echo 8589934592 ');
    }
})->with(['not defined' => [[]], 'empty' => [['incus_zfs_device' => '']]])->skip($withoutAnsible, 'ansible-playbook is not installed');

it('stops on a runner whose sandbox network has another subnet', function () use ($role) {
    $task = collect(Yaml::parseFile($role('tasks/main.yml')))->firstWhere('name', 'Check that the sandbox network of the runner has its yak_runner_subnet');

    expect($task['ansible.builtin.assert']['that'])->toBe("(incus_network_check.stdout | from_yaml).config['ipv4.address'] == yak_sandbox_address")
        ->and($task['when'])->toBe(['inventory_hostname in yak_runner_names', 'incus_network_check.rc == 0']);
});

it('trusts exactly one certificate under its name', function (array $trusted, array $calls) use ($role) {
    $dir = storage_path('framework/testing/incus-trust-' . uniqid());
    File::ensureDirectoryExists($dir);
    // trust.py hashes the bytes inside the PEM lines, so any bytes do.
    File::put("{$dir}/client.crt", "-----BEGIN CERTIFICATE-----\n" . base64_encode('new') . "\n-----END CERTIFICATE-----\n");
    $listing = json_encode(array_map(fn (array $entry) => ['name' => $entry[0], 'fingerprint' => hash('sha256', $entry[1])], $trusted));
    File::put("{$dir}/incus", "#!/bin/sh\nif [ \"\$1\" = query ]; then echo " . escapeshellarg($listing) . "; else echo \"\$3 \$4\" >> {$dir}/calls; fi\n");
    chmod("{$dir}/incus", 0755);

    try {
        $result = Process::env(['PATH' => "{$dir}:" . getenv('PATH')])->run(['python3', $role('files/trust.py'), "{$dir}/client.crt", 'yak']);

        expect($result->successful())->toBeTrue($result->errorOutput())
            ->and(trim($result->output()))->toBe($calls === [] ? '' : 'changed')
            ->and(File::exists("{$dir}/calls") ? file("{$dir}/calls", FILE_IGNORE_NEW_LINES) : [])
            ->toBe(str_replace(['NEW', 'OLD', 'FILE'], [hash('sha256', 'new'), hash('sha256', 'old'), "{$dir}/client.crt"], $calls));
    } finally {
        File::deleteDirectory($dir);
    }
})->with([
    'none yet' => [[], ['add-certificate FILE']],
    'already trusted' => [[['yak', 'new'], ['someone', 'else']], []],
    'replaced' => [[['yak', 'old']], ['add-certificate FILE', 'remove OLD']],
    'under another name' => [[['other', 'new']], ['remove NEW', 'add-certificate FILE']],
]);

it('reads the sandbox network in a check run too, so the subnet check has its answer', function () use ($role) {
    $task = collect(Yaml::parseFile($role('tasks/main.yml')))->firstWhere('name', 'Check if Incus sandbox network exists');

    expect($task['check_mode'])->toBeFalse();
});
