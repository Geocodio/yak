<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Yaml\Yaml;

$rolePath = fn (string $path): string => base_path("ansible/roles/yak-link/{$path}");

$tasks = fn () => collect(['main', 'link', 'ufw-close', 'remove'])
    ->flatMap(fn (string $file) => Yaml::parseFile($rolePath("tasks/{$file}.yml")))
    ->keyBy('name');

it('links the servers after the runner checks and before anything is set up', function () {
    $plays = collect(Yaml::parseFile(base_path('ansible/playbook.yml')));
    $link = $plays->firstWhere('name', 'Link the servers');

    expect($plays->pluck('name')->all())->toBe(['Check the inventory', 'Check the runners', 'Link the servers', 'Set up the runners', 'Provision Yak server', 'Check the brokers of the runners', 'Set up the collectors of the runners'])
        ->and($link)->toMatchArray(['hosts' => 'all', 'gather_facts' => false, 'force_handlers' => true, 'tags' => ['yak-link', 'yak-runner']])
        ->and($link)->not->toHaveKey('any_errors_fatal')
        ->and($link['roles'])->toBe([['role' => 'yak-link']]);
});

it('never lets Ansible see a private key', function () use ($tasks, $rolePath) {
    $create = $tasks()['Create the private key of this server'];

    expect($create['ansible.builtin.shell'])->toContain('umask 077')
        ->and($create)->not->toHaveKey('register')
        ->and($tasks()['Read the public key of this server']['ansible.builtin.shell'])->toBe('wg pubkey < /etc/wireguard/{{ yak_link_interface }}.key')
        ->and(file_get_contents($rolePath('tasks/link.yml')))->not->toContain('slurp:' . "\n" . '    src: "/etc/wireguard/{{');
});

it('takes only a WireGuard public key from a runner', function () use ($tasks) {
    preg_match("/is match\\('(.+)'\\)/", $tasks()['Check the public key of this server']['ansible.builtin.assert']['that'], $matches);
    $pattern = '#^' . str_replace('\Z', '\z', $matches[1]) . '#';
    $key = base64_encode(random_bytes(32));

    expect(preg_match($pattern, $key))->toBe(1)
        ->and(preg_match($pattern, "{$key}\nPostUp = id"))->toBe(0)
        ->and(preg_match($pattern, "{$key}\n"))->toBe(0)
        // The right length and letters, but no 32 bytes end like this.
        ->and(preg_match($pattern, substr($key, 0, 42) . 'B='))->toBe(0);
});

it('checks every runner as that runner, the main server side first', function () use ($tasks) {
    $names = collect(Yaml::parseFile(base_path('ansible/roles/yak-link/tasks/link.yml')))->pluck('name')->all();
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
        ])->run(['ansible-playbook', '-i', "{$dir}/hosts.yml", "{$dir}/play.yml", '-e', "out={$dir}"]);

        expect($result->successful())->toBeTrue($result->output() . $result->errorOutput());

        $then($dir, $result->output());
    } finally {
        File::deleteDirectory($dir);
    }
};

$withoutAnsible = fn () => Process::run('command -v ansible-playbook')->failed();

$local = fn () => ['ansible_connection' => 'local', 'ansible_python_interpreter' => trim(Process::run('command -v python3')->output()), 'ansible_remote_tmp' => storage_path('framework/testing/link-role-tmp')];

it('only looks for a leftover link without runners', function () use ($ansible, $local) {
    $link = collect(Yaml::parseFile(base_path('ansible/playbook.yml')))->firstWhere('name', 'Link the servers');
    unset($link['become']);
    $link['vars_files'] = [base_path('ansible/group_vars/yak.yml')];

    $ansible(['all' => ['hosts' => ['yak' => $local()]]], $link, function (string $dir, string $output) {
        expect($output)->toMatch('/yak +: ok=1 +changed=0 /');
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
            ->not->toContain('PrivateKey')
            ->not->toContain('PersistentKeepalive')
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
})->with(['without runners' => 0, 'two runners' => 2])->skip($withoutAnsible, 'ansible-playbook is not installed');

it('names the sandbox network of a runner to the link script, and none on the main server', function () use ($ansible, $local, $rolePath) {
    $vars = $local() + ['yak_link_own_address' => '10.90.0.1', 'yak_link_peers' => []];
    $play = [
        'hosts' => 'all',
        'gather_facts' => false,
        'vars_files' => [base_path('ansible/group_vars/yak.yml')],
        'tasks' => [
            ['name' => 'Config', 'ansible.builtin.template' => ['src' => $rolePath('templates/wg-yak.conf.j2'), 'dest' => '{{ out }}/{{ inventory_hostname }}.conf']],
            ['name' => 'Drop-in', 'ansible.builtin.template' => ['src' => $rolePath('templates/wg-quick-override.conf.j2'), 'dest' => '{{ out }}/{{ inventory_hostname }}.service']],
        ],
    ];
    $inventory = [
        'all' => ['hosts' => ['yak' => $vars]],
        'yak_runners' => ['hosts' => ['runner-1' => $vars + ['yak_link_own_network' => '10.101.0.0/24']]],
    ];

    $ansible($inventory, $play, function (string $dir) {
        expect(file_get_contents("{$dir}/runner-1.conf"))
            ->toContain("PostUp = /usr/local/sbin/yak-link up %i 10.101.0.0/24\n", "PreDown = /usr/local/sbin/yak-link down %i 10.101.0.0/24\n")
            ->and(file_get_contents("{$dir}/runner-1.service"))->toContain("yak-link reload %i 10.101.0.0/24\n")
            ->and(file_get_contents("{$dir}/yak.conf"))->toContain("PostUp = /usr/local/sbin/yak-link up %i\n", "PreDown = /usr/local/sbin/yak-link down %i\n")
            ->and(file_get_contents("{$dir}/yak.service"))->toContain("yak-link reload %i\n");
    });

    $peer = collect(Yaml::parseFile($rolePath('tasks/link.yml')))->firstWhere('name', 'Set the peer of a runner');
    expect($peer['ansible.builtin.set_fact']['yak_link_own_network'])->toBe('{{ yak_servers[inventory_hostname].subnet }}');
})->skip($withoutAnsible, 'ansible-playbook is not installed');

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
        'rule add priority 5000 to 10.101.0.0/24 lookup main protocol kernel',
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

/**
 * Runs the link script with shell stand-ins for the commands it calls.
 */
$script = function (array $arguments, array $commands, array $peers = []) use ($rolePath): array {
    $dir = storage_path('framework/testing/link-store-' . uniqid());
    File::ensureDirectoryExists("{$dir}/yak-peers");
    File::put("{$dir}/wg-yak.key", "private\n");
    foreach ($commands as $name => $body) {
        File::put("{$dir}/{$name}", "#!/bin/sh\n{$body}\n");
        chmod("{$dir}/{$name}", 0755);
    }
    foreach ($peers as $name => $key) {
        File::put("{$dir}/yak-peers/{$name}.pub", "{$key}\n");
    }

    try {
        $result = Process::env(['PATH' => "{$dir}:" . getenv('PATH'), 'YAK_LINK_DIR' => $dir])
            ->run(['sh', $rolePath('files/yak-link'), ...$arguments]);
        $stored = collect(File::files("{$dir}/yak-peers"))->mapWithKeys(fn ($file) => [$file->getFilenameWithoutExtension() => trim($file->getContents())])->all();

        return [$result->exitCode(), trim($result->output() . $result->errorOutput()), $stored];
    } finally {
        File::deleteDirectory($dir);
    }
};

it('stores a key only when no other server has it', function (string $key, string $name, int $code, string $says) use ($script) {
    // runner-old left the inventory, so its key is free for a renamed server.
    $peers = ['runner-1' => 'AAA', 'runner-old' => 'OLD'];
    [$exit, $output, $stored] = $script(['store', 'wg-yak', $key, $name, 'runner-1', 'runner-2'], ['wg' => 'echo MAIN'], $peers);

    expect($exit)->toBe($code)
        ->and($output)->toContain($says)
        ->and($stored)->toEqual($says === 'stored' ? [...$peers, $name => $key] : $peers);
})->with([
    'new key' => ['BBB', 'runner-2', 0, 'stored'],
    'key of a renamed runner' => ['OLD', 'runner-2', 0, 'stored'],
    'own stored key' => ['AAA', 'runner-1', 0, ''],
    'key of another runner' => ['AAA', 'runner-2', 1, 'runner-2 has the WireGuard key of runner-1'],
    'key of the main server' => ['MAIN', 'runner-2', 1, 'runner-2 has the WireGuard key of the main server'],
]);

it('refuses a runner network that another interface has', function (string $inside, string $covering, ?string $interface) use ($script) {
    $ip = "case \"\$*\" in *'show root'*) printf '{$inside}' ;; *'show match'*) printf '{$covering}' ;; esac";
    [$exit, $output] = $script(['free', 'wg-yak', '10.101.0.0/24'], ['ip' => $ip]);

    expect($exit)->toBe($interface === null ? 0 : 1);
    if ($interface !== null) {
        expect($output)->toContain("already has a route over {$interface} on this server");
    }
})->with([
    'free' => ['', 'default via 198.51.100.1 dev eth0\\n10.0.0.0/8 via 10.0.0.1 dev eth1\\n', null],
    'its own route' => ['10.101.0.0/24 dev wg-yak scope link\\n', '10.101.0.0/24 dev wg-yak scope link\\n', null],
    'the same network' => ['10.101.0.0/24 dev br-1 proto kernel scope link\\n', '', 'br-1'],
    'a part of it' => ['10.101.0.128/25 via 10.0.0.1 dev eth1\\n', '', 'eth1'],
    'a wider connected network' => ['', '10.101.0.0/16 dev docker0 proto kernel scope link\\n', 'docker0'],
]);

it('keeps a rule for the sandbox network of a runner, once, and follows a changed one', function (array $arguments, string $rules, array $expected) use ($script) {
    [$code, $said] = $script($arguments, [
        'wg' => 'true',
        'ip' => 'case "$*" in "rule show priority 5100") printf "' . $rules . '" ;; "rule show priority 5000" | "-4 route"*) ;; *) echo "$*" >&2 ;; esac',
    ]);

    expect($code)->toBe(0, $said)
        ->and(array_values(array_filter(explode("\n", $said))))->toBe($expected);
})->with([
    'none yet' => [['up', 'wg-yak', '10.101.0.0/24'], '', ['rule add priority 5100 to 10.101.0.0/24 lookup main protocol kernel']],
    'in place' => [['up', 'wg-yak', '10.101.0.0/24'], '5100:\tfrom all to 10.101.0.0/24 lookup main proto kernel\n', []],
    'changed network' => [['up', 'wg-yak', '10.103.0.0/24'], '5100:\tfrom all to 10.101.0.0/24 lookup main\n', [
        'rule del priority 5100 to 10.101.0.0/24 lookup main',
        'rule add priority 5100 to 10.103.0.0/24 lookup main protocol kernel',
    ]],
    'link removed' => [['down', 'wg-yak', '10.101.0.0/24'], '5100:\tfrom all to 10.101.0.0/24 lookup main\n', ['rule del priority 5100 to 10.101.0.0/24 lookup main']],
    'main server' => [['up', 'wg-yak'], '5100:\tfrom all to 10.101.0.0/24 lookup main\n', []],
]);

it('keeps a runner whose network is taken out of the peers, also with a stored key', function () use ($ansible, $local, $tasks) {
    $play = [
        'hosts' => 'all',
        'gather_facts' => false,
        'vars' => [
            'yak_runner_names' => ['runner-1', 'runner-2'],
            'yak_servers' => [
                'runner-1' => ['link' => '10.90.0.2', 'subnet' => '10.101.0.0/24', 'public' => '198.51.100.12'],
                'runner-2' => ['link' => '10.90.0.3', 'subnet' => '10.102.0.0/24', 'public' => '198.51.100.13'],
            ],
            'yak_link_free' => ['results' => [['item' => 'runner-1', 'rc' => 1], ['item' => 'runner-2', 'rc' => 0]]],
            'yak_link_stored' => ['results' => [
                ['item' => 'runner-1', 'content' => base64_encode("KEY1\n")],
                ['item' => 'runner-2', 'content' => base64_encode("KEY2\n")],
            ]],
            // Yaml writes an empty PHP array as a map.
            'yak_link_peers' => '{{ [] }}',
        ],
        'tasks' => [
            $tasks()['Add a peer per runner with a stored key'],
            ['name' => 'Show', 'ansible.builtin.debug' => ['msg' => 'PEERS {{ yak_link_peers | map(attribute="name") | join(",") }}']],
        ],
    ];

    $ansible(['all' => ['hosts' => ['yak' => $local()]]], $play, function (string $dir, string $output) {
        expect($output)->toContain('"msg": "PEERS runner-2"');
    });
})->skip($withoutAnsible, 'ansible-playbook is not installed');

it('reloads the peers with the private key of this server, and not at all without it', function (bool $hasKey) use ($rolePath) {
    $dir = storage_path('framework/testing/link-reload-' . uniqid());
    File::ensureDirectoryExists($dir);
    $commands = [
        'wg' => "case \$1 in syncconf) cat \"\$3\" > {$dir}/synced ;; esac",
        'wg-quick' => "printf '[Interface]\\nListenPort = 51820\\n\\n[Peer]\\nPublicKey = KEY1\\n'",
        'ip' => 'true',
    ];
    foreach ($commands as $name => $body) {
        File::put("{$dir}/{$name}", "#!/bin/sh\n{$body}\n");
        chmod("{$dir}/{$name}", 0755);
    }
    if ($hasKey) {
        File::put("{$dir}/wg-yak.key", "PRIVATE\n");
    }

    try {
        $result = Process::env(['PATH' => "{$dir}:" . getenv('PATH'), 'YAK_LINK_DIR' => $dir])
            ->run(['sh', $rolePath('files/yak-link'), 'reload', 'wg-yak']);

        expect($result->successful())->toBe($hasKey, $result->errorOutput())
            ->and(File::exists("{$dir}/synced"))->toBe($hasKey);
        if ($hasKey) {
            expect(File::get("{$dir}/synced"))->toBe("[Interface]\nPrivateKey = PRIVATE\nListenPort = 51820\n\n[Peer]\nPublicKey = KEY1\n");
        }
    } finally {
        File::deleteDirectory($dir);
    }
})->with(['with the key' => true, 'without the key file' => false]);

it('lets the link of the main server start only with its firewall, and that of a runner without one', function () use ($ansible, $local, $rolePath) {
    $play = [
        'hosts' => 'all',
        'gather_facts' => false,
        'vars_files' => [base_path('ansible/group_vars/yak.yml')],
        'tasks' => [['name' => 'Drop-in', 'ansible.builtin.template' => ['src' => $rolePath('templates/wg-quick-override.conf.j2'), 'dest' => '{{ out }}/{{ inventory_hostname }}.service']]],
    ];
    $inventory = [
        'all' => ['hosts' => ['yak' => $local()]],
        'yak_runners' => ['hosts' => ['runner-1' => $local() + ['yak_link_own_network' => '10.101.0.0/24']]],
    ];

    $ansible($inventory, $play, function (string $dir) {
        expect(file_get_contents("{$dir}/yak.service"))
            ->toContain("Requires=yak-link-firewall.service\nAfter=yak-link-firewall.service\n", "ExecReload=/usr/local/sbin/yak-link reload %i\n")
            ->and(file_get_contents("{$dir}/runner-1.service"))
            ->not->toContain('Requires=')
            ->not->toContain('After=')
            ->not->toContain('yak-link-firewall')
            ->toContain("ExecReload=/usr/local/sbin/yak-link reload %i 10.101.0.0/24\n");
    });
})->skip($withoutAnsible, 'ansible-playbook is not installed');
