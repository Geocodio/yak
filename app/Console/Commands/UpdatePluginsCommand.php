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
     * change is logged and posted to the Slack alert channel where people can
     * see it. One plugin that fails to update does not stop the others; the
     * command reports failure when any step failed so the scheduler log shows it.
     */
    public function handle(SkillManager $skills): int
    {
        $hasFailures = false;
        $changedPlugins = [];

        try {
            $skills->refreshMarketplaces();
        } catch (ClaudeCliException $exception) {
            $hasFailures = true;
            $this->reportFailure('Could not refresh plugin marketplaces.', $exception);
        }

        $pluginKeys = $skills->listInstalled()
            ->map(fn (InstalledPlugin $plugin) => $plugin->marketplace === '' ? $plugin->name : "{$plugin->name}@{$plugin->marketplace}")
            ->unique()
            ->values();

        foreach ($pluginKeys as $pluginKey) {
            try {
                $result = $skills->update($pluginKey);
                if ($result->updated) {
                    $changedPlugins[] = $result->version !== null ? "{$pluginKey} ({$result->version})" : $pluginKey;
                }

                $this->line($result->updated ? "Updated {$pluginKey}." : "{$pluginKey} is up to date.");
            } catch (ClaudeCliException $exception) {
                $hasFailures = true;
                $this->reportFailure("Could not update plugin {$pluginKey}.", $exception);
            }
        }

        if ($changedPlugins !== []) {
            Log::info('Updated Claude plugins.', ['plugins' => $changedPlugins]);
            $this->announce($changedPlugins);
        }

        return $hasFailures ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @param  list<string>  $changedPlugins
     */
    private function announce(array $changedPlugins): void
    {
        $slack = app(ChannelRegistry::class)->for('slack');
        $channel = config('yak.channels.slack.alert_channel');

        if ($slack === null || ! $slack->enabled() || blank($channel)) {
            return;
        }

        $lines = array_map(fn (string $plugin): string => "• {$plugin}", $changedPlugins);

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
