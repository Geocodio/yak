<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\AnsibleRender;

it('lists the sandbox network of each runner for the wake proxy, and changes nothing without one', function (array $runners, string $bridges) {
    $role = fn (string $path): string => base_path("ansible/roles/yak-ssh/{$path}");
    $dir = storage_path('framework/testing/ssh-role-' . uniqid());
    File::ensureDirectoryExists($dir);

    $local = ['ansible_connection' => 'local', 'ansible_python_interpreter' => trim(Process::run('command -v python3')->output()), 'ansible_remote_tmp' => "{$dir}/tmp"];
    $inventory = ['all' => ['vars' => $local, 'hosts' => ['yak' => (object) []]]];
    if ($runners !== []) {
        $inventory['yak_runners'] = ['hosts' => array_fill_keys(array_keys($runners), (object) [])];
    }
    $play = [
        'hosts' => 'yak', 'gather_facts' => false,
        'vars_files' => [base_path('ansible/group_vars/yak.yml'), $role('defaults/main.yml')],
        'vars' => ['yak_domain' => 'yak.example.test', 'yak_ssh_env_for' => 'wake'] + ($runners === [] ? [] : ['yak_servers' => $runners]),
        'tasks' => [AnsibleRender::template('env', $role('templates/yak-ssh.env.j2'))],
    ];
    File::put("{$dir}/hosts.yml", Yaml::dump($inventory, 8, 2, Yaml::DUMP_OBJECT_AS_MAP));
    File::put("{$dir}/play.yml", Yaml::dump([$play], 8));
    File::put("{$dir}/ansible.cfg", "[defaults]\ninject_facts_as_vars = False\n");

    try {
        $result = Process::env(['ANSIBLE_CONFIG' => "{$dir}/ansible.cfg", 'ANSIBLE_HOME' => "{$dir}/home"])
            ->run(['ansible-playbook', '-i', "{$dir}/hosts.yml", "{$dir}/play.yml"]);

        expect($result->successful())->toBeTrue($result->output() . $result->errorOutput())
            ->and(AnsibleRender::files($result->output())['env'])->toBe("YAK_SSH_URL=https://yak.example.test\nYAK_SSH_TOKEN_FILE=/etc/yak/ssh-token-wake\nYAK_WAKE_TIMEOUT=90s\nYAK_INCUS_BRIDGE={$bridges}\nYAK_WAKE_MAX_SESSION=12h\n");
    } finally {
        File::deleteDirectory($dir);
    }
})->with([
    'no runner' => [[], '10.100.0.1/24'],
    'two runners' => [
        ['runner-1' => ['subnet' => '10.101.0.0/24'], 'runner-2' => ['subnet' => '10.102.0.128/25']],
        '10.100.0.1/24,10.101.0.1/24,10.102.0.129/25',
    ],
])->skip(fn () => Process::run('command -v ansible-playbook')->failed(), 'ansible-playbook is not installed');
