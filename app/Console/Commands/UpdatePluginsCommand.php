<?php

namespace App\Console\Commands;

use App\DataTransferObjects\InstalledPlugin;
use App\Exceptions\ClaudeCliException;
use App\Services\SkillManager;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class UpdatePluginsCommand extends Command
{
    protected $signature = 'yak:update-plugins';

    protected $description = 'Refresh every plugin marketplace, then update every installed plugin';

    /**
     * One plugin that fails to update does not stop the others; the command
     * reports failure when any step failed so the scheduler log shows it.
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

        $pluginKeys = $skills->listInstalled()
            ->map(fn (InstalledPlugin $plugin) => $plugin->marketplace === '' ? $plugin->name : "{$plugin->name}@{$plugin->marketplace}")
            ->unique()
            ->values();

        foreach ($pluginKeys as $pluginKey) {
            try {
                $result = $skills->update($pluginKey);
                $this->line($result->updated ? "Updated {$pluginKey}." : "{$pluginKey} is up to date.");
            } catch (ClaudeCliException $exception) {
                $hasFailures = true;
                $this->reportFailure("Could not update plugin {$pluginKey}.", $exception);
            }
        }

        return $hasFailures ? self::FAILURE : self::SUCCESS;
    }

    private function reportFailure(string $message, ClaudeCliException $exception): void
    {
        $this->warn("{$message} {$exception->getMessage()}");
        Log::warning($message, ['error' => $exception->getMessage()]);
    }
}
