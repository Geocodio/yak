<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;

/**
 * @param  array<string, string>  $versions  plugin key => version
 */
function writeInstalledPlugins(string $pluginsDir, array $versions): void
{
    File::put($pluginsDir . '/installed_plugins.json', json_encode([
        'version' => 2,
        'plugins' => collect($versions)->map(fn (string $version) => [[
            'scope' => 'user',
            'installPath' => '/x',
            'version' => $version,
            'installedAt' => '2026-12-01T00:00:00Z',
        ]])->all(),
    ]));
}

beforeEach(function () {
    $this->pluginsDir = sys_get_temp_dir() . '/yak-update-plugins-' . uniqid();
    File::makeDirectory($this->pluginsDir, recursive: true);
    config()->set('yak.plugins_dir', $this->pluginsDir);
    config()->set('yak.channels.github.installation_id', 0);
    config([
        'yak.channels.slack.bot_token' => 'xoxb-test',
        'yak.channels.slack.signing_secret' => 'secret',
        'yak.channels.slack.alert_channel' => 'C0ALERTS',
    ]);

    writeInstalledPlugins($this->pluginsDir, [
        'geocodio@geocodio-skills' => '1.0.0',
        'superpowers@claude-plugins-official' => '5.0.0',
    ]);
});

afterEach(function () {
    File::deleteDirectory($this->pluginsDir);
});

it('refreshes the marketplaces and updates every installed plugin', function () {
    Http::fake();
    Process::fake(['*' => Process::result(output: 'ok', exitCode: 0)]);

    $this->artisan('yak:update-plugins')->assertSuccessful();

    Process::assertRan(fn ($process) => str_contains($process->command, 'plugins marketplace update'));
    Process::assertRan(fn ($process) => str_contains($process->command, "plugins update 'geocodio@geocodio-skills' --yes"));
    Process::assertRan(fn ($process) => str_contains($process->command, "plugins update 'superpowers@claude-plugins-official' --yes"));
});

it('keeps updating the other plugins when one fails, and reports failure', function () {
    Http::fake();
    Process::fake([
        '*geocodio@geocodio-skills*' => Process::result(errorOutput: 'clone failed', exitCode: 1),
        '*' => Process::result(output: 'ok', exitCode: 0),
    ]);

    $this->artisan('yak:update-plugins')->assertFailed();

    Process::assertRan(fn ($process) => str_contains($process->command, "plugins update 'superpowers@claude-plugins-official' --yes"));
});

it('posts the plugins whose installed version changed to the Slack alert channel', function () {
    Http::fake(['slack.com/*' => Http::response(['ok' => true])]);
    Process::fake([
        '*geocodio@geocodio-skills*' => function () {
            writeInstalledPlugins($this->pluginsDir, [
                'geocodio@geocodio-skills' => '2.1.0',
                'superpowers@claude-plugins-official' => '5.0.0',
            ]);

            return Process::result(output: 'already at the latest version', exitCode: 0);
        },
        '*' => Process::result(output: 'Plugin updated (9.9.9)', exitCode: 0),
    ]);

    $this->artisan('yak:update-plugins')->assertSuccessful();

    Http::assertSentCount(1);
    Http::assertSent(fn ($request) => $request['channel'] === 'C0ALERTS'
        && str_contains($request['text'], 'geocodio@geocodio-skills 1.0.0 → 2.1.0')
        && ! str_contains($request['text'], 'superpowers'));
});

it('escapes Slack markup in plugin names and versions', function () {
    Http::fake(['slack.com/*' => Http::response(['ok' => true])]);
    Process::fake([
        '*geocodio@geocodio-skills*' => function () {
            writeInstalledPlugins($this->pluginsDir, [
                'geocodio@geocodio-skills' => '<!channel>',
                'superpowers@claude-plugins-official' => '5.0.0',
            ]);

            return Process::result(exitCode: 0);
        },
        '*' => Process::result(exitCode: 0),
    ]);

    $this->artisan('yak:update-plugins')->assertSuccessful();

    Http::assertSent(fn ($request) => str_contains($request['text'], '&lt;!channel&gt;')
        && ! str_contains($request['text'], '<!channel>'));
});

it('posts nothing when no installed version changed', function () {
    Http::fake();
    Process::fake(['*' => Process::result(output: 'Plugin updated (9.9.9)', exitCode: 0)]);

    $this->artisan('yak:update-plugins')->assertSuccessful();

    Http::assertNothingSent();
});

it('reports a plugin without a commit SHA whose content changed under the same version', function () {
    Http::fake(['slack.com/*' => Http::response(['ok' => true])]);
    $writeWithLastUpdated = fn (string $lastUpdated) => File::put($this->pluginsDir . '/installed_plugins.json', json_encode([
        'version' => 2,
        'plugins' => ['geocodio@geocodio-skills' => [[
            'scope' => 'user',
            'installPath' => '/x',
            'version' => '1.0.0',
            'installedAt' => '2026-12-01T00:00:00Z',
            'lastUpdated' => $lastUpdated,
        ]]],
    ]));
    $writeWithLastUpdated('2026-12-01T00:00:00Z');
    Process::fake([
        '*plugins update*' => function () use ($writeWithLastUpdated) {
            $writeWithLastUpdated('2026-12-11T10:00:00Z');

            return Process::result(exitCode: 0);
        },
        '*' => Process::result(exitCode: 0),
    ]);

    $this->artisan('yak:update-plugins')->assertSuccessful();

    Http::assertSent(fn ($request) => str_contains($request['text'], 'geocodio@geocodio-skills'));
});
