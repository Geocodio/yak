<?php

namespace App\Services\HealthCheck;

use App\Channels\ChannelRegistry;
use App\Services\Sandboxes\SandboxServers;
use InvalidArgumentException;

class Registry
{
    /**
     * System-level checks. Channel checks now come from ChannelRegistry.
     *
     * @var array<string, class-string<HealthCheck>>
     */
    private const SYSTEM_CHECKS = [
        'queue-worker' => QueueWorkerCheck::class,
        'redis' => RedisCheck::class,
        'last-task-completed' => LastTaskCompletedCheck::class,
        'video-render' => RenderHealthCheck::class,
        'voiceover' => VoiceoverHealthCheck::class,
        'incus-daemon' => IncusDaemonCheck::class,
        'disk-space' => DiskSpaceCheck::class,
        'sandbox-base-template' => SandboxBaseTemplateCheck::class,
        'claude-accounts' => ClaudeAccountsCheck::class,
        'repositories' => RepositoriesCheck::class,
        'webhook-signatures' => WebhookSignaturesCheck::class,
        'telemetry' => TelemetryCheck::class,
        'sandbox-servers' => SandboxServersCheck::class,
    ];

    /**
     * Checks that only look at this process, the database or Redis. They answer inside the request, because a
     * queued check could not report a dead queue worker. Every other check runs in a queued job.
     *
     * @var list<string>
     */
    private const INLINE_CHECKS = ['queue-worker', 'redis', 'last-task-completed', 'video-render', 'voiceover', 'claude-accounts', 'webhook-signatures', 'telemetry', 'sandbox-servers'];

    public static function runsInRequest(string $id): bool
    {
        return in_array($id, self::INLINE_CHECKS, true);
    }

    public function __construct(private readonly ChannelRegistry $channels) {}

    /** @return list<HealthCheck> */
    public function all(): array
    {
        return array_merge(
            $this->forSection(HealthSection::System),
            $this->forSection(HealthSection::Channels),
        );
    }

    /** @return list<HealthCheck> */
    public function forSection(HealthSection $section): array
    {
        if ($section === HealthSection::System) {
            return array_values(array_map(fn (string $class): HealthCheck => app($class), $this->systemChecks()));
        }

        return $this->channelChecks();
    }

    public function get(string $id): HealthCheck
    {
        if (isset($this->systemChecks()[$id])) {
            return app($this->systemChecks()[$id]);
        }

        foreach ($this->channelChecks() as $check) {
            if ($check->id() === $id) {
                return $check;
            }
        }

        throw new InvalidArgumentException("Unknown health check: {$id}");
    }

    public function nameFor(string $id): string
    {
        return $this->get($id)->name();
    }

    /** @return list<string> */
    public function ids(): array
    {
        return array_merge(
            array_keys($this->systemChecks()),
            array_map(fn (HealthCheck $c): string => $c->id(), $this->channelChecks()),
        );
    }

    /**
     * With one server there is nothing to say about servers.
     *
     * @return array<string, class-string<HealthCheck>>
     */
    private function systemChecks(): array
    {
        return count(app(SandboxServers::class)->names()) > 1
            ? self::SYSTEM_CHECKS
            : array_diff_key(self::SYSTEM_CHECKS, ['sandbox-servers' => true]);
    }

    /**
     * Flat list of all channel-supplied checks across enabled channels.
     * A single channel may expose more than one check (Slack ships
     * `slack` for the bot connection and `slack-interactivity` for the
     * Interactivity URL heuristic, for example).
     *
     * @return list<HealthCheck>
     */
    private function channelChecks(): array
    {
        $checks = [];
        foreach ($this->channels->all() as $channel) {
            if (! $channel->enabled()) {
                continue;
            }

            foreach ($channel->healthChecks() as $check) {
                $checks[] = $check;
            }
        }

        return $checks;
    }
}
