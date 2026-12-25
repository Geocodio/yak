<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Yaml\Yaml;

$rolePath = fn (string $path): string => base_path("ansible/roles/yak-link/{$path}");

$tasks = fn () => collect(Yaml::parseFile($rolePath('tasks/main.yml')))->keyBy('name');

it('links the servers after the runner checks and before the main play', function () {
    $plays = collect(Yaml::parseFile(base_path('ansible/playbook.yml')));
    $link = $plays->firstWhere('name', 'Link the servers');

    expect($plays->pluck('name')->all())->toBe(['Check the inventory', 'Check the runners', 'Link the servers', 'Provision Yak server'])
        ->and($link)->toMatchArray(['hosts' => 'all', 'gather_facts' => false, 'force_handlers' => true, 'tags' => ['yak-link', 'yak-runner']])
        ->and($link)->not->toHaveKey('any_errors_fatal')
        ->and($link['roles'])->toBe([['role' => 'yak-link', 'when' => 'yak_runner_names | length > 0']]);
});

it('never lets Ansible see a private key', function () use ($tasks, $rolePath) {
    $create = $tasks()['Create the private key of this server'];

    expect($create['ansible.builtin.shell'])->toContain('umask 077')
        ->and($create)->not->toHaveKey('register')
        ->and($tasks()['Read the public key of this server']['ansible.builtin.shell'])->toBe('wg pubkey < /etc/wireguard/{{ yak_link_interface }}.key')
        ->and(file_get_contents($rolePath('tasks/main.yml')))->not->toContain('slurp:' . "\n" . '    src: "/etc/wireguard/{{');
});

it('takes only a WireGuard public key from a runner', function () use ($tasks) {
    preg_match("/is match\\('(.+)'\\)/", $tasks()['Check the public key of this server']['ansible.builtin.assert']['that'], $matches);
    $pattern = '#^' . str_replace('\Z', '\z', $matches[1]) . '#';
    $key = base64_encode(random_bytes(32));

    expect(preg_match($pattern, $key))->toBe(1)
        ->and(preg_match($pattern, "{$key}\nPostUp = id"))->toBe(0)
        ->and(preg_match($pattern, "{$key}\n"))->toBe(0);
});

it('checks every runner as that runner, the main server side first', function () use ($tasks) {
    $names = $tasks()->keys()->all();
    $main = $tasks()['Check the link from the main server'];

    expect(array_slice($names, -2))->toBe(['Check the link from the main server', 'Check the link from the runner'])
        ->and($main['delegate_to'])->toBe('{{ yak_link_main }}')
        ->and($main['when'])->toBe('inventory_hostname in yak_runner_names')
        ->and($tasks()['Check the link from the runner']['when'])->toBe('inventory_hostname in yak_runner_names');
});

/**
 * Runs a play with real Ansible on this machine and hands the folder to the caller.
 */
$ansible = function (array $inventory, array $play, Closure $then): void {
    $dir = storage_path('framework/testing/link-role-' . uniqid());
    File::ensureDirectoryExists($dir);
    File::put("{$dir}/hosts.yml", Yaml::dump($inventory, 8));
    File::put("{$dir}/play.yml", Yaml::dump([$play], 8, 2, Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK));
    File::put("{$dir}/ansible.cfg", "[defaults]\n");

    try {
        $result = Process::env([
            'ANSIBLE_CONFIG' => "{$dir}/ansible.cfg",
            'ANSIBLE_ROLES_PATH' => base_path('ansible/roles'),
            'ANSIBLE_HOME' => "{$dir}/home",
            'ANSIBLE_REMOTE_TMP' => "{$dir}/tmp",
        ])->run(['ansible-playbook', '-i', "{$dir}/hosts.yml", "{$dir}/play.yml", '-e', "out={$dir}"]);

        expect($result->successful())->toBeTrue($result->output() . $result->errorOutput());

        $then($dir, $result->output());
    } finally {
        File::deleteDirectory($dir);
    }
};

$withoutAnsible = fn () => Process::run('command -v ansible-playbook')->failed();

$local = fn () => ['ansible_connection' => 'local', 'ansible_python_interpreter' => trim(Process::run('command -v python3')->output())];

it('does nothing without runners', function () use ($ansible, $local) {
    $link = collect(Yaml::parseFile(base_path('ansible/playbook.yml')))->firstWhere('name', 'Link the servers');
    unset($link['become']);
    $link['vars_files'] = [base_path('ansible/group_vars/yak.yml')];

    $ansible(['all' => ['hosts' => ['yak' => $local()]]], $link, function (string $dir, string $output) {
        expect($output)->toMatch('/yak +: ok=0 +changed=0 /');
    });
})->skip($withoutAnsible, 'ansible-playbook is not installed');

it('renders the config of the main server and of a runner', function (int $count) use ($ansible, $local, $rolePath) {
    $runners = array_slice([
        ['name' => 'runner-1', 'key' => 'KEY1', 'allowed' => ['10.90.0.2/32', '10.101.0.0/24'], 'endpoint' => '198.51.100.12'],
        ['name' => 'runner-2', 'key' => 'KEY2', 'allowed' => ['10.90.0.3/32', '10.102.0.0/24'], 'endpoint' => '198.51.100.13'],
    ], 0, $count);
    $main = ['name' => 'yak', 'key' => 'KEY0', 'allowed' => ['10.90.0.1/32', '10.100.0.1/32'], 'endpoint' => '198.51.100.11'];
    $hosts = ['yak' => $local() + ['yak_link_own_address' => '10.90.0.1', 'yak_link_peers' => $runners]];
    foreach ($runners as $i => $runner) {
        $hosts[$runner['name']] = $local() + ['yak_link_own_address' => '10.90.0.' . ($i + 2), 'yak_link_peers' => [$main]];
    }

    $play = [
        'hosts' => 'all',
        'gather_facts' => false,
        'vars_files' => [base_path('ansible/group_vars/yak.yml')],
        'tasks' => [
            ['name' => 'Config', 'ansible.builtin.template' => ['src' => $rolePath('templates/wg-yak.conf.j2'), 'dest' => '{{ out }}/{{ inventory_hostname }}.conf']],
            ['name' => 'Firewall', 'ansible.builtin.template' => ['src' => $rolePath('templates/yak-link.nft.j2'), 'dest' => '{{ out }}/{{ inventory_hostname }}.nft']],
        ],
    ];

    // group_vars derives yak_runner_names from this group.
    $inventory = ['all' => ['hosts' => $hosts]];
    if ($runners !== []) {
        $inventory['yak_runners'] = ['hosts' => array_fill_keys(array_column($runners, 'name'), null)];
    }

    $ansible($inventory, $play, function (string $dir) use ($count, $runners) {
        $config = file_get_contents("{$dir}/yak.conf");

        expect($config)->toContain("Address = 10.90.0.1/32\n", "ListenPort = 51820\n", "MTU = 1420\n", "Table = off\n")
            ->not->toContain('PrivateKey', 'PersistentKeepalive')
            ->and(substr_count($config, '[Peer]'))->toBe($count);

        foreach ($runners as $i => $runner) {
            expect($config)->toContain("PublicKey = {$runner['key']}\nAllowedIPs = " . implode(', ', $runner['allowed']) . "\nEndpoint = {$runner['endpoint']}:51820\n")
                ->and(file_get_contents("{$dir}/{$runner['name']}.conf"))
                ->toContain('Address = 10.90.0.' . ($i + 2) . "/32\n", "AllowedIPs = 10.90.0.1/32, 10.100.0.1/32\nEndpoint = 198.51.100.11:51820\nPersistentKeepalive = 25\n");
        }

        expect(file_get_contents("{$dir}/yak.nft"))
            ->toContain("iifname \"wg-yak\" ct state established,related accept\n        iifname \"wg-yak\" drop\n")
            ->not->toContain('flush');
    });
})->with([0, 1, 2])->skip($withoutAnsible, 'ansible-playbook is not installed');

it('closes the link port only for addresses and ports that are gone', function () use ($ansible, $local, $tasks) {
    $rule = fn (string $address, int $port = 51820) => "ufw allow from {$address} to any port {$port} proto udp comment 'Yak link'";
    $close = $tasks()['Close the link port to addresses that are gone'];
    $play = [
        'hosts' => 'all',
        'gather_facts' => false,
        'vars' => [
            'yak_link_port' => 51820,
            'yak_link_sources' => ['198.51.100.12'],
            'yak_link_ufw' => ['stdout_lines' => ["ufw allow 22/tcp comment 'other'", $rule('198.51.100.12'), $rule('198.51.100.13'), $rule('198.51.100.12', 51821)]],
        ],
        'tasks' => [['name' => 'Would delete', 'ansible.builtin.debug' => ['msg' => "DELETE {$close['ansible.builtin.command']['argv']}"], 'loop' => $close['loop'], 'vars' => $close['vars']]],
    ];

    $ansible(['all' => ['hosts' => ['yak' => $local()]]], $play, function (string $dir, string $output) {
        expect(substr_count($output, '"msg": "DELETE '))->toBe(2)
            ->and($output)->toContain("['ufw', 'delete', 'allow', 'from', '198.51.100.13', 'to', 'any', 'port', '51820', 'proto', 'udp']")
            ->toContain("'198.51.100.12', 'to', 'any', 'port', '51821'");
    });
})->skip($withoutAnsible, 'ansible-playbook is not installed');

it('sets the routes and rules of the current peers and removes stale ones', function (string $action, array $expected) use ($rolePath) {
    $dir = storage_path('framework/testing/link-script-' . uniqid());
    File::ensureDirectoryExists($dir);
    File::put("{$dir}/wg", "#!/bin/sh\nprintf 'KEY1\\t10.90.0.2/32 10.101.0.0/24\\nKEY2\\t(none)\\n'\n");
    // 10.90.0.2 is in place, 10.102.0.0/24 belongs to a runner that is gone.
    File::put("{$dir}/ip", <<<SH
        #!/bin/sh
        case "\$*" in
            "rule show priority 5000") printf '5000:\\tfrom all to 10.90.0.2 lookup main\\n5000:\\tfrom all to 10.102.0.0/24 lookup main\\n' ;;
            "-4 route show dev wg-yak") printf '10.90.0.2 scope link\\n10.102.0.0/24 scope link\\n' ;;
            *) echo "\$*" >> {$dir}/log ;;
        esac
        SH);
    chmod("{$dir}/wg", 0755);
    chmod("{$dir}/ip", 0755);

    try {
        $result = Process::env(['PATH' => "{$dir}:" . getenv('PATH')])->run(['sh', $rolePath('files/yak-link'), $action, 'wg-yak']);

        expect($result->successful())->toBeTrue($result->errorOutput())
            ->and(file("{$dir}/log", FILE_IGNORE_NEW_LINES))->toBe($expected);
    } finally {
        File::deleteDirectory($dir);
    }
})->with([
    'up' => ['up', [
        'route replace 10.90.0.2/32 dev wg-yak',
        'route replace 10.101.0.0/24 dev wg-yak',
        'rule add priority 5000 to 10.101.0.0/24 lookup main',
        'rule del priority 5000 to 10.102.0.0/24 lookup main',
        'route del 10.102.0.0/24 dev wg-yak',
    ]],
    'down' => ['down', [
        'rule del priority 5000 to 10.90.0.2 lookup main',
        'rule del priority 5000 to 10.102.0.0/24 lookup main',
        'route del 10.90.0.2 dev wg-yak',
        'route del 10.102.0.0/24 dev wg-yak',
    ]],
]);
