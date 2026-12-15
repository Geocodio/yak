<?php

namespace App\Jobs\Settings;

use App\ClaudeCli;
use App\Exceptions\ClaudeCliException;
use App\Exceptions\SkillActionRefused;
use App\Facades\Telemetry;
use App\Jobs\Concerns\ReportsToActionRun;
use App\Models\ActionRun;
use App\Services\LegacyMcpServers;
use App\Services\McpServerReader;
use App\Services\Remote\RemoteRead;
use App\Services\SkillManager;
use App\Services\SkillsCatalog;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;
use Throwable;

/**
 * One change to the skills, marketplaces or legacy MCP servers that runs the `claude` command line tool.
 * A person who removes a skill while it installs cancels the install: the run is ended first, and the job
 * stops at its next check.
 */
class RunSkillActionJob implements ShouldQueue
{
    use Queueable, ReportsToActionRun;

    public const MAX_SUFFIX = 120;

    public int $tries = 1;

    public const TIMEOUT_SECONDS = 300;

    public int $timeout = self::TIMEOUT_SECONDS;

    /**
     * @param  array<string, string|null>  $parameters
     */
    public function __construct(
        public readonly string $action,
        public readonly array $parameters,
        public readonly int $actionRunId,
        public readonly bool $isQuiet = false,
    ) {
        $this->onQueue('default');
    }

    /**
     * The run kind of an action on one named item; the name is cut so the kind fits its column.
     */
    public static function runKind(string $action, ?string $name = null): string
    {
        return $name === null ? "skills.{$action}" : "skills.{$action}:" . Str::limit($name, self::MAX_SUFFIX, '');
    }

    public function handle(SkillManager $skills): void
    {
        $run = $this->run();

        if ($run === null || $run->status !== 'pending') {
            return;
        }

        $run->heartbeat($this->stepLabel());

        try {
            $message = $this->perform($skills);
        } catch (SkillActionRefused|ClaudeCliException $exception) {
            $isRefusal = $exception instanceof SkillActionRefused;
            $isRefusal || report($exception);
            $this->isQuiet ? $this->finish(fn ($run) => $run->succeed()) : $this->finish(fn ($run) => $run->fail($isRefusal ? $exception->getMessage() : 'Claude could not do that. Try again.'));

            return;
        } catch (Throwable $exception) {
            $this->finish(fn ($run) => $run->fail('Yak could not run the command. Try again.'));
            report($exception);

            return;
        }

        $this->refreshCatalog();
        $this->finish(fn ($run) => $run->succeed(['message' => $message]));
    }

    /**
     * Ends the run unless a person already ended it (a cancelled install stays cancelled).
     *
     * @param  \Closure(ActionRun): void  $end
     */
    private function finish(\Closure $end): void
    {
        $run = $this->run();

        if ($run !== null && $run->status === 'pending') {
            $end($run);
        }
    }

    private function stepLabel(): string
    {
        return match ($this->action) {
            'install', 'install-url' => 'Installing…',
            'enable', 'disable' => 'Saving…',
            'uninstall', 'marketplace-remove', 'mcp-remove' => 'Removing…',
            'upgrade' => 'Updating…',
            default => 'Working…',
        };
    }

    private function perform(SkillManager $skills): string
    {
        $name = (string) ($this->parameters['name'] ?? '');

        switch ($this->action) {
            case 'install-url':
                $skills->installFromUrl((string) $this->parameters['url']);
                Telemetry::feature('skill.install', ['via' => 'url'], source: 'dashboard');

                return 'Plugin installed.';
            case 'install':
                $marketplace = $this->parameters['marketplace'] ?? null;
                $skills->install($name, $marketplace !== '' ? $marketplace : null);
                Telemetry::feature('skill.install', ['via' => 'marketplace', 'name' => $name], source: 'dashboard');

                return "Installed {$name}.";
            case 'enable':
                $skills->enable($name);

                return "Enabled {$name}.";
            case 'disable':
                $skills->disable($name);

                return "Disabled {$name}.";
            case 'uninstall':
                $skills->uninstall($name);

                return "Uninstalled {$name}.";
            case 'upgrade':
                $result = $skills->update($name);
                $version = $result->version !== null ? " ({$result->version})" : '';

                return $result->updated ? "Updated {$name}{$version}." : "{$name} is already at the latest version{$version}.";
            case 'marketplace-add':
                $skills->addMarketplace((string) $this->parameters['source']);

                return 'Marketplace added.';
            case 'marketplace-remove':
                $skills->removeMarketplace($name);

                return "Removed marketplace {$name}.";
            case 'marketplace-refresh':
                $skills->refreshMarketplaces();

                return 'Marketplaces refreshed.';
            default:
                return $this->removeMcpServer($name);
        }
    }

    private function removeMcpServer(string $name): string
    {
        $reader = app(McpServerReader::class);
        $cli = app(ClaudeCli::class);
        $server = $reader->all()->first(fn ($candidate) => $candidate->name === $name);

        if ($server === null) {
            throw new SkillActionRefused("{$name} was not found.");
        }

        if ($server->source === 'deploy') {
            throw new SkillActionRefused("{$name} is managed by Ansible.");
        }

        if ($server->source === 'plugin') {
            throw new SkillActionRefused("{$name} comes from the {$server->pluginName} plugin; remove it from Skills.");
        }

        // Best effort: a server may not be logged in, and `mcp remove` below is what matters.
        $cli->exec('mcp logout ' . escapeshellarg($name));
        $result = $cli->exec('mcp remove --scope user ' . escapeshellarg($name), 60);

        if (! $result->successful()) {
            $message = trim($result->errorOutput() ?: $result->output());

            throw new ClaudeCliException("claude mcp remove --scope user {$name} failed: {$message}");
        }

        RemoteRead::forget(LegacyMcpServers::CACHE_KEY);

        return "Removed {$name}.";
    }

    /**
     * What is installed or listed changed, so the page's copy is stored fresh rather than waiting for its
     * next refresh. A failure to read it again leaves the old copy and the normal refresh to catch up.
     */
    private function refreshCatalog(): void
    {
        if (str_starts_with($this->action, 'mcp')) {
            return;
        }

        try {
            SkillsCatalog::refreshStored();
        } catch (Throwable) {
            RemoteRead::forget(SkillsCatalog::CACHE_KEY);
        }
    }
}
