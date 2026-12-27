<?php

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Yaml\Yaml;

$role = fn (string $path): string => base_path("ansible/roles/yak-runner-telemetry/{$path}");

$main = fn (string $path): string => base_path("ansible/roles/telemetryd/{$path}");

$withoutAnsible = fn () => Process::run('command -v ansible-playbook')->failed();

$withoutCollector = fn () => Process::run('command -v otelcol-contrib')->failed() || $withoutAnsible();

/**
 * Runs tasks as one server with real Ansible on this machine, with stand-ins for commands first on the PATH.
 *
 * @return array{ok: bool, output: string, files: array<string, string>}
 */
$run = function (string $host, array $tasks, array $vars, array $stubs = []): array {
    $dir = storage_path('framework/testing/telemetry-runner-' . uniqid());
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
        'yak_link_interface', 'yak_link_main_address', 'yak_auth_proxy_address',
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
            'PATH' => "{$dir}/bin:" . getenv('PATH'),
        ])->run(['ansible-playbook', '-i', "{$dir}/hosts.yml", "{$dir}/play.yml", '-e', "out={$dir}", '-e', "@{$dir}/vars.json"]);

        return [
            'ok' => $result->successful(),
            'output' => $result->output() . $result->errorOutput(),
            'files' => collect(File::files($dir))->mapWithKeys(fn (SplFileInfo $file): array => [$file->getFilename() => file_get_contents($file->getPathname())])->all(),
        ];
    } finally {
        File::deleteDirectory($dir);
    }
};

/** The collector config and unit drop-in as a runner gets them. */
$render = function (string $host) use ($run, $role): array {
    $result = $run($host, array_map(fn (string $name): array => [
        'ansible.builtin.template' => ['src' => $role("templates/{$name}.j2"), 'dest' => "{{ out }}/{$name}"],
    ], ['config.yaml', 'override.conf']), ['telemetryd_ingest_token' => 'ingest-secret']);

    expect($result['ok'])->toBeTrue($result['output']);

    return $result['files'];
};

$ufwStub = fn (array $rules): array => ['ufw' => "if [ \"\$1\" = show ]; then cat <<'END'\n" . implode("\n", $rules) . "\nEND\nelse echo \"\$*\" >> \"\$(dirname \"\$0\")/../deleted\"; fi"];

$rule = fn (string $from): string => "ufw allow in on wg-yak from {$from} to 10.90.0.1 port 4319 proto tcp comment 'Yak telemetry link'";

it('publishes telemetryd on loopback only while there are runners', function (array $runners, array $ports) use ($run, $main) {
    $container = collect(Yaml::parseFile($main('tasks/main.yml')))->firstWhere('name', 'Run telemetryd container')['community.docker.docker_container'];
    $result = $run('yak', [['ansible.builtin.copy' => ['content' => "{{ {'ports': ports} | to_json }}", 'dest' => '{{ out }}/ports'], 'vars' => ['ports' => $container['published_ports']]]], ['yak_runner_names' => $runners]);

    expect($result['ok'])->toBeTrue($result['output'])
        ->and(json_decode($result['files']['ports'], true))->toBe(['ports' => $ports])
        // The default comparison would keep the port of a runner that left.
        ->and($container['comparisons'])->toBe(['published_ports' => 'strict']);
})->with([
    'none' => [[], []],
    'one' => [['runner-1'], ['127.0.0.1:4319:4319']],
    'two' => [['runner-1', 'runner-2'], ['127.0.0.1:4319:4319']],
])->skip($withoutAnsible);

it('offers telemetryd on the link only with runners', function () use ($main) {
    $offer = collect(Yaml::parseFile($main('tasks/main.yml')))->firstWhere('name', 'Offer telemetryd to the runners over the link');

    expect($offer)->toMatchArray(['ansible.builtin.include_tasks' => 'runners.yml', 'when' => 'yak_runner_names | length > 0'])
        ->and(file_get_contents($main('templates/yak-telemetry-link.socket.j2')))
        ->toContain('ListenStream={{ yak_link_main_address }}:4319')
        ->toContain('FreeBind=true')
        ->and(file_get_contents($main('templates/yak-telemetry-link.service.j2')))
        ->toContain('systemd-socket-proxyd 127.0.0.1:4319')
        ->toContain('DynamicUser=true');
});

it('keeps the telemetry port open to exactly the link addresses of the runners', function (array $runners, array $gone) use ($run, $main, $rule, $ufwStub) {
    $servers = ['runner-1' => ['link' => '10.90.0.2'], 'runner-2' => ['link' => '10.90.0.3']];
    $tasks = collect(Yaml::parseFile($main('tasks/runners.yml')))->keyBy('name');
    $close = $tasks['Close the telemetry port to addresses that are gone'];
    $result = $run('yak', [$close], ['yak_runner_names' => $runners, 'yak_servers' => $servers], $ufwStub([
        $rule('10.90.0.2'),
        $rule('10.90.0.3'),
        "ufw allow in on wg-yak from 10.90.0.3 to 10.90.0.1 port 6379 proto tcp comment 'Yak Redis link'",
    ]));

    expect($result['ok'])->toBeTrue($result['output'])
        ->and($result['files']['deleted'] ?? '')->toBe(implode('', array_map(fn (string $from): string => "delete allow in on wg-yak from {$from} to 10.90.0.1 port 4319 proto tcp\n", $gone)))
        ->and($tasks['Open the telemetry port to the runners']['community.general.ufw'])->toMatchArray([
            'interface' => '{{ yak_link_interface }}',
            'from_ip' => '{{ yak_servers[item].link }}',
            'port' => '4319',
        ]);
})->with([
    'two stay' => [['runner-1', 'runner-2'], []],
    'one leaves' => [['runner-1'], ['10.90.0.3']],
])->skip($withoutAnsible);

it('removes the units and the rules with the last runner', function () use ($run, $rule, $ufwStub) {
    $remove = collect(Yaml::parseFile(base_path('ansible/roles/yak-link/tasks/remove.yml')))->keyBy('name');
    $look = collect(Yaml::parseFile(base_path('ansible/roles/yak-link/tasks/main.yml')))->firstWhere('name', 'Look for a link that no runner needs');

    expect($look['loop'])->toContain('/etc/systemd/system/yak-telemetry-link.socket')
        ->and(array_column($remove['Stop the telemetry link']['loop'], 'name'))->toBe(['yak-telemetry-link.socket', 'yak-telemetry-link.service'])
        ->and($remove['Remove the files of the link']['loop'])->toContain('/etc/systemd/system/yak-telemetry-link.socket', '/etc/systemd/system/yak-telemetry-link.service');

    $result = $run('yak', [$remove['Close the telemetry port to the runners']], [], $ufwStub([$rule('10.90.0.2')]));

    expect($result['ok'])->toBeTrue($result['output'])
        ->and($result['files']['deleted'])->toBe("delete allow in on wg-yak from 10.90.0.2 to 10.90.0.1 port 4319 proto tcp\n");
})->skip($withoutAnsible);

it('collects the metrics and the chosen journal lines of a runner under its own name', function (string $host) use ($render) {
    $text = $render($host)['config.yaml'];
    $config = Yaml::parse($text);

    expect($text)->not->toContain('ingest-secret')
        ->and(array_keys($config['receivers']))->toBe(['host_metrics', 'journald/units', 'journald/kernel'])
        ->and($config['receivers']['host_metrics']['collection_interval'])->toBe('15s')
        ->and(array_keys($config['receivers']['host_metrics']['scrapers']))->toBe(['cpu', 'load', 'memory', 'network', 'filesystem'])
        ->and($config['receivers']['host_metrics']['scrapers']['cpu']['metrics']['system.cpu.utilization']['attributes'])->toBe(['state'])
        ->and($config['receivers']['journald/units'])->toMatchArray(['units' => ['yak-broker', 'incus', 'ssh', 'wg-quick@wg-yak'], 'priority' => 'info'])
        ->and($config['receivers']['journald/kernel'])->toMatchArray(['dmesg' => true, 'priority' => 'warning'])
        ->and($config['processors']['memory_limiter']['limit_mib'])->toBe(200)
        ->and($config['processors']['resource']['attributes'])->toBe([
            ['key' => 'host.name', 'value' => $host, 'action' => 'upsert'],
            ['key' => 'service.name', 'value' => 'yak-runner', 'action' => 'upsert'],
        ])
        ->and($config['exporters']['otlp_http'])->toMatchArray([
            'endpoint' => 'http://10.90.0.1:4319',
            'auth' => ['authenticator' => 'bearertokenauth'],
            // Never give up: the link may be away for an hour.
            'retry_on_failure' => ['max_elapsed_time' => 0],
        ])
        ->and($config['extensions']['bearertokenauth'])->toBe(['filename' => '/etc/otelcol-contrib/token'])
        ->and($config['exporters']['otlp_http']['sending_queue']['storage'])->toBe('file_storage')
        // One queue for metrics and one for logs.
        ->and($config['exporters']['otlp_http']['sending_queue']['sizer'])->toBe('bytes')
        ->and(2 * $config['exporters']['otlp_http']['sending_queue']['queue_size'])->toBeLessThanOrEqual(200 * 1024 * 1024)
        // Nothing listens on a runner for this.
        ->and($config['service']['telemetry']['metrics'])->toBe(['level' => 'none']);
})->with(['runner-1', 'runner-2'])->skip($withoutAnsible);

it('writes a collector config that the collector takes', function () use ($render) {
    $file = storage_path('framework/testing/otelcol-' . uniqid() . '.yaml');
    // systemd makes this folder on a runner.
    File::put($file, str_replace('/var/lib/otelcol-contrib', dirname($file), $render('runner-1')['config.yaml']));

    try {
        $result = Process::run(['otelcol-contrib', 'validate', "--config={$file}"]);
    } finally {
        File::delete($file);
    }

    expect($result->successful())->toBeTrue($result->errorOutput())
        ->and($result->output() . $result->errorOutput())->not->toContain('deprecated');
})->skip($withoutCollector);

it('limits the collector and lets it read the journal by group', function () use ($render, $role) {
    $tasks = collect(Yaml::parseFile($role('tasks/main.yml')))->keyBy('name');

    expect($render('runner-1')['override.conf'])
        ->toContain("ExecStart=\nExecStart=/usr/bin/otelcol-contrib --config=/etc/otelcol-contrib/yak.yaml\n")
        ->toContain("SupplementaryGroups=systemd-journal\n")
        ->toContain("StateDirectory=otelcol-contrib\n")
        ->toContain("MemoryMax=300M\n")
        ->toContain("CPUQuota=50%\n")
        ->toContain("NoNewPrivileges=true\n")
        ->and($tasks['Write the ingest token of the collector'])->toMatchArray(['no_log' => true, 'diff' => false])
        ->and($tasks['Write the ingest token of the collector']['ansible.builtin.copy'])->toMatchArray([
            'content' => '{{ telemetryd_ingest_token }}',
            'owner' => 'otelcol-contrib',
            'mode' => '0400',
        ])
        ->and(file_get_contents($role('tasks/main.yml')))->not->toContain('telemetryd_query_token');
});

it('fails the runner with a clear message when the download fails', function () use ($run, $role) {
    $block = collect(Yaml::parseFile($role('tasks/main.yml')))->firstWhere('name', 'Install the collector');
    $block['block'][0]['ansible.builtin.get_url']['url'] = 'file:///nonexistent/otelcol.deb';
    $block['block'][0]['ansible.builtin.get_url']['dest'] = '{{ out }}/otelcol.deb';
    $result = $run('runner-1', [$block], ['yak_otelcol_version' => '0.0.0', 'yak_otelcol_sha256' => str_repeat('0', 64)]);

    expect($result['ok'])->toBeFalse()
        ->and($result['output'])->toContain('The collector 0.0.0 could not be installed on runner-1');
})->skip($withoutAnsible);

it('sets up the collector last on a runner', function () {
    $play = collect(Yaml::parseFile(base_path('ansible/playbook.yml')))->firstWhere('name', 'Set up the runners');

    expect(Arr::last($play['roles']))->toBe(['role' => 'yak-runner-telemetry', 'tags' => ['yak-runner-telemetry']]);
});

it('keeps the sandboxes of a runner away from the telemetry port', function () use ($run) {
    $script = Process::run(['python3', base_path('ansible/roles/incus/files/private_ranges.py'), '10.101.0.1', '10.100.0.1']);
    $result = $run('runner-1', [['ansible.builtin.template' => ['src' => base_path('ansible/roles/incus/templates/yak-sandbox-acl.yaml.j2'), 'dest' => '{{ out }}/acl.yaml']]], [
        'yak_sandbox_bridge_host' => '10.101.0.1',
        'yak_sandbox_proxy_host' => '10.100.0.1',
        'yak_sandbox_ingress_sources' => ['10.90.0.1'],
        'yak_host_public_cidrs' => '198.51.100.2/32',
        'yak_private_ranges' => trim($script->output()),
    ]);

    expect($result['ok'])->toBeTrue($result['output']);

    $link = ip2long('10.90.0.1');
    $covers = function (array $rule) use ($link): bool {
        return collect(explode(',', (string) ($rule['destination'] ?? '0.0.0.0/0')))->contains(function (string $cidr) use ($link): bool {
            [$address, $bits] = explode('/', $cidr);
            $mask = $bits === '0' ? 0 : -1 << (32 - (int) $bits);

            return ($link & $mask) === (ip2long($address) & $mask);
        });
    };
    // Drop rules beat allow rules, so one drop without a port closes the address.
    $egress = collect(Yaml::parse($result['files']['acl.yaml'])['egress']);

    expect($egress->contains(fn (array $rule): bool => $rule['action'] === 'drop' && ! isset($rule['destination_port']) && ! isset($rule['protocol']) && isset($rule['destination']) && $covers($rule)))->toBeTrue();
})->skip($withoutAnsible);
