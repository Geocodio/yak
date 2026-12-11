<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

beforeEach(function () {
    $this->pluginsDir = sys_get_temp_dir() . '/yak-update-plugins-' . uniqid();
    File::makeDirectory($this->pluginsDir, recursive: true);
    config()->set('yak.plugins_dir', $this->pluginsDir);
    config()->set('yak.channels.github.installation_id', 0);

    $install = ['scope' => 'user', 'installPath' => '/x', 'version' => '1', 'installedAt' => '2026-12-01T00:00:00Z'];
    File::put($this->pluginsDir . '/installed_plugins.json', json_encode([
        'version' => 2,
        'plugins' => [
            'geocodio@geocodio-skills' => [$install],
            'superpowers@claude-plugins-official' => [$install],
        ],
    ]));
});

afterEach(function () {
    File::deleteDirectory($this->pluginsDir);
});

it('refreshes the marketplaces and updates every installed plugin', function () {
    Process::fake(['*' => Process::result(output: 'ok', exitCode: 0)]);

    $this->artisan('yak:update-plugins')->assertSuccessful();

    Process::assertRan(fn ($process) => str_contains($process->command, 'plugins marketplace update'));
    Process::assertRan(fn ($process) => str_contains($process->command, "plugins update 'geocodio@geocodio-skills' --yes"));
    Process::assertRan(fn ($process) => str_contains($process->command, "plugins update 'superpowers@claude-plugins-official' --yes"));
});

it('keeps updating the other plugins when one fails, and reports failure', function () {
    Process::fake([
        '*geocodio@geocodio-skills*' => Process::result(errorOutput: 'clone failed', exitCode: 1),
        '*' => Process::result(output: 'ok', exitCode: 0),
    ]);

    $this->artisan('yak:update-plugins')->assertFailed();

    Process::assertRan(fn ($process) => str_contains($process->command, "plugins update 'superpowers@claude-plugins-official' --yes"));
});
