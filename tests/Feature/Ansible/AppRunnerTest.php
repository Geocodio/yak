<?php

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\AnsibleRender;

$role = fn (string $path): string => base_path("ansible/roles/{$path}");

$withoutAnsible = fn () => Process::run('command -v ansible-playbook')->failed();

/**
 * Runs tasks with real Ansible on this machine, as this user, and hands the result to the caller.
 */
$ansible = function (array $hosts, array $tasks, array $vars, Closure $then, array $defaults = []): void {
    $dir = storage_path('framework/testing/app-runner-' . uniqid());
    File::ensureDirectoryExists("{$dir}/client/servercerts");

    $local = ['ansible_connection' => 'local', 'ansible_python_interpreter' => trim(Process::run('command -v python3')->output()), 'ansible_remote_tmp' => "{$dir}/tmp"];
    $inventory = ['all' => ['vars' => $local, 'hosts' => ['yak' => (object) []]]];
    $inventory['yak_runners'] = ['hosts' => $hosts === [] ? (object) [] : array_fill_keys($hosts, (object) [])];
    $play = [
        'hosts' => 'yak', 'gather_facts' => false,
        'vars_files' => [base_path('ansible/group_vars/yak.yml')],
        'tasks' => $tasks,
    ] + ($defaults === [] ? [] : ['vars' => $defaults]);

    File::put("{$dir}/hosts.yml", Yaml::dump($inventory, 8, 2, Yaml::DUMP_OBJECT_AS_MAP));
    File::put("{$dir}/play.yml", Yaml::dump([$play], 10, 2, Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK));
    File::put("{$dir}/vars.json", json_encode(['yak_incus_client_path' => "{$dir}/client", 'out' => $dir] + $vars));
    File::put("{$dir}/ansible.cfg", "[defaults]\ninject_facts_as_vars = False\n");

    try {
        $then($dir, fn () => Process::env(['ANSIBLE_CONFIG' => "{$dir}/ansible.cfg", 'ANSIBLE_HOME' => "{$dir}/home"])
            ->run(['ansible-playbook', '-i', "{$dir}/hosts.yml", "{$dir}/play.yml", '-e', "@{$dir}/vars.json"]));
    } finally {
        File::deleteDirectory($dir);
    }
};

/** The tasks without what needs root, the main server or the folder of the role. */
$unprivileged = fn (array $tasks): array => collect($tasks)->map(function (array $task): array {
    unset($task['delegate_to'], $task['throttle'], $task['ansible.builtin.file']['owner'], $task['ansible.builtin.file']['group']);
    foreach (['ansible.builtin.copy', 'ansible.builtin.template'] as $module) {
        unset($task[$module]['owner'], $task[$module]['group']);
    }

    return $task;
})->map(fn (array $task) => array_filter($task, fn ($value) => $value !== []))->values()->all();

$certificate = function (): string {
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    openssl_x509_export(openssl_csr_sign(openssl_csr_new(['CN' => 'runner'], $key), null, $key, 1), $pem);

    return $pem;
};

it('tells the app about the runners that have a certificate, and about no others', function (array $runners, array $stored, array $reached) use ($role, $ansible, $unprivileged) {
    $defaults = Yaml::parseFile($role('yak-container/defaults/main.yml'));
    $tasks = $unprivileged(Yaml::parseFile($role('yak-container/tasks/incus-client.yml')));
    foreach ($tasks as &$task) {
        if (isset($task['ansible.builtin.template'])) {
            $task = AnsibleRender::template($task['ansible.builtin.template']['dest'], $role('yak-container/templates/incus-config.yml.j2')) + ['when' => $task['when']];
        }
    }
    unset($task);

    // The env file block and the volumes, as the role's env file and containers read them.
    preg_match('/{% if yak_incus_servers.*?{% endif %}\n/s', File::get($role('yak-container/templates/env.j2')), $block);
    $tasks[] = AnsibleRender::content('rendered', $block[0] . '{% for volume in yak_container_base_volumes %}{{ volume }}' . "\n" . '{% endfor %}');
    $vars = ['yak_servers' => ['runner-1' => ['link' => '10.90.0.2', 'subnet' => '10.101.0.0/24'], 'true' => ['link' => '10.90.0.3', 'subnet' => '10.102.0.0/24']]];
    // Play variables, since extra variables would beat what the tasks set.
    $role = ['yak_container_base_volumes' => ['/data:/data']] + Arr::only($defaults, ['yak_incus_servers', 'yak_container_incus_volumes']);

    $ansible($runners, $tasks, $vars, function (string $dir, Closure $run) use ($stored, $reached) {
        foreach ($stored as $name) {
            File::put("{$dir}/client/servercerts/{$name}.crt", 'certificate');
        }

        $result = $run();
        expect($result->successful())->toBeTrue($result->output() . $result->errorOutput());

        $env = $reached === [] ? '' : "INCUS_CONF={$dir}/client\nYAK_SANDBOX_SERVERS=" . implode(',', $reached)
            . "\nYAK_SANDBOX_NETWORKS=" . implode(',', array_intersect_key(['runner-1' => 'runner-1=10.101.0.0/24', 'true' => 'true=10.102.0.0/24'], array_flip($reached))) . "\n";
        $mount = $reached === [] ? '' : "{$dir}/client:{$dir}/client:ro\n";
        $rendered = AnsibleRender::files($result->output());
        expect($rendered['rendered'])->toBe("{$env}/data:/data\n{$mount}")
            ->and(collect(File::files("{$dir}/client/servercerts"))->map->getFilename()->sort()->values()->all())
            ->toBe(collect(array_intersect($stored, ['runner-1', 'true']))->map(fn ($name) => "{$name}.crt")->sort()->values()->all())
            ->and(array_key_exists("{$dir}/client/config.yml", $rendered))->toBe($reached !== []);

        if ($reached !== []) {
            $config = Yaml::parse($rendered["{$dir}/client/config.yml"]);
            expect($config['default-remote'])->toBe('local')
                ->and($config['remotes']['local']['addr'])->toBe('unix://')
                ->and(array_keys($config['remotes']))->toBe(['local', ...$reached])
                ->and($config['remotes']['runner-1'])->toMatchArray(['addr' => 'https://10.90.0.2:8443', 'auth_type' => 'tls', 'protocol' => 'incus']);
        }

        foreach (array_diff(['runner-1', 'true'], $reached) as $missing) {
            expect($result->output())->toContain("{$missing} is left out of the app");
        }
    }, $role);
})->with([
    // A name that YAML would read as something else stays a name.
    'both, and one that left' => [['runner-1', 'true'], ['runner-1', 'true', 'gone'], ['runner-1', 'true']],
    'one without a certificate' => [['runner-1', 'true'], ['runner-1'], ['runner-1']],
    'none with a certificate' => [['runner-1', 'true'], [], []],
])->skip($withoutAnsible, 'ansible-playbook is not installed');

it('stores only one certificate of what a runner returns', function () use ($role, $ansible, $unprivileged, $certificate) {
    $tasks = collect($unprivileged(Yaml::parseFile($role('incus/tasks/runner.yml'))))->keyBy('name')->only([
        'Check the Incus certificate of the runner',
        'Encode the Incus certificate of the runner again',
        'Store the Incus certificate of the runner on the main server',
    ])->map(fn (array $task): array => isset($task['ansible.builtin.copy'])
        ? AnsibleRender::content($task['ansible.builtin.copy']['dest'], $task['ansible.builtin.copy']['content'])
        : $task)->values()->all();
    $pem = $certificate();
    // A certificate that OpenSSL reads and that is too large only for its many names.
    $names = implode(',', array_map(fn (int $number): string => "DNS:host-{$number}.example", range(1, 500)));
    $oversized = Process::run(['openssl', 'req', '-x509', '-newkey', 'ec', '-pkeyopt', 'ec_paramgen_curve:prime256v1', '-nodes', '-days', '1', '-subj', '/CN=runner', '-addext', "subjectAltName={$names}", '-keyout', '/dev/null'])->output();
    expect($oversized)->toStartWith('-----BEGIN CERTIFICATE-----');

    // One host of one run for each answer of a runner: a refused answer stops only its own host.
    $answers = [
        'good' => $pem,
        'two-certificates' => $pem . $pem,
        'key-behind-it' => "{$pem}-----BEGIN PRIVATE KEY-----\nAAAA\n-----END PRIVATE KEY-----\n",
        'text-before-it' => "remotes:\n{$pem}",
        'no-certificate-inside' => "-----BEGIN CERTIFICATE-----\nAAAA\n-----END CERTIFICATE-----\n",
        'too-large' => $oversized,
    ];
    $hosts = array_map(fn (string $answer): array => ['incus_server_certificate' => ['content' => base64_encode($answer)]], $answers);

    $ansible([], $tasks, [], function (string $dir, Closure $run) use ($pem, $hosts) {
        $inventory = Yaml::parseFile("{$dir}/hosts.yml");
        $inventory['all']['hosts'] = $hosts;
        File::put("{$dir}/hosts.yml", Yaml::dump($inventory, 8));
        File::put("{$dir}/play.yml", str_replace('hosts: yak', 'hosts: all', File::get("{$dir}/play.yml")));

        $result = $run();

        expect($result->successful())->toBeFalse($result->output())
            ->and(AnsibleRender::files($result->output()))->toBe(["{$dir}/client/servercerts/good.crt" => $pem]);
        foreach (array_keys($hosts) as $host) {
            expect($result->output())->toMatch('/^' . $host . ' +:.* failed=' . ($host === 'good' ? 0 : 1) . ' /m');
        }
    });
})->skip($withoutAnsible, 'ansible-playbook is not installed');

it('leaves a deploy without runners as it was', function () use ($role, $ansible) {
    $tasks = collect(Yaml::parseFile($role('yak-container/tasks/main.yml')))->flatMap(fn (array $task): array => [$task, ...($task['block'] ?? [])]);
    $import = $tasks->first(fn (array $task) => ($task['ansible.builtin.import_tasks'] ?? null) === 'incus-client.yml');
    $import['ansible.builtin.import_tasks'] = $role('yak-container/tasks/incus-client.yml');
    $volumes = $tasks->firstWhere('name', 'Run Yak container')['community.docker.docker_container']['volumes'];

    // The env file of today is the template without the block for the runners.
    $template = File::get($role('yak-container/templates/env.j2'));
    $today = preg_replace('/{% if yak_incus_servers.*?{% endif %}\n/s', '', $template, -1, $blocks);
    expect($blocks)->toBe(1);

    $stubs = array_fill_keys([
        'yak_app_key', 'yak_domain', 'mariadb_password', 'redis_password', 'yak_session_store_key', 'yak_broker_uid', 'yak_broker_gid',
        'reverb_app_id', 'reverb_app_key', 'reverb_app_secret', 'anthropic_api_key', 'google_oauth_client_id',
        'google_oauth_client_secret', 'google_oauth_allowed_domains', 'telemetryd_ingest_token', 'telemetryd_query_token',
    ], 'stub');

    $ansible([], [
        $import,
        AnsibleRender::template('env', $role('yak-container/templates/env.j2')),
        AnsibleRender::content('today', "{{ lookup('ansible.builtin.template', out ~ '/today.j2') }}"),
        AnsibleRender::content('volumes', '{{ (' . trim($volumes, '{} ') . ') | to_json }}'),
    ], $stubs, function (string $dir, Closure $run) use ($today) {
        File::put("{$dir}/today.j2", $today);
        // A certificate that an earlier runner left behind changes nothing either.
        File::put("{$dir}/client/servercerts/runner-1.crt", 'certificate');

        $result = $run();
        $rendered = AnsibleRender::files($result->output());
        expect($result->successful())->toBeTrue($result->output() . $result->errorOutput())
            ->and($rendered['env'])->toBe($rendered['today'])->not->toContain('INCUS_CONF')->not->toContain('YAK_SANDBOX_SERVERS')->not->toContain('YAK_SANDBOX_NETWORKS')
            ->and(File::exists("{$dir}/client/config.yml"))->toBeFalse()
            ->and(json_decode($rendered['volumes'], true))->toBe([
                '/home/yak/data:/data',
                '/home/yak/.claude:/home/yak/.claude',
                '/home/yak/logs:/app/storage/logs',
                '/etc/yak/github-app.pem:/etc/yak/github-app.pem:ro',
                '/var/lib/yak/credentials:/var/lib/yak/credentials',
                '/home/yak/mcp-config.json:/home/yak/mcp-config.json:ro',
                '/home/yak/.docker:/home/yak/.docker:ro',
                '/var/lib/incus:/var/lib/incus:rslave',
            ]);
    }, Arr::only(Yaml::parseFile($role('yak-container/defaults/main.yml')), [
        'yak_incus_servers', 'yak_container_incus_volumes', 'yak_container_base_volumes', 'yak_container_apns_volumes',
    ]));
})->skip($withoutAnsible, 'ansible-playbook is not installed');

it('checks from the app container that each runner answers, after the main play', function () use ($role) {
    $play = collect(Yaml::parseFile(base_path('ansible/playbook.yml')))->firstWhere('name', 'Check the brokers of the runners');
    [$list, $check] = Yaml::parseFile($role('yak-container/tasks/runner-check.yml'));

    expect(collect($play['tasks'])->last()['ansible.builtin.import_role'])->toBe(['name' => 'yak-container', 'tasks_from' => 'runner-check'])
        ->and($list['ansible.builtin.command']['argv'])->toBe(['timeout', '30', 'docker', 'exec', '-u', 'www-data', '{{ yak_container_name }}', 'timeout', '20', 'incus', 'list', '{{ inventory_hostname }}:', '--format', 'csv', '-c', 'n'])
        ->and($list['delegate_to'])->toBe('{{ yak_link_main }}')
        ->and($check['ansible.builtin.assert']['that'])->toBe('yak_app_runner_list.rc == 0');
});

it('keeps the client config when the last runner leaves, since running containers still mount the folder', function () use ($role) {
    $tasks = collect(Yaml::parseFile($role('yak-link/tasks/remove.yml')))->keyBy('name');

    expect($tasks['Remove the key and certificates of the Incus client']['loop'])->toContain('client.key', 'client.crt', 'servercerts')->not->toContain('config.yml')
        ->and($tasks['Remove the files of the link']['loop'])->not->toContain('{{ yak_incus_client_path }}');
});
