<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;

/** @param  array<string, array<string, string>>  $plugins  plugin key => fields of its installation */
function installPlugins(array $plugins): void
{
    File::put(config('yak.plugins_dir') . '/installed_plugins.json', json_encode([
        'version' => 2,
        'plugins' => array_map(fn (array $fields): array => [['scope' => 'user', 'installPath' => '/x', 'installedAt' => '2026-02-01T00:00:00Z', ...$fields]], $plugins),
    ]));
}

/** The update of the first plugin leaves these plugins installed. */
function pluginUpdateInstalls(array $after): void
{
    Process::fake([
        '*plugins update*acme@acme-skills*' => function () use ($after) {
            installPlugins($after);

            return Process::result(output: 'already at the latest version');
        },
        '*' => Process::result(output: 'Plugin updated (9.9.9)'),
    ]);
}

beforeEach(function () {
    config()->set('yak.plugins_dir', sys_get_temp_dir() . '/yak-update-plugins-' . uniqid());
    File::makeDirectory(config('yak.plugins_dir'), recursive: true);
    config()->set('yak.channels.github.installation_id', 0);
    config([
        'yak.channels.slack.bot_token' => 'xoxb-test',
        'yak.channels.slack.signing_secret' => 'secret',
        'yak.channels.slack.alert_channel' => 'C0ALERTS',
    ]);
    $this->installed = ['acme@acme-skills' => ['version' => '1.0.0'], 'superpowers@claude-plugins-official' => ['version' => '5.0.0']];
    installPlugins($this->installed);
});

afterEach(fn () => File::deleteDirectory(config('yak.plugins_dir')));

it('refreshes the marketplaces, updates every plugin and posts nothing when none changed', function () {
    Process::fake(['*' => Process::result(output: 'Plugin updated (9.9.9)')]);

    $this->artisan('yak:update-plugins')->assertSuccessful();

    Process::assertRan(fn ($process): bool => str_contains($process->command, 'plugins marketplace update'));
    Process::assertRan(fn ($process): bool => str_contains($process->command, "plugins update 'acme@acme-skills' --yes"));
    Process::assertRan(fn ($process): bool => str_contains($process->command, "plugins update 'superpowers@claude-plugins-official' --yes"));
    Http::assertNothingSent();
});

it('updates the other plugins when one step fails, and reports failure', function (string $failing) {
    Process::fake([
        $failing => Process::result(errorOutput: 'clone failed', exitCode: 1),
        '*' => Process::result(output: 'ok'),
    ]);

    $this->artisan('yak:update-plugins')->expectsOutputToContain('clone failed')->assertFailed();

    Process::assertRan(fn ($process): bool => str_contains($process->command, "plugins update 'superpowers@claude-plugins-official' --yes"));
})->with(['*acme@acme-skills*', '*marketplace update*']);

it('posts the plugins that changed to the alert channel', function (array $before, array $after, string $line) {
    installPlugins($before);
    pluginUpdateInstalls($after);
    Http::fake(['slack.com/api/chat.postMessage' => Http::response(['ok' => true])]);

    $this->artisan('yak:update-plugins')->expectsOutput("Updated {$line}.")->assertSuccessful();

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request['channel'] === 'C0ALERTS'
        && $request->hasHeader('Authorization', 'Bearer xoxb-test')
        && $request['text'] === ":package: *Yak updated Claude plugins*\n• " . str_replace(['<', '>'], ['&lt;', '&gt;'], $line));
})->with([
    'a new version' => [['acme@acme-skills' => ['version' => '1.0.0']], ['acme@acme-skills' => ['version' => '2.1.0']], 'acme@acme-skills 1.0.0 → 2.1.0'],
    'Slack markup, escaped' => [['acme@acme-skills' => ['version' => '1.0.0']], ['acme@acme-skills' => ['version' => '<!channel>']], 'acme@acme-skills 1.0.0 → <!channel>'],
    'new content under the same version' => [
        ['acme@acme-skills' => ['version' => '1.0.0', 'lastUpdated' => '2026-02-01T00:00:00Z']],
        ['acme@acme-skills' => ['version' => '1.0.0', 'lastUpdated' => '2026-03-01T00:00:00Z']],
        'acme@acme-skills 1.0.0 2026-02-01T00:00:00+00:00 → 1.0.0 2026-03-01T00:00:00+00:00',
    ],
    'a new commit, whatever its version' => [
        ['acme@acme-skills' => ['version' => '1.0.0', 'gitCommitSha' => 'aaa']],
        ['acme@acme-skills' => ['version' => '1.0.0', 'gitCommitSha' => 'bbb']],
        'acme@acme-skills aaa → bbb',
    ],
    'a plugin without a marketplace that appeared' => [
        ['acme@acme-skills' => ['version' => '1.0.0']],
        ['acme@acme-skills' => ['version' => '1.0.0'], 'loose' => ['version' => '3']],
        'loose new → 3',
    ],
]);
