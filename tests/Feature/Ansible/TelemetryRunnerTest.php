<?php

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\AnsibleRender;

$role = fn (string $path): string => base_path("ansible/roles/yak-runner-telemetry/{$path}");

$main = fn (string $path): string => base_path("ansible/roles/telemetryd/{$path}");

$withoutAnsible = fn () => Process::run('command -v ansible-playbook')->failed();

$withoutCollector = fn () => Process::run('command -v otelcol-contrib')->failed() || $withoutAnsible();

/**
 * Runs the collector until its standard output holds every one of the texts, then stops it.
 *
 * @param  list<string>  $texts
 */
function runnerCollectorOutput(string $config, array $texts): string
{
    $sent = '';
    $collector = Process::timeout(30)->start(['otelcol-contrib', "--config={$config}"]);
    $collector->waitUntil(function (string $type, string $output) use (&$sent, $texts): bool {
        $sent .= $type === 'out' ? $output : '';

        return str_ends_with($sent, "\n") && collect($texts)->every(fn (string $text): bool => str_contains($sent, $text));
    });
    $collector->stop();

    return $sent;
}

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
    static $rendered = [];
    if (isset($rendered[$host])) {
        return $rendered[$host];
    }

    $result = $run($host, array_map(fn (string $name): array => [
        'ansible.builtin.template' => ['src' => $role("templates/{$name}.j2"), 'dest' => "{{ out }}/{$name}"],
    ], ['config.yaml', 'override.conf']), ['telemetryd_ingest_token' => 'ingest-secret']);

    expect($result['ok'])->toBeTrue($result['output']);

    return $rendered[$host] = $result['files'];
};

$ufwStub = fn (array $rules): array => ['ufw' => "if [ \"\$1\" = show ]; then cat <<'END'\n" . implode("\n", $rules) . "\nEND\nelse echo \"\$*\" >> \"\$(dirname \"\$0\")/../deleted\"; fi"];

$rule = fn (string $from): string => "ufw allow in on wg-yak from {$from} to 10.90.0.1 port 4319 proto tcp comment 'Yak telemetry link'";

it('publishes telemetryd on loopback only while there are runners', function () use ($run, $main) {
    $container = collect(Yaml::parseFile($main('tasks/main.yml')))->firstWhere('name', 'Run telemetryd container')['community.docker.docker_container'];
    $cases = ['none' => [], 'one' => ['runner-1'], 'two' => ['runner-1', 'runner-2']];
    $result = $run('yak', array_map(function (string $case) use ($cases, $container): array {
        $task = AnsibleRender::content($case, "{{ {'ports': ports} | to_json }}");
        $task['vars'] += ['yak_runner_names' => $cases[$case], 'ports' => $container['published_ports']];

        return $task;
    }, array_keys($cases)), []);
    $published = fn (string $case): array => json_decode(AnsibleRender::files($result['output'])[$case], true)['ports'];

    expect($result['ok'])->toBeTrue($result['output'])
        ->and($published('none'))->toBe([])
        ->and($published('one'))->toBe(['127.0.0.1:4319:4319'])
        ->and($published('two'))->toBe(['127.0.0.1:4319:4319'])
        // The default comparison would keep the port of a runner that left.
        ->and($container['comparisons'])->toBe(['published_ports' => 'strict']);
})->skip($withoutAnsible);

it('raises the swap limit of telemetryd together with its memory limit', function () use ($run, $main) {
    $container = collect(Yaml::parseFile($main('tasks/main.yml')))->firstWhere('name', 'Run telemetryd container')['community.docker.docker_container'];
    $result = $run('yak', [['ansible.builtin.copy' => ['content' => $container['memory'] . ' ' . $container['memory_swap'], 'dest' => '{{ out }}/limits']]], ['telemetryd_memory_limit' => '3g']);

    expect($result['ok'])->toBeTrue($result['output'])
        ->and($result['files']['limits'])->toBe('3g 6442450944');
})->skip($withoutAnsible);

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
        ->and($config['receivers']['journald/units'])->toMatchArray(['units' => ['yak-broker', 'incus', 'wg-quick@wg-yak'], 'priority' => 'info'])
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
            'content' => '{{ yak_runner_ingest_token }}',
            'owner' => 'otelcol-contrib',
            'mode' => '0400',
        ])
        ->and(file_get_contents($role('tasks/main.yml')))->not->toContain('telemetryd_query_token');
})->skip($withoutAnsible);

it('gives the download and the package step a time limit', function () use ($role) {
    [$download, $install] = collect(Yaml::parseFile($role('tasks/main.yml')))->firstWhere('name', 'Install the collector')['block'];

    expect($download)->toMatchArray(['async' => 600, 'poll' => 5])
        ->and($install['ansible.builtin.apt']['lock_timeout'])->toBe(120);
});

it('fails the runner with a clear message when the download fails', function () use ($run, $role) {
    $block = collect(Yaml::parseFile($role('tasks/main.yml')))->firstWhere('name', 'Install the collector');
    $block['block'][0]['ansible.builtin.get_url']['url'] = 'file:///nonexistent/otelcol.deb';
    $block['block'][0]['ansible.builtin.get_url']['dest'] = '{{ out }}/otelcol.deb';
    // The role looks every 5 seconds; the time limit itself is checked above.
    $block['block'][0]['poll'] = 1;
    $result = $run('runner-1', [$block], ['yak_otelcol_version' => '0.0.0', 'yak_otelcol_sha256' => str_repeat('0', 64)]);

    expect($result['ok'])->toBeFalse()
        ->and($result['output'])->toContain('The collector 0.0.0 could not be installed on runner-1');
})->skip($withoutAnsible);

it('sets up the collectors in a play of their own, after everything else', function () {
    $plays = collect(Yaml::parseFile(base_path('ansible/playbook.yml')));
    $play = $plays->last();

    expect($play['name'])->toBe('Set up the collectors of the runners')
        ->and($play)->toMatchArray(['hosts' => 'all', 'become' => true, 'gather_facts' => false, 'force_handlers' => true, 'tags' => ['yak-runner', 'yak-runner-telemetry']])
        ->and($play['vars_files'])->toBe($plays->firstWhere('name', 'Check the brokers of the runners')['vars_files'])
        ->and($play['pre_tasks'][0])->toMatchArray(['ansible.builtin.meta' => 'end_host', 'when' => 'inventory_hostname not in yak_runner_names', 'tags' => 'always'])
        ->and($play['roles'])->toBe([['role' => 'yak-runner-telemetry']]);
});

it('gives telemetryd a token of its own for runners only', function (array $runners, string $expected) use ($run, $main) {
    $env = collect(Yaml::parseFile($main('tasks/main.yml')))->firstWhere('name', 'Run telemetryd container')['community.docker.docker_container']['env'];
    $groupVars = Yaml::parseFile(base_path('ansible/group_vars/yak.yml'));
    $result = $run('yak', [['ansible.builtin.copy' => ['content' => "{{ {'token': token, 'string': token is string} | to_json }}", 'dest' => '{{ out }}/token'], 'vars' => ['token' => $env['TELEMETRYD_AUTH_INGEST_TOKEN']]]], [
        'yak_runner_names' => $runners,
        'telemetryd_ingest_token' => 'app-secret',
        'yak_runner_ingest_token' => $groupVars['yak_runner_ingest_token'],
    ]);

    expect($result['ok'])->toBeTrue($result['output']);

    $token = json_decode($result['files']['token'], true);

    // A list would reach Docker as something else than a string.
    expect($token['token'])->toBe($expected)->and($token['string'])->toBeTrue();
})->with([
    'none' => [[], 'app-secret'],
    'one' => [['runner-1'], '["app-secret", "' . hash('sha256', 'yak-runner-telemetry:app-secret') . '"]'],
])->skip($withoutAnsible);

it('leaves the handler quiet without the package', function () use ($role) {
    $restart = Yaml::parseFile($role('handlers/main.yml'))[0];

    expect($restart['failed_when'])->toBe("yak_collector_restart is failed and 'Could not find' not in yak_collector_restart.msg | default('')");
});

it('fails the role when the collector does not stay up', function (string $restarts, bool $ok) use ($run, $role) {
    $tasks = collect(Yaml::parseFile($role('tasks/main.yml')))->keyBy('name');
    $result = $run('runner-1', [$tasks['Watch the collector for restarts'], $tasks['Check that the collector stays up']], [], [
        'systemctl' => "[ \"\$1\" = show ] && {$restarts}\nexit 0",
        'sleep' => 'exit 0',
    ]);

    expect($result['ok'])->toBe($ok, $result['output'])
        ->and(str_contains($result['output'], 'The collector of runner-1 does not stay up'))->toBe(! $ok);
})->with([
    'steady' => ['echo 0', true],
    'restart loop' => ['date +%N', false],
])->skip($withoutAnsible);

/** Real journal records through the real collector: a stand-in journalctl prints them, a file takes what would leave. */
it('sends only chosen parts of the journal lines', function () use ($render) {
    $dir = storage_path('framework/testing/otelcol-logs-' . uniqid());
    File::ensureDirectoryExists($dir);

    $record = fn (string $message, array $fields = []): string => json_encode($fields + [
        '__CURSOR' => uniqid(), '__REALTIME_TIMESTAMP' => (string) (now()->getTimestamp() * 1_000_000), 'PRIORITY' => '6',
        '_PID' => '812', '_SYSTEMD_UNIT' => 'yak-broker.service', '_CMDLINE' => 'secret-command-line', 'MESSAGE' => $message,
    ], JSON_UNESCAPED_SLASHES);
    $broker = fn (array $line): string => $record(json_encode(['time' => '2026-01-01T00:00:00Z'] + $line));

    File::put("{$dir}/units", implode("\n", [
        $broker(['level' => 'WARN', 'msg' => 'start refused', 'channel' => 'secret-channel', 'reason' => 'credential_exposure']),
        $broker(['level' => 'ERROR', 'msg' => 'start runner failed', 'channel' => 'secret-channel', 'error' => 'exit status 1']),
        $broker(['level' => 'INFO', 'msg' => 'nested', 'error' => ['text' => 'secret-nested'], 'reason' => ['secret-list'], 'line' => 'secret-line']),
        // The error of a kill carries what the command in the sandbox printed.
        $broker(['level' => 'WARN', 'msg' => 'kill failed', 'channel' => 'secret-channel', 'error' => 'kill runners in thread-1: exit status 1: secret-output']),
        $broker(['level' => 'WARN', 'msg' => 'runner stderr', 'channel' => 'secret-channel', 'line' => 'secret-stderr']),
        $broker(['level' => 'WARN', 'msg' => ['secret-msg']]),
        $record('{"level":"WARN","msg":"secret-broken'),
        $record('panic: secret-panic'),
        $record('null'),
        $record('"secret-string"'),
        // How journalctl prints a message that is not text.
        $record('', ['MESSAGE' => [115, 101, 99, 114, 101, 116]]),
        $record('secret-coredump', ['_SYSTEMD_UNIT' => 'systemd-coredump@1.service', 'COREDUMP_UNIT' => 'yak-broker.service']),
        $record('yak-broker.service: Failed with result exit-code.', ['_PID' => '1', '_SYSTEMD_UNIT' => 'init.scope', 'UNIT' => 'yak-broker.service']),
        $record('Daemon started', ['_SYSTEMD_UNIT' => 'incus.service']),
        // dnsmasq writes one such line per sandbox or template copy, over and over. A warning stays.
        $record('read /var/lib/incus/networks/yak-sandbox/dnsmasq.hosts/thread-1.eth0', ['_SYSTEMD_UNIT' => 'incus.service']),
        $record('read /var/lib/incus/networks/yak-sandbox/dnsmasq.hosts failed', ['_SYSTEMD_UNIT' => 'incus.service', 'PRIORITY' => '4']),
        // Template names hold the slug of a repository, which only admins may see: a copy, its
        // source on the main server, a cut name with a hash and a name cut short.
        $record('Copy yak-tpl-secret-repo-r7-v3 of yak-tpl-secret-repo/ready-v3, yak-tpl-secret-organisation-secret-na-1a2b3c4d-r12-v4 and yak-tpl-secret-', ['_SYSTEMD_UNIT' => 'incus.service']),
        // The same as bytes, which the replacement would not see.
        $record('', ['_SYSTEMD_UNIT' => 'incus.service', 'MESSAGE' => array_values(unpack('C*', 'yak-tpl-secret'))]),
        // The last line of each journal: once it left, all lines before it have.
        $record('zz units read', ['_SYSTEMD_UNIT' => 'incus.service']),
    ]) . "\n");
    $kernel = ['_TRANSPORT' => 'kernel', '_SYSTEMD_UNIT' => null, 'PRIORITY' => '4'];
    File::put("{$dir}/kernel", implode("\n", [
        $record('[UFW BLOCK] IN=eth0 SRC=203.0.113.9', $kernel),
        $record('EXT4-fs error', $kernel),
        $record('audit: apparmor="DENIED" profile="incus-yak-tpl-secret-repo-r7-v3_</var/lib/incus>" comm="yak-tpl-secret-"', $kernel),
        $record('zz kernel read', $kernel),
    ]) . "\n");
    File::put("{$dir}/journalctl", "#!/bin/sh\ncase \"\$*\" in *--version*) echo 'systemd 257'; exit ;; *--dmesg*) cat {$dir}/kernel ;; *) cat {$dir}/units ;; esac\nexec sleep 30\n");
    chmod("{$dir}/journalctl", 0755);

    $config = Yaml::parse($render('runner-1')['config.yaml']);
    foreach (['journald/units', 'journald/kernel'] as $receiver) {
        unset($config['receivers'][$receiver]['storage']);
        $config['receivers'][$receiver]['journalctl_path'] = "{$dir}/journalctl";
    }
    unset($config['receivers']['host_metrics'], $config['service']['pipelines']['metrics'], $config['processors']['transform']);
    $config['exporters'] = ['file' => ['path' => '/dev/stdout']];
    unset($config['extensions'], $config['service']['extensions']);
    $config['service']['pipelines']['logs']['exporters'] = ['file'];
    File::put("{$dir}/config.yaml", Yaml::dump($config, 10, 2));

    try {
        $sent = runnerCollectorOutput("{$dir}/config.yaml", ['zz units read', 'zz kernel read']);
    } finally {
        File::deleteDirectory($dir);
    }

    $lines = collect(explode("\n", trim($sent)))->filter()
        ->flatMap(fn (string $batch): array => data_get(json_decode($batch, true), 'resourceLogs.*.scopeLogs.*.logRecords.*'))
        ->map(fn (array $line): array => [
            data_get($line, 'body.stringValue'),
            $line['severityText'] ?? null,
            collect($line['attributes'])->mapWithKeys(fn (array $attribute): array => [$attribute['key'] => $attribute['value']['stringValue']])->all(),
        ])
        ->sortBy(0)->values()->all();
    $unit = fn (string $name): array => ['systemd.unit' => $name];

    // A second argument of toContain() would be one more text to look for, not a message.
    expect(str_contains($sent, 'secret'))->toBeFalse($sent)
        ->and($lines)->toBe([
            ['Copy yak-tpl-r7-v3 of yak-tpl-/ready-v3, yak-tpl-r12-v4 and yak-tpl-', 'INFO', $unit('incus.service')],
            ['Daemon started', 'INFO', $unit('incus.service')],
            ['EXT4-fs error', 'WARN', $unit('kernel')],
            ['audit: apparmor="DENIED" profile="incus-yak-tpl-r7-v3_</var/lib/incus>" comm="yak-tpl-"', 'WARN', $unit('kernel')],
            ['kill failed', 'WARN', $unit('yak-broker.service')],
            ['nested', 'INFO', $unit('yak-broker.service')],
            ['read /var/lib/incus/networks/yak-sandbox/dnsmasq.hosts failed', 'WARN', $unit('incus.service')],
            ['start refused: credential_exposure', 'WARN', $unit('yak-broker.service')],
            ['start runner failed: exit status 1', 'ERROR', $unit('yak-broker.service')],
            ['yak-broker.service: Failed with result exit-code.', 'INFO', $unit('yak-broker.service')],
            ['zz kernel read', 'WARN', $unit('kernel')],
            ['zz units read', 'INFO', $unit('incus.service')],
        ]);
})->skip($withoutCollector);

/** The charts of a runner ask for the labels that the main server's own metrics have. */
it('sends memory and CPU use with the labels of the main server', function () use ($render) {
    $dir = storage_path('framework/testing/otelcol-metrics-' . uniqid());
    File::ensureDirectoryExists($dir);

    $config = Yaml::parse($render('runner-1')['config.yaml']);
    $config['receivers'] = ['host_metrics' => ['collection_interval' => '1s'] + $config['receivers']['host_metrics']];
    $config['exporters'] = ['file' => ['path' => '/dev/stdout']];
    unset($config['extensions'], $config['service']['extensions'], $config['service']['pipelines']['logs']);
    $config['service']['pipelines']['metrics']['exporters'] = ['file'];
    File::put("{$dir}/config.yaml", Yaml::dump($config, 10, 2));

    try {
        $sent = runnerCollectorOutput("{$dir}/config.yaml", ['system.memory.usage', 'system.memory.utilization', 'system.cpu.utilization']);
    } finally {
        File::deleteDirectory($dir);
    }

    $labels = collect(explode("\n", trim($sent)))->filter()
        ->flatMap(fn (string $batch): array => data_get(json_decode($batch, true), 'resourceMetrics.*.scopeMetrics.*.metrics.*'))
        ->groupBy('name')
        ->map(fn ($metrics) => $metrics->flatMap(fn (array $metric): array => data_get($metric, '*.dataPoints.*.attributes.*'))
            ->map(fn (array $attribute): string => $attribute['key'] . '=' . ($attribute['value']['stringValue'] ?? ''))->unique()->values()->all());

    expect($labels->keys()->all())->toContain('system.memory.usage', 'system.memory.utilization', 'system.cpu.utilization')
        ->and($labels['system.memory.usage'])->toContain('system.memory.state=used', 'system.memory.state=buffers')
        ->and($labels['system.memory.utilization'])->toContain('system.memory.state=used')
        ->and($labels['system.cpu.utilization'])->toContain('system.cpu.state=idle')
        ->and($labels->flatten()->filter(fn (string $label): bool => str_starts_with($label, 'state='))->all())->toBe([]);
})->skip($withoutCollector);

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
