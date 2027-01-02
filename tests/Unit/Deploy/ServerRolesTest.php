<?php

use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

$ansibleYaml = fn (string $path): array => Yaml::parseFile(dirname(__DIR__, 3) . '/' . $path);

$roleTask = fn (string $role, string $name): array => collect(Yaml::parseFile(dirname(__DIR__, 3) . "/ansible/roles/{$role}/tasks/main.yml"))->flatMap(fn (array $task): array => [$task, ...($task['block'] ?? [])])->firstWhere('name', $name);

it('defines the broker and redis variables in group_vars', function () use ($ansibleYaml) {
    $vars = $ansibleYaml('ansible/group_vars/yak.yml');

    expect($vars)->toMatchArray([
        'yak_broker_user' => 'yak-broker',
        'yak_credentials_path' => '/var/lib/yak/credentials',
        'yak_auth_proxy_address' => '10.100.0.1:8787',
        'yak_auth_proxy_host_cidrs' => '172.16.0.0/12',
        'yak_container_www_data_uid' => 33,
        'redis_data_path' => '/var/lib/yak/redis',
        'redis_container_uid' => 999,
        'redis_container_gid' => 1000,
        'incus_version_pin' => '7.8',
    ]);
});

it('documents the session store key and Reverb keys in the vault example', function () use ($ansibleYaml) {
    $vars = $ansibleYaml('ansible/vault/secrets.example.yml');

    expect($vars)->toHaveKeys(['yak_session_store_key', 'reverb_app_id', 'reverb_app_key', 'reverb_app_secret'])
        ->and(file_get_contents(dirname(__DIR__, 3) . '/ansible/vault/secrets.example.yml'))->toContain('openssl rand -base64 32');
});

it('fails the playbook early without a 32 byte session store key', function () use ($ansibleYaml) {
    $playbook = $ansibleYaml('ansible/playbook.yml');
    $assert = collect(collect($playbook)->firstWhere('name', 'Provision Yak server')['pre_tasks'])->firstWhere('name', 'Validate required variables')['ansible.builtin.assert']['that'];
    $conditions = collect($assert)->filter(fn ($condition) => str_contains($condition, 'yak_session_store_key'))->implode("\n");

    preg_match("/is match\\('([^']+)'\\)/", $conditions, $matches);
    $pattern = '#' . $matches[1] . '#';

    foreach (range(1, 200) as $ignored) {
        expect(preg_match($pattern, base64_encode(random_bytes(32))))->toBe(1);
    }

    expect(preg_match($pattern, base64_encode(random_bytes(31))))->toBe(0)
        ->and(preg_match($pattern, base64_encode(random_bytes(33))))->toBe(0)
        ->and(preg_match($pattern, str_repeat('*', 43) . '='))->toBe(0)
        ->and(collect($assert)->implode("\n"))->toContain('reverb_app_key')
        ->toContain('reverb_app_secret')
        ->toContain('reverb_app_id');
});

it('stops the playbook when a GitHub App is set up without the sign-in that lets people see repositories', function () use ($ansibleYaml) {
    $check = collect(collect($ansibleYaml('ansible/playbook.yml'))->firstWhere('name', 'Provision Yak server')['pre_tasks'])->firstWhere('name', 'Validate the GitHub sign-in');

    expect(implode("\n", $check['ansible.builtin.assert']['that']))->toContain('github_app_client_id')->toContain('github_app_client_secret')
        ->and($check['when'])->toContain('github_app_id')
        ->and($check['tags'])->toBe('always');
});

it('keeps redis data in a 0700 directory outside the yak home', function () use ($roleTask, $ansibleYaml) {
    $directory = $roleTask('redis', 'Ensure Redis data directory exists')['ansible.builtin.file'];

    expect((string) $directory['mode'])->toBe('0700')
        ->and($directory['path'])->toBe('{{ redis_data_path }}')
        ->and($ansibleYaml('ansible/group_vars/yak.yml')['redis_data_path'])->toStartWith('/var/lib/yak/')
        ->not->toStartWith('/home/yak');
});

it('fsyncs redis every second', function () {
    expect(file_get_contents(dirname(__DIR__, 3) . '/ansible/roles/redis/templates/redis.conf.j2'))->toContain('appendfsync everysec');
});

it('publishes redis on loopback for the broker', function () use ($roleTask) {
    $container = $roleTask('redis', 'Run Redis container')['community.docker.docker_container'];

    expect($container['ports'])->toContain('127.0.0.1:6379:6379');
});

it('moves redis data out of the old home location', function () use ($roleTask) {
    $move = $roleTask('redis', 'Move Redis data out of the old location');

    expect($move)->toHaveKey('when');
});

it('puts the session store key from the vault in the container env', function () {
    $env = file_get_contents(dirname(__DIR__, 3) . '/ansible/roles/yak-container/templates/env.j2');

    expect($env)->toContain('YAK_SESSION_STORE_KEY={{ yak_session_store_key }}')
        ->toContain('YAK_THREADS_SESSION_STORE_PATH=/data/session-store');
});

it('points the app at the credential socket and auth proxy', function () {
    $env = file_get_contents(dirname(__DIR__, 3) . '/ansible/roles/yak-container/templates/env.j2');

    expect($env)->toContain('YAK_THREADS_CREDENTIAL_SOCKET={{ yak_credentials_path }}/redeem.sock')
        ->toContain('YAK_THREADS_AUTH_PROXY_URL=http://{{ yak_auth_proxy_address }}')
        ->toContain('YAK_THREADS_CREDENTIAL_SOCKET_UID={{ yak_broker_uid }}')
        ->toContain('YAK_THREADS_AUTH_PROXY_VALIDATION_ADDRESS={{ ([yak_container_address] + yak_worker_addresses) | join(",") }}')
        ->not->toContain('VALIDATION_CIDRS');
});

it('gives the Yak container a fixed address on a dedicated egress network', function () use ($ansibleYaml, $roleTask) {
    $vars = $ansibleYaml('ansible/group_vars/yak.yml');
    [$network, $prefix] = explode('/', $vars['yak_app_network_subnet']);
    $mask = ~((1 << (32 - (int) $prefix)) - 1) & 0xFFFFFFFF;

    expect($vars['yak_app_network_name'])->toBe('yak-app')
        ->and($prefix)->toBe('29')
        ->and(ip2long($vars['yak_container_address']) & $mask)->toBe(ip2long($network) & $mask)
        ->and($vars['yak_auth_proxy_host_cidrs'])->toBe('172.16.0.0/12');

    $ipam = $roleTask('yak-container', 'Ensure the Yak app network exists')['community.docker.docker_network'];
    expect($ipam['name'])->toBe('{{ yak_app_network_name }}')
        ->and($ipam['ipam_config'][0]['subnet'])->toBe('{{ yak_app_network_subnet }}');

    $networks = collect($roleTask('yak-container', 'Run Yak container')['community.docker.docker_container']['networks']);
    $app = $networks->firstWhere('name', '{{ yak_app_network_name }}');

    expect($networks->pluck('name'))->toContain('yak')
        ->and($app['ipv4_address'])->toBe('{{ yak_container_address }}')
        ->and($app['gw_priority'])->toBeGreaterThan(0)
        ->and($vars['yak_worker_addresses'])->toHaveCount(2)
        ->and(array_unique([$vars['yak_container_address'], ...$vars['yak_worker_addresses']]))->toHaveCount(3);

    foreach ($vars['yak_worker_addresses'] as $address) {
        expect(ip2long($address) & $mask)->toBe(ip2long($network) & $mask);
    }
});

it('fails the deploy when the container does not reach the auth proxy from its yak-app address', function () use ($roleTask) {
    $check = $roleTask('yak-container', 'Assert the Yak container reaches the auth proxy from its yak-app address');
    $names = collect(Yaml::parseFile(dirname(__DIR__, 3) . '/ansible/roles/yak-container/tasks/main.yml'))->flatMap(fn (array $task): array => [$task, ...($task['block'] ?? [])])->pluck('name');

    expect(json_encode($check))->toContain('ip -4 route get')->toContain('yak_container_address')
        ->and($names->search($check['name']))->toBeGreaterThan($names->search('Wait for Yak container health'));
});

it('configures Reverb behind Caddy on the in-container port', function () {
    $env = file_get_contents(dirname(__DIR__, 3) . '/ansible/roles/yak-container/templates/env.j2');

    foreach ([
        'BROADCAST_CONNECTION=reverb',
        'REVERB_APP_ID={{ reverb_app_id }}',
        'REVERB_APP_KEY={{ reverb_app_key }}',
        'REVERB_APP_SECRET={{ reverb_app_secret }}',
        'VITE_REVERB_HOST={{ yak_domain }}',
        'VITE_REVERB_PORT=443',
        'VITE_REVERB_SCHEME=https',
        'REVERB_SCALING_ENABLED=true',
        'REVERB_HOST=127.0.0.1',
        'REVERB_PORT=8080',
        'REVERB_SCHEME=http',
        'REVERB_SERVER_HOST=127.0.0.1',
        'REVERB_SERVER_PORT=8080',
    ] as $line) {
        expect($env)->toContain($line);
    }
});

it('mounts the credential socket directory into the container', function () use ($roleTask) {
    $task = $roleTask('yak-container', 'Run Yak container');
    $defaults = Yaml::parseFile(dirname(__DIR__, 3) . '/ansible/roles/yak-container/defaults/main.yml');

    expect($task['community.docker.docker_container']['volumes'])->toBe('{{ yak_container_base_volumes + yak_container_apns_volumes }}')
        ->and($defaults['yak_container_base_volumes'])->toContain('{{ yak_credentials_path }}:{{ yak_credentials_path }}')
        ->and($defaults['yak_container_apns_volumes'])->toContain('/etc/yak/apns.p8:/etc/yak/apns.p8:ro')
        ->and($defaults['yak_container_apns_volumes'])->toContain("apns_private_key | default('') | length > 0");
});

it('lets only root and the web user of the container read a private key, and never prints it', function (string $task) use ($roleTask) {
    $task = $roleTask('yak-container', $task);
    $file = $task['ansible.builtin.copy'];

    expect($file['owner'])->toBe('root')
        ->and($file['group'])->toBeIn(['{{ yak_container_www_data_uid }}', "{{ apns_key_group | default('33') }}"])
        ->and($file['mode'])->toBe('0640')
        ->and($task['no_log'] ?? false)->toBeTrue();
})->with(['Write GitHub App private key', 'Write APNs key']);

it('runs the broker as an unprivileged user in incus-admin', function () use ($roleTask) {
    $user = $roleTask('yak-broker', 'Create the broker user')['ansible.builtin.user'];

    expect($user)->toMatchArray([
        'groups' => 'incus-admin',
        'system' => true,
        'shell' => '/usr/sbin/nologin',
    ])->and($user)->not->toHaveKey('uid');
});

it('makes the credential socket directory root-owned, setgid, in the broker group', function () use ($roleTask) {
    $directory = $roleTask('yak-broker', 'Create the credential socket directory')['ansible.builtin.file'];
    $env = file_get_contents(dirname(__DIR__, 3) . '/ansible/roles/yak-container/templates/env.j2');

    expect($directory)->toMatchArray([
        'mode' => '2770',
        'owner' => 'root',
        'group' => '{{ yak_broker_user }}',
    ])->and($env)->toContain('YAK_THREADS_CREDENTIAL_SOCKET_DIRECTORY_GID={{ yak_broker_gid }}');
});

it('writes the broker environment file as mode 0600 owned by the broker', function () use ($roleTask) {
    $template = $roleTask('yak-broker', 'Write the broker environment')['ansible.builtin.template'];

    expect($template)->toMatchArray(['mode' => '0600', 'owner' => '{{ yak_broker_user }}', 'dest' => '/etc/yak/broker.env']);
});

it('names the broker environment variables the Go side reads', function () {
    $template = file_get_contents(dirname(__DIR__, 3) . '/ansible/roles/yak-broker/templates/broker.env.j2');

    foreach (['YAK_BROKER_REDIS_ADDR', 'YAK_BROKER_REDIS_PASSWORD', 'YAK_BROKER_CREDENTIAL_SOCKET', 'YAK_BROKER_PROXY_ADDR', 'YAK_BROKER_PROXY_HOST_CIDRS'] as $name) {
        expect($template)->toContain("{$name}=");
    }
});

it('restarts the broker unit always, hardened, reading the env file', function () {
    $unit = file_get_contents(dirname(__DIR__, 3) . '/ansible/roles/yak-broker/templates/yak-broker.service.j2');

    expect($unit)->toContain('Restart=always')
        ->toContain('NoNewPrivileges=true')
        ->toContain('EnvironmentFile=/etc/yak/broker.env')
        ->toContain('User={{ yak_broker_user }}')
        ->toMatch('/After=.*incus\.service/')
        ->toMatch('/After=.*docker\.service/');
});

it('restarts the broker on binary, env or unit change', function () use ($roleTask) {
    foreach (['Install the broker binary', 'Write the broker environment', 'Install the broker unit'] as $name) {
        expect((array) $roleTask('yak-broker', $name)['notify'])->toContain('Restart yak-broker');
    }
});

it('always builds the broker binary on the controller', function () use ($roleTask) {
    $build = $roleTask('yak-broker', 'Build the broker on the controller');

    expect($build)->not->toHaveKey('when')
        ->and($build['delegate_to'])->toBe('localhost')
        ->and($build['run_once'])->toBeTrue()
        ->and(file_get_contents(dirname(__DIR__, 3) . '/.gitignore'))->toContain('broker/dist/');
});

it('lets sandboxes reach only the auth proxy port on the bridge', function () use ($roleTask) {
    $rule = $roleTask('incus', 'Allow the sandbox bridge to reach the auth proxy')['community.general.ufw'];

    expect($rule)->toMatchArray(['rule' => 'allow', 'direction' => 'in', 'interface' => 'yak-sandbox', 'proto' => 'tcp'])
        ->and($rule['to_port'])->toContain('yak_auth_proxy_address');
});

it('lets the Yak container reach the auth proxy', function () use ($roleTask) {
    $rule = $roleTask('incus', 'Allow the Yak container to reach the auth proxy')['community.general.ufw'];

    expect($rule['from_ip'])->toBe('{{ yak_auth_proxy_host_cidrs }}')
        ->and($rule['to_port'])->toContain('yak_auth_proxy_address');
});

$privateRanges = function (string $host): array {
    $result = new Process(['python3', dirname(__DIR__, 3) . '/ansible/roles/incus/files/private_ranges.py', $host]);
    expect($result->run())->toBe(0);

    return explode(',', trim($result->getOutput()));
};

$cidrContains = function (string $cidr, string $ip): bool {
    [$base, $bits] = explode('/', $cidr);
    $mask = $bits === '0' ? 0 : (~0 << (32 - (int) $bits)) & 0xFFFFFFFF;

    return (ip2long($ip) & $mask) === (ip2long($base) & $mask);
};

it('private ranges exclude the bridge host address but cover the rest', function () use ($privateRanges, $cidrContains) {
    $cidrs = $privateRanges('10.100.0.1');

    foreach ($cidrs as $cidr) {
        expect($cidrContains($cidr, '10.100.0.1'))->toBeFalse();
    }
    foreach (['10.100.0.2', '10.0.0.1', '192.168.1.1', '100.64.0.1'] as $ip) {
        expect(collect($cidrs)->filter(fn ($cidr) => $cidrContains($cidr, $ip)))->toHaveCount(1);
    }
});

it('private ranges print a range whole when it does not contain the host', function () use ($privateRanges) {
    expect($privateRanges('10.100.0.1'))->toContain('192.168.0.0/16');
});

it('private ranges reject a bad address', function () {
    expect((new Process(['python3', dirname(__DIR__, 3) . '/ansible/roles/incus/files/private_ranges.py', 'nope']))->run())->toBe(2);
});

$incusTasks = fn (): string => file_get_contents(dirname(__DIR__, 3) . '/ansible/roles/incus/tasks/main.yml');

it('acl template has the spec rules in the spec order', function () {
    $template = file_get_contents(dirname(__DIR__, 3) . '/ansible/roles/incus/templates/yak-sandbox-acl.yaml.j2');
    $positions = array_map(fn ($needle) => strpos($template, $needle), [
        'ingress:',
        'source: {{ yak_sandbox_bridge_host }}/32',
        'egress:',
        "destination_port: \"{{ yak_auth_proxy_address.split(':')[1] }}\"",
        'destination_port: "53,67"',
        'destination_port: "53"',
        'protocol: icmp4',
        'destination: {{ yak_host_public_cidrs }}',
        'destination: {{ yak_private_ranges }}',
    ]);

    expect($positions)->not->toContain(false)
        ->and($positions)->toBe(collect($positions)->sort()->values()->all());

    $lastRule = array_slice(explode('  - action:', $template), -1)[0];
    expect($lastRule)->toContain('allow')->not->toContain('destination')
        ->and(substr($template, 0, strpos($template, 'egress:')))->not->toContain('action: drop');
});

it('acl is created with stdin from /dev/null', function () use ($roleTask) {
    expect($roleTask('incus', 'Create sandbox network ACL')['ansible.builtin.shell'])->toContain('incus network acl create yak-sandbox-acl')->toContain('</dev/null');
});

it('acl is applied by incus network acl edit from the rendered file', function () use ($incusTasks) {
    expect($incusTasks())->toContain('incus network acl edit yak-sandbox-acl <')
        ->and($incusTasks())->toContain('yak-sandbox-acl.yaml.j2')
        ->and($incusTasks())->toContain('register: sandbox_acl_file');
});

it('profile sets the acl and the three security keys', function () use ($roleTask) {
    $command = $roleTask('incus', 'Apply the sandbox ACL to the yak-sandbox-acl and default profiles')['ansible.builtin.shell'];

    foreach (['security.acls=yak-sandbox-acl', 'security.acls.default.ingress.action=drop', 'security.acls.default.egress.action=allow', 'security.mac_filtering=true', 'security.ipv4_filtering=true', 'security.port_isolation=true', 'network=yak-sandbox'] as $key) {
        expect($command)->toContain($key);
    }
    expect($command)->toContain('default');
});

it('sandboxes restart only when the acl or profile changed', function () use ($roleTask) {
    $task = $roleTask('incus', 'Restart running sandboxes after an ACL or profile change');

    expect($task['when'])->toContain('sandbox_acl_file.changed')->toContain('sandbox_acl_create.changed')->toContain('sandbox_acl_profile.changed')
        ->and($task['ansible.builtin.shell'])->toContain('incus restart')->toContain('yak-base')->toContain('yak-tpl-');
});

it('inotify limits are raised', function () use ($roleTask) {
    $loop = json_encode($roleTask('incus', 'Increase inotify limits for container density')['loop']);

    expect($loop)->toContain('"8192"')->toContain('"1048576"');
});

it('installs security updates on Debian, where the archive is not named after the release', function () use ($roleTask) {
    expect($roleTask('base', 'Configure unattended-upgrades (security only)')['ansible.builtin.copy']['content'])
        ->toContain('"origin=Debian,codename=${distro_codename}-security,label=Debian-Security";')
        ->toContain('"${distro_id}:${distro_codename}-security";');
});

it('incus is pinned to 7.x before it is installed', function () use ($roleTask) {
    $pin = $roleTask('incus', 'Pin Incus to the 7.x series')['ansible.builtin.copy'];
    $names = array_column(Yaml::parseFile(dirname(__DIR__, 3) . '/ansible/roles/incus/tasks/main.yml'), 'name');

    expect($pin['dest'])->toBe('/etc/apt/preferences.d/incus')
        ->and($pin['content'])->toContain('Pin: version 1:{{ incus_version_pin }}*')->toContain('Pin-Priority: 1001')
        ->and($roleTask('incus', 'Install Incus')['ansible.builtin.apt']['name'])->toBe('incus=1:{{ incus_version_pin }}*')
        ->and(array_search('Pin Incus to the 7.x series', $names))->toBeLessThan(array_search('Install Incus', $names));
});

it('base template starts docker.socket, gives yak the docker group and runs sshd', function () use ($incusTasks) {
    expect($incusTasks())->toContain('systemctl enable --now docker.socket')
        ->toContain('usermod -aG docker yak')
        ->toContain('openssh-server')
        ->toContain('systemctl enable ssh');
});

it('caddy routes the Reverb paths on the dashboard host', function () {
    $caddy = file_get_contents(dirname(__DIR__, 3) . '/ansible/roles/ssl/templates/Caddyfile.j2');
    $dashboard = explode('*.{{ yak_domain }}', $caddy)[0];

    expect($dashboard)->toContain('@reverb path /app/* /apps/*')
        ->toContain('handle @reverb')
        ->toContain('reverse_proxy localhost:8080')
        ->toMatch('/handle @reverb \{.*?\}\s+handle \{/s')
        ->and($caddy)->toContain('forward_auth localhost:8080')->toContain('/_yak/auth');
});

it('caddy routes the terminal websocket to the bridge on the dashboard host', function () {
    $caddy = file_get_contents(dirname(__DIR__, 3) . '/ansible/roles/ssl/templates/Caddyfile.j2');
    $dashboard = explode('*.{{ yak_domain }}', $caddy)[0];

    expect($dashboard)->toContain('handle /terminal/ws {')
        ->toContain('reverse_proxy {{ yak_ssh_bridge_listen')
        ->and(strpos($dashboard, 'handle /terminal/ws'))->toBeLessThan(strpos($dashboard, "handle {\n        reverse_proxy localhost:8080"));
});

it('env template writes VAPID, system admin and dataset settings only when set', function () {
    $env = file_get_contents(dirname(__DIR__, 3) . '/ansible/roles/yak-container/templates/env.j2');

    foreach (['VAPID_PUBLIC_KEY', 'VAPID_PRIVATE_KEY', 'YAK_SYSTEM_ACCOUNT_ADMIN_IDS', 'YAK_DATASETS_S3_BUCKET', 'YAK_DATASETS_S3_SECRET'] as $key) {
        expect($env)->toMatch('/\{% if [^\n]*\| length > 0[^\n]*%\}\n(?:[^\n]*\n)*?' . $key . '=/');
    }
});

it('nginx proxies the Reverb paths with websocket upgrade', function () {
    $nginx = file_get_contents(dirname(__DIR__, 3) . '/docker/nginx-locations.conf');

    foreach (['/app/', '/apps/'] as $path) {
        preg_match('/location ' . preg_quote($path, '/') . ' \{(.*?)\}/s', $nginx, $block);
        expect($block)->not->toBeEmpty();
        expect($block[1])->toContain('proxy_pass http://127.0.0.1:8080')
            ->toContain('proxy_http_version 1.1')
            ->toContain('proxy_set_header Upgrade $http_upgrade')
            ->toContain('proxy_set_header Connection "upgrade"')
            ->toMatch('/proxy_read_timeout (3600|[4-9]\d{3}|\d{5,})s;/');
    }

    // The base image's server block owns `location /`; a second one would fail nginx's config check.
    expect($nginx)->not->toContain('location / {');
});

it('restarts only running sandboxes, and succeeds when none are running or one stops after the listing', function () use ($ansibleYaml) {
    $tasks = $ansibleYaml('ansible/roles/incus/tasks/main.yml');
    $script = collect($tasks)->firstWhere('name', 'Restart running sandboxes after an ACL or profile change')['ansible.builtin.shell'];

    $run = function (string $listing, string $restartError = '') use ($script): array {
        $bin = sys_get_temp_dir() . '/incus-stub-' . bin2hex(random_bytes(6));
        mkdir($bin);
        $log = $bin . '/restarted';
        file_put_contents($bin . '/incus', "#!/usr/bin/env bash\nif [ \"\$1\" = list ]; then printf '%s' " . escapeshellarg($listing) . '; elif [ -n "$RESTART_ERROR" ] && [ "$2" = "$FAILING_SANDBOX" ]; then echo "Error: $RESTART_ERROR" >&2; exit 1; else echo "$2" >> ' . escapeshellarg($log) . "; fi\n");
        chmod($bin . '/incus', 0755);
        $result = new Process(['bash', '-c', $script], env: ['PATH' => $bin . ':' . getenv('PATH'), 'FAILING_SANDBOX' => 'thread-7', 'RESTART_ERROR' => $restartError]);
        $outcome = [$result->run(), is_file($log) ? trim((string) file_get_contents($log)) : ''];
        array_map(unlink(...), glob("{$bin}/*") ?: []);
        rmdir($bin);

        return $outcome;
    };

    expect($run(''))->toBe([0, '']);
    expect($run("yak-base,RUNNING\nyak-tpl-acme,RUNNING\nthread-7,RUNNING\nthread-8,STOPPED\nthread-9,RUNNING\n"))
        ->toBe([0, "thread-7\nthread-9"]);

    foreach (['Instance is not running', 'The instance is already stopped', 'Instance is busy running a "stop" operation', 'Instance not found'] as $gone) {
        expect($run("thread-7,RUNNING\nthread-9,RUNNING\n", $gone))->toBe([0, 'thread-9'], $gone);
    }

    // A failed start leaves the sandbox down, so the deploy must report it.
    expect($run("thread-7,RUNNING\nthread-9,RUNNING\n", 'Failed start validation for device "eth0": Network not found'))->toBe([1, 'thread-9']);
});

it('keeps sandbox egress working when Docker starts after ufw', function () use ($ansibleYaml) {
    $docker = collect($ansibleYaml('ansible/roles/docker/tasks/main.yml'));
    $daemonConfig = $docker->firstWhere('name', 'Configure the Docker daemon')['ansible.builtin.copy']['content'];

    expect($daemonConfig)->toBe("{{ {'ip-forward-no-drop': true, 'dns': yak_dns_servers} | to_nice_json }}\n");

    $names = collect($ansibleYaml('ansible/roles/incus/tasks/main.yml'))->pluck('name')->values();
    $policy = $names->search('Set UFW default forward policy to ACCEPT (sandboxes need outbound NAT)');
    $flush = $names->search('Apply the forward policy before the base template is built');
    $baseTemplate = $names->search('Create base template container');

    expect($policy)->toBeInt()
        ->and($flush)->toBeGreaterThan($policy)
        ->and($baseTemplate)->toBeGreaterThan($flush);
});

it('resolves DNS for Docker and the sandboxes through yak_dns_servers', function () use ($ansibleYaml) {
    $task = collect($ansibleYaml('ansible/roles/incus/tasks/main.yml'))->firstWhere('name', "Point the sandbox bridge's dnsmasq at yak_dns_servers");

    expect($ansibleYaml('ansible/group_vars/yak.yml')['yak_dns_servers'])->toBe(['1.1.1.1', '8.8.8.8'])
        ->and($task['ansible.builtin.shell'])->toContain('no-resolv')
        ->and($task['ansible.builtin.shell'])->toContain("printf 'server=%s\\n' {{ yak_dns_servers | join(' ') }}");
});

it('leaves the MariaDB data folder to the uid MariaDB runs as', function () use ($ansibleYaml) {
    $folder = collect($ansibleYaml('ansible/roles/mariadb/tasks/main.yml'))->firstWhere('name', 'Ensure MariaDB data directory exists')['ansible.builtin.file'];

    expect($folder['owner'])->toBe('{{ mariadb_container_uid }}')
        ->and($folder['group'])->toBe('{{ mariadb_container_uid }}')
        ->and($ansibleYaml('ansible/group_vars/yak.yml')['mariadb_container_uid'])->toBe(999);
});

it('keeps module arguments out of the host journal from either folder a deploy runs in', function (string $config) {
    expect(file_get_contents(dirname(__DIR__, 3) . '/' . $config))->toMatch('/^no_target_syslog = true$/m');
})->with(['ansible.cfg', 'ansible/ansible.cfg']);

it('gives MariaDB two minutes to stop, also on a container that already runs', function () use ($ansibleYaml) {
    $container = collect($ansibleYaml('ansible/roles/mariadb/tasks/main.yml'))->firstWhere('name', 'Run MariaDB container')['community.docker.docker_container'];

    expect($container['stop_timeout'])->toBe(120)
        ->and($container['comparisons'])->toBe(['stop_timeout' => 'strict']);
});

it('lets only the sandbox bridge and the Yak containers reach the auth proxy through ufw', function () use ($ansibleYaml) {
    $task = collect($ansibleYaml('ansible/roles/yak-broker/tasks/main.yml'))->firstWhere('name', 'Allow sandboxes and the Yak container to reach the auth proxy');
    $vars = $ansibleYaml('ansible/group_vars/yak.yml');

    expect($task['community.general.ufw'])->toMatchArray([
        'rule' => 'allow',
        'direction' => 'in',
        'proto' => 'tcp',
        'to_ip' => "{{ yak_auth_proxy_address.split(':')[0] }}",
        'to_port' => "{{ yak_auth_proxy_address.split(':')[1] }}",
    ])
        ->and(collect($task['loop'])->pluck('from')->all())->toBe(['{{ yak_sandbox_subnet }}', '{{ yak_container_address }}', '{{ yak_worker_addresses[0] }}', '{{ yak_worker_addresses[1] }}'])
        ->and($vars['yak_sandbox_subnet'])->toBe('10.100.0.0/24')
        ->and($vars['yak_auth_proxy_address'])->toStartWith('10.100.0.1:');
});

it('reads the broker ids from the host before writing the app env', function () use ($ansibleYaml) {
    $tasks = collect($ansibleYaml('ansible/roles/yak-container/tasks/main.yml'));
    $names = $tasks->pluck('name')->values();
    $facts = $tasks->firstWhere('name', 'Use the broker user\'s ids for the credential socket')['ansible.builtin.set_fact'];

    expect($tasks->firstWhere('name', 'Read the broker user\'s ids')['ansible.builtin.getent'])->toBe(['database' => 'passwd', 'key' => '{{ yak_broker_user }}'])
        ->and($facts)->toBe([
            'yak_broker_uid' => '{{ ansible_facts.getent_passwd[yak_broker_user][1] }}',
            'yak_broker_gid' => '{{ ansible_facts.getent_passwd[yak_broker_user][2] }}',
        ])
        ->and($names->search('Template env file'))->toBeGreaterThan($names->search('Use the broker user\'s ids for the credential socket'))
        ->and($ansibleYaml('ansible/group_vars/yak.yml'))->not->toHaveKey('yak_broker_uid');
});

it('bakes the agent runner into yak-base where the broker starts it', function () use ($incusTasks) {
    $tasks = $incusTasks();

    expect($tasks)
        ->toContain('dist/yak-runner.tgz runner.mjs lib hooks package.json package-lock.json')
        ->toContain('tar -xzf /tmp/yak-runner.tgz -C /opt/yak-runner')
        ->toContain('cd /opt/yak-runner && npm ci --omit=dev')
        ->and(file_get_contents(dirname(__DIR__, 3) . '/broker/runner.go'))->toContain('"/opt/yak-runner/runner.mjs"');
});

it('installs the Python Agent SDK beside the Debian typing_extensions in yak-base', function () use ($incusTasks) {
    expect($incusTasks())->toContain('pip3 install --break-system-packages --ignore-installed typing_extensions claude-agent-sdk==');
});

it('bakes the welcome splash into yak-base and silences the Ubuntu banner', function () use ($incusTasks) {
    expect($incusTasks())
        ->toContain('chmod -x /etc/update-motd.d/*')
        ->toContain(': > /etc/legal')
        ->toContain('PrintLastLog no')
        ->toContain('incus file push /tmp/yak-motd.sh yak-base/usr/local/bin/yak-motd')
        ->toContain('/etc/profile.d/yak-motd.sh')
        ->and(is_executable(dirname(__DIR__, 3) . '/ansible/roles/incus/files/yak-motd.sh'))->toBeTrue();
});

it('runs an installation\'s own yak-base extras and rebuilds when they change', function () use ($incusTasks, $ansibleYaml) {
    $vars = $ansibleYaml('ansible/group_vars/yak.yml');

    expect($vars['yak_sandbox_base_extras'])->toBe('')
        ->and($vars['yak_sandbox_base_marker'])->toContain('yak_sandbox_base_extras_hash')
        ->and($incusTasks())
        ->toContain('incus file pull yak-base/etc/yak/{{ yak_sandbox_base_marker }}')
        ->toContain('touch /etc/yak/{{ yak_sandbox_base_marker }}')
        ->toContain('incus exec yak-base -- bash -euo pipefail /tmp/yak-base-extras.sh')
        ->and(file_get_contents(dirname(__DIR__, 3) . '/ansible/roles/yak-container/templates/env.j2'))
        ->toContain('YAK_SANDBOX_BASE_EXTRAS_HASH={{ yak_sandbox_base_extras_hash }}')
        ->toContain('YAK_SANDBOX_BASE_EXTRAS_DESCRIPTION={{ yak_sandbox_base_extras_description');
});

it('installs the language servers and data tools into yak-base', function () use ($incusTasks) {
    expect($incusTasks())
        ->toContain('setup_22.x')
        ->toContain('shellcheck')
        ->toContain('/usr/local/bin/yq')
        ->toContain('duckdb-cli-linux-${ARCH}.tar.gz')
        ->toContain('/usr/local/bin/laravel-lsp')
        ->toContain('npm install -g intelephense typescript typescript-language-server')
        ->toContain('imagemagick poppler-utils htop hyperfine')
        ->toContain('astral-sh/uv/releases/download/');
});

it('starts interactive sandbox shells in the workspace', function () use ($incusTasks) {
    expect($incusTasks())->toContain('incus file push /tmp/yak-workspace.sh yak-base/etc/profile.d/yak-workspace.sh')
        ->and(file_get_contents(dirname(__DIR__, 3) . '/ansible/roles/incus/files/yak-workspace.sh'))->toContain('cd /workspace');
});

it('creates the sandbox yak user with the uid the app runs the agent as', function () use ($incusTasks) {
    expect($incusTasks())->toContain('useradd -m -u 1001 -s /bin/bash yak')
        ->and(file_get_contents(dirname(__DIR__, 3) . '/app/Services/Threads/OneShotRuns.php'))->toContain('SANDBOX_USER_ID = 1001');
});

it('matches thread preview hosts with a Host regex, since Caddy host wildcards cover whole labels only', function () {
    $template = file_get_contents(dirname(__DIR__, 3) . '/ansible/roles/ssl/templates/thread-preview.caddy.j2');

    expect($template)->toContain('@threadPreview header_regexp Host ^t-[a-z0-9]+(--[a-z0-9]+(-[a-z0-9]+)*)?\.')
        ->not->toMatch('/@threadPreview host t-\*/');
});

it('keeps apostrophes out of the yak-base install script and the comments of its task', function () {
    $tasks = file_get_contents(dirname(__DIR__, 3) . '/ansible/roles/incus/tasks/main.yml');

    expect(preg_match("/- name: Create base template container\n(.*?)\n  when:/s", $tasks, $task))->toBe(1)
        ->and(preg_match("/bash -euo pipefail -c '\n(.*?)\n    '\n/s", $task[1], $script))->toBe(1)
        ->and($script[1])->toContain('touch /etc/yak/')
        ->not->toContain("'");

    // Ansible refuses a shell task whose quotes do not balance, also when the odd one is in a comment.
    expect(preg_grep("/^\s*#.*'/", explode("\n", $task[1])))->toBe([]);
});

it('renders one environment line for each dataset login and none when there are none', function () use ($ansibleYaml) {
    $env = file_get_contents(dirname(__DIR__, 3) . '/ansible/roles/yak-container/templates/env.j2');
    $vars = $ansibleYaml('ansible/group_vars/yak.yml');

    expect($vars['yak_dataset_secrets'])->toBe([])
        ->and($env)->toContain("{% for name, value in (yak_dataset_secrets | default({})).items() %}\nYAK_DATASET_SECRET_{{ name }}={{ value }}\n{% endfor %}")
        ->and(file_get_contents(dirname(__DIR__, 3) . '/ansible/playbook.yml'))->toContain('yak_dataset_secrets');
});

it('keeps container env secrets out of the logs', function () {
    $withNestedTasks = function (mixed $task) use (&$withNestedTasks): array {
        if (! is_array($task)) {
            return [];
        }

        return [$task, ...collect(['block', 'rescue', 'always'])->flatMap(fn (string $key): array => collect($task[$key] ?? [])->flatMap($withNestedTasks)->all())->all()];
    };

    $tasks = collect(glob(dirname(__DIR__, 3) . '/ansible/roles/*/tasks/*.yml'))
        ->flatMap(fn (string $path): array => Yaml::parseFile($path) ?? [])
        ->flatMap($withNestedTasks)
        // The worker container's inline variables are a plain flag and the address of Reverb; its secrets come from the env file.
        ->filter(fn (mixed $task): bool => is_array($task) && array_diff(array_keys($task['community.docker.docker_container']['env'] ?? []), ['YAK_HOLD_JOBS', 'REVERB_HOST', 'REVERB_PORT']) !== []);

    expect($tasks)->not->toBeEmpty()
        ->and($tasks->reject(fn (array $task): bool => ($task['no_log'] ?? false) === true)->pluck('name')->all())->toBe([]);
});

it('gives the telemetryd data directory to the user the image runs as', function () {
    $tasks = Yaml::parseFile(dirname(__DIR__, 3) . '/ansible/roles/telemetryd/tasks/main.yml');
    $directory = collect($tasks)->firstWhere('name', 'Ensure telemetryd data directory exists')['ansible.builtin.file'];

    expect((string) $directory['owner'])->toBe('10001')
        ->and((string) $directory['group'])->toBe('10001');
});

it('gives the redis data directory to the user redis runs as, so a deploy never takes it back', function () {
    $tasks = Yaml::parseFile(dirname(__DIR__, 3) . '/ansible/roles/redis/tasks/main.yml');
    $directory = collect($tasks)->firstWhere('name', 'Ensure Redis data directory exists')['ansible.builtin.file'];

    expect((string) $directory['owner'])->toBe('999')
        ->and((string) $directory['group'])->toBe('1000');
});

it('moves leftover database jobs to redis on every deploy, before tasks resume', function () {
    $names = collect(Yaml::parseFile(dirname(__DIR__, 3) . '/ansible/roles/yak-container/tasks/main.yml'))->pluck('name')->values();

    $move = $names->search('Move jobs left on the database queue to Redis');

    expect($move)->not->toBeFalse()
        ->and($move)->toBeGreaterThan($names->search('Clear drain flag so workers resume'))
        ->and($move)->toBeLessThan($names->search('Resume tasks a drain force-failed for this deploy'));
});

it('keeps the redis password in a config file only the redis user can read', function () {
    $tasks = collect(Yaml::parseFile(dirname(__DIR__, 3) . '/ansible/roles/redis/tasks/main.yml'));
    $config = $tasks->firstWhere('name', 'Write Redis config')['ansible.builtin.template'];
    $container = $tasks->firstWhere('name', 'Run Redis container')['community.docker.docker_container'];

    expect($config['src'])->toBe('redis.conf.j2')
        ->and((string) $config['mode'])->toBe('0600')
        ->and((string) $config['owner'])->toBe('999')
        ->and((string) $config['group'])->toBe('1000')
        ->and($container['command'])->not->toContain('requirepass')
        ->and($container['command'])->toContain('redis.conf');
});

it('caps redis memory without evicting queued jobs', function () {
    $template = file_get_contents(dirname(__DIR__, 3) . '/ansible/roles/redis/templates/redis.conf.j2');

    expect($template)->toContain('requirepass {{ redis_password }}')
        ->toContain('maxmemory {{ redis_maxmemory }}')
        ->toContain('maxmemory-policy noeviction')
        ->toContain('appendonly yes');
});
