<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Yaml\Yaml;

$role = fn (string $path): string => base_path("ansible/roles/incus/{$path}");

$withoutAnsible = fn () => Process::run('command -v ansible-playbook')->failed();

const OLD_KERNEL = '6.1.0+old-amd64';
const NEW_KERNEL = '6.1.0+new-amd64';

/**
 * Runs the kernel tasks of the role for a made-up server. The commands that ask about the server are fakes,
 * and the modules that would change it only write down what they were asked for.
 *
 * @param  array<string, mixed>  $server  what differs from a new runner whose kernel has no headers any more
 * @return array{ok: bool, output: string, calls: list<string>}
 */
$runKernelTasks = function (array $server = []) use ($role): array {
    $server += [
        'runner' => true,
        'candidates' => ['zfs-dkms', 'linux-headers-' . NEW_KERNEL],
        'dpkg' => "incus not-installed\nzfsutils-linux not-installed\n",
        'pools' => '',
        'zpool_exit' => 0,
        'booted' => NEW_KERNEL,
        'reboot_exit' => 0,
        'check' => false,
    ];

    $dir = storage_path('framework/testing/incus-kernel-' . uniqid());
    File::ensureDirectoryExists("{$dir}/bin");
    File::put("{$dir}/kernel", OLD_KERNEL);
    File::put("{$dir}/candidates", implode("\n", $server['candidates']) . "\n");
    File::put("{$dir}/dpkg", $server['dpkg']);
    File::put("{$dir}/calls", '');

    $fakes = [
        'apt-cache' => "echo \"\$2:\"; if grep -qxF \"\$2\" {$dir}/candidates; then echo '  Candidate: 1.0'; else echo '  Candidate: (none)'; fi",
        'dpkg-query' => "cat {$dir}/dpkg",
        'zpool' => 'printf %s ' . escapeshellarg($server['pools']) . "; exit {$server['zpool_exit']}",
        'systemctl' => "echo \"systemctl \$*\" >> {$dir}/calls",
    ];
    foreach ($fakes as $name => $script) {
        File::put("{$dir}/bin/{$name}", "#!/bin/sh\n{$script}\n");
        chmod("{$dir}/bin/{$name}", 0755);
    }

    // Only gathered facts are in ansible_facts, so the stand-in of `setup` sets another name.
    $stub = function (array $tasks) use (&$stub, $dir, $server): array {
        return array_map(function (array $task) use (&$stub, $dir, $server): array {
            foreach (['block', 'rescue'] as $part) {
                if (isset($task[$part])) {
                    $task[$part] = $stub($task[$part]);
                }
            }
            if (array_key_exists('ansible.builtin.setup', $task)) {
                unset($task['ansible.builtin.setup']);
                $task['ansible.builtin.set_fact'] = ['reported' => ['kernel' => "{{ lookup('ansible.builtin.file', '{$dir}/kernel') }}"]];
            }
            if ($apt = $task['ansible.builtin.apt'] ?? null) {
                unset($task['ansible.builtin.apt']);
                $what = isset($apt['name']) ? ($apt['state'] ?? 'present') . ' ' . implode(' ', (array) $apt['name']) : 'update';
                $task['ansible.builtin.shell'] = "echo 'apt {$what}' >> {$dir}/calls";
            }
            if (isset($task['ansible.builtin.reboot'])) {
                unset($task['ansible.builtin.reboot']);
                $task['ansible.builtin.shell'] = "echo reboot >> {$dir}/calls; printf %s '{$server['booted']}' > {$dir}/kernel; exit {$server['reboot_exit']}";
            }

            return $task;
        }, $tasks);
    };
    $tasks = json_decode(str_replace('ansible_facts', 'reported', json_encode(Yaml::parseFile($role('tasks/kernel.yml')), JSON_UNESCAPED_SLASHES)), true);

    File::put("{$dir}/play.yml", Yaml::dump([[
        'hosts' => 'server',
        'gather_facts' => false,
        'vars' => ['yak_runner_names' => $server['runner'] ? ['server'] : []],
        'tasks' => $stub($tasks),
    ]], 10, 2, Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK));
    File::put("{$dir}/hosts.yml", Yaml::dump(['all' => ['hosts' => ['server' => [
        'ansible_connection' => 'local',
        'ansible_python_interpreter' => trim(Process::run('command -v python3')->output()),
        'ansible_remote_tmp' => "{$dir}/tmp",
    ]]]], 8));
    File::put("{$dir}/ansible.cfg", "[defaults]\ninject_facts_as_vars = False\n");

    try {
        $result = Process::env(['ANSIBLE_CONFIG' => "{$dir}/ansible.cfg", 'ANSIBLE_HOME' => "{$dir}/home", 'PATH' => "{$dir}/bin:" . getenv('PATH')])
            ->run(['ansible-playbook', '-i', "{$dir}/hosts.yml", "{$dir}/play.yml", ...($server['check'] ? ['--check'] : [])]);

        return [
            'ok' => $result->successful(),
            'output' => $result->output() . $result->errorOutput(),
            'calls' => file("{$dir}/calls", FILE_IGNORE_NEW_LINES),
        ];
    } finally {
        File::deleteDirectory($dir);
    }
};

$upgrade = 'apt latest linux-image-amd64 linux-headers-amd64';

it('changes nothing when the headers of the running kernel are installed or apt still has them', function (bool $runner) use ($runKernelTasks) {
    // For an installed package apt names a candidate, also after its lists dropped it.
    $run = $runKernelTasks(['runner' => $runner, 'candidates' => ['zfs-dkms', 'linux-headers-' . OLD_KERNEL], 'dpkg' => "incus installed\n"]);

    expect($run['ok'])->toBeTrue($run['output'])
        ->and($run['calls'])->toBe(['apt update']);
})->with(['main server' => [false], 'runner' => [true]])->skip($withoutAnsible, 'ansible-playbook is not installed');

it('upgrades and reboots a new runner that cannot get the headers of its kernel', function () use ($runKernelTasks, $upgrade) {
    $run = $runKernelTasks();

    expect($run['ok'])->toBeTrue($run['output'])
        ->and($run['calls'])->toBe(['apt update', $upgrade, 'reboot', 'systemctl is-system-running --wait']);
})->skip($withoutAnsible, 'ansible-playbook is not installed');

it('stops without a reboot on a server that is in use or cannot be checked', function (array $server, string $advice) use ($runKernelTasks) {
    $run = $runKernelTasks($server);

    expect($run['ok'])->toBeFalse($run['output'])
        ->and($run['calls'])->toBe(['apt update'])
        ->and($run['output'])->toContain('linux-image-amd64 linux-headers-amd64')->toContain($advice);
})->with([
    'main server' => [['runner' => false], 'then reboot'],
    'runner with Incus' => [['dpkg' => "incus installed\n"], 'Drain it'],
    'runner with removed Incus that left its data' => [['dpkg' => "incus config-files\n"], 'Drain it'],
    'runner with the pool' => [['pools' => "incus-pool\n"], 'Drain it'],
    'runner whose ZFS does not answer' => [['zpool_exit' => 1], 'Drain it'],
])->skip($withoutAnsible, 'ansible-playbook is not installed');

it('fails the runner when it does not come back or its new kernel has no headers either', function (array $server, string $message) use ($runKernelTasks, $upgrade) {
    $run = $runKernelTasks($server);

    expect($run['ok'])->toBeFalse($run['output'])
        ->and(array_slice($run['calls'], 0, 3))->toBe(['apt update', $upgrade, 'reboot'])
        ->and(array_count_values($run['calls'])['reboot'])->toBe(1)
        ->and($run['output'])->toContain($message);
})->with([
    'does not come back' => [['reboot_exit' => 1], 'did not come back'],
    'still the old kernel' => [['booted' => OLD_KERNEL], 'still runs ' . OLD_KERNEL],
])->skip($withoutAnsible, 'ansible-playbook is not installed');

it('names the contrib section when apt has no ZFS module, before it changes anything', function () use ($runKernelTasks) {
    $run = $runKernelTasks(['candidates' => []]);

    expect($run['ok'])->toBeFalse($run['output'])
        ->and($run['calls'])->toBe(['apt update'])
        ->and($run['output'])->toContain('contrib');
})->skip($withoutAnsible, 'ansible-playbook is not installed');

it('ends a check run of a new runner after the reboot that it would do', function () use ($runKernelTasks) {
    $run = $runKernelTasks(['check' => true]);

    // A check run skips the shell stand-ins of what would change the server.
    expect($run['ok'])->toBeTrue($run['output'])
        ->and($run['calls'])->toBe(['apt update'])
        ->and($run['output'])->toContain('would be rebooted');
})->skip($withoutAnsible, 'ansible-playbook is not installed');

it('runs the kernel tasks first and keeps the headers of later kernels installed', function () use ($role) {
    $tasks = Yaml::parseFile($role('tasks/main.yml'));

    // A static import, so the tags of the role reach the tasks.
    expect($tasks[0]['ansible.builtin.import_tasks'])->toBe('kernel.yml')
        ->and($tasks[1]['ansible.builtin.apt']['name'])->toContain('linux-headers-amd64', "linux-headers-{{ ansible_facts['kernel'] }}", 'zfs-dkms')
        ->and($tasks[1]['ansible.builtin.apt']['state'])->toBe('present');
});
