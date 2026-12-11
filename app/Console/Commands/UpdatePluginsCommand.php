<?php

namespace App\Console\Commands;

use App\Channels\ChannelRegistry;
use App\DataTransferObjects\InstalledPlugin;
use App\Exceptions\ClaudeCliException;
use App\Services\SkillManager;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class UpdatePluginsCommand extends Command
{
    protected $signature = 'yak:update-plugins';

    protected $description = 'Refresh every plugin marketplace, then update every installed plugin';

    /**
     * Plugin code changes here without anyone reviewing it, so every version
     * change (read from installed_plugins.json before and after) is logged and posted to the Slack alert channel where people can
     * see it. One plugin that fails to update does not stop the others; the
     * command reports failure when any step failed so the scheduler log shows it.
     */
    public function handle(SkillManager $skills): int
    {
        $hasFailures = false;

        try {
            $skills->refreshMarketplaces();
        } catch (ClaudeCliException $exception) {
            $hasFailures = true;
            $this->reportFailure('Could not refresh plugin marketplaces.', $exception);
        }

        $versionsBefore = $this->installedVersions($skills);

        foreach (array_keys($versionsBefore) as $pluginKey) {
            try {
                $skills->update($pluginKey);
            } catch (ClaudeCliException $exception) {
                $hasFailures = true;
                $this->reportFailure("Could not update plugin {$pluginKey}.", $exception);
            }
        }

        $changedPlugins = [];

        foreach ($this->installedVersions($skills) as $pluginKey => $version) {
            if (($versionsBefore[$pluginKey] ?? null) !== $version) {
                $changedPlugins[] = "{$pluginKey} " . ($versionsBefore[$pluginKey] ?? 'new') . " → {$version}";
            }
        }

        foreach ($changedPlugins as $change) {
            $this->line("Updated {$change}.");
        }

        if ($changedPlugins !== []) {
            Log::info('Updated Claude plugins.', ['plugins' => $changedPlugins]);
            $this->announce($changedPlugins);
        }

        return $hasFailures ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Read from installed_plugins.json rather than the CLI's output, so what
     * counts as a change does not depend on text a plugin can influence. A git
     * commit SHA changes whenever the content does; a plugin without one also
     * compares the time the CLI last rewrote it, because its version string is
     * set by the publisher and can stay the same across a content change.
     *
     * @return array<string, string>
     */
    private function installedVersions(SkillManager $skills): array
    {
        return $skills->listInstalled()
            ->mapWithKeys(fn (InstalledPlugin $plugin) => [
                ($plugin->marketplace === '' ? $plugin->name : "{$plugin->name}@{$plugin->marketplace}") => $plugin->gitCommitSha ?? trim("{$plugin->version} {$plugin->lastUpdated?->toIso8601String()}"),
            ])
            ->all();
    }

    /**
     * Plugin names and versions come from third-party marketplaces, so they
     * are escaped before they reach Slack's mrkdwn.
     *
     * @param  list<string>  $changedPlugins
     */
    private function announce(array $changedPlugins): void
    {
        $slack = app(ChannelRegistry::class)->for('slack');
        $channel = config('yak.channels.slack.alert_channel');

        if ($slack === null || ! $slack->enabled() || blank($channel)) {
            return;
        }

        $lines = array_map(fn (string $plugin): string => '• ' . str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $plugin), $changedPlugins);

        $response = Http::withToken((string) ($slack->config()['bot_token'] ?? ''))
            ->post('https://slack.com/api/chat.postMessage', [
                'channel' => $channel,
                'text' => ":package: *Yak updated Claude plugins*\n" . implode("\n", $lines),
            ]);

        if (! $response->successful() || $response->json('ok') !== true) {
            Log::warning('Plugin update Slack notification failed', ['error' => $response->json('error') ?? "HTTP {$response->status()}"]);
        }
    }

    private function reportFailure(string $message, ClaudeCliException $exception): void
    {
        $this->warn("{$message} {$exception->getMessage()}");
        Log::warning($message, ['error' => $exception->getMessage()]);
    }
}
