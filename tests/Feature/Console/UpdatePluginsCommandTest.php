<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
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

it('posts the plugins whose version changed to the Slack alert channel', function () {
    config([
        'yak.channels.slack.bot_token' => 'xoxb-test',
        'yak.channels.slack.signing_secret' => 'secret',
        'yak.channels.slack.alert_channel' => 'C0ALERTS',
    ]);
    Http::fake(['slack.com/*' => Http::response(['ok' => true])]);
    Process::fake([
        '*geocodio@geocodio-skills*' => Process::result(output: 'Plugin "geocodio" updated (2.1.0)', exitCode: 0),
        '*superpowers@claude-plugins-official*' => Process::result(output: 'superpowers is already at the latest version (5.0.0)', exitCode: 0),
        '*' => Process::result(output: 'ok', exitCode: 0),
    ]);

    $this->artisan('yak:update-plugins')->assertSuccessful();

    Http::assertSentCount(1);
    Http::assertSent(fn ($request) => $request['channel'] === 'C0ALERTS'
        && str_contains($request['text'], 'geocodio@geocodio-skills (2.1.0)')
        && ! str_contains($request['text'], 'superpowers'));
});

it('posts nothing when no plugin changed', function () {
    config([
        'yak.channels.slack.bot_token' => 'xoxb-test',
        'yak.channels.slack.signing_secret' => 'secret',
        'yak.channels.slack.alert_channel' => 'C0ALERTS',
    ]);
    Http::fake();
    Process::fake([
        '*plugins update*' => Process::result(output: 'already at the latest version (1.0.0)', exitCode: 0),
        '*' => Process::result(output: 'ok', exitCode: 0),
    ]);

    $this->artisan('yak:update-plugins')->assertSuccessful();

    Http::assertNothingSent();
});
