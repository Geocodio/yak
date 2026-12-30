<?php

namespace App\Services\HealthCheck;

use App\DataTransferObjects\SandboxReference;
use App\Enums\TemplateCopyStatus;
use App\Models\SandboxServer;
use App\Models\SandboxTemplateCopy;
use App\Services\Sandboxes\SandboxServers;
use Carbon\CarbonImmutable;

/**
 * Says which runner servers give no answer, which have an Incus that does not respond, and which
 * template copies failed. It reads Redis and the database only, so it answers inside the request.
 */
class SandboxServersCheck implements HealthCheck
{
    public function __construct(private readonly SandboxServers $servers) {}

    public function id(): string
    {
        return 'sandbox-servers';
    }

    public function name(): string
    {
        return 'Sandbox servers';
    }

    public function section(): HealthSection
    {
        return HealthSection::System;
    }

    public function run(): HealthResult
    {
        $runners = array_values(array_diff($this->servers->names(), [SandboxReference::LOCAL]));
        $down = array_values(array_filter($runners, fn (string $runner): bool => ! $this->servers->isReachable($runner)));
        $failed = SandboxTemplateCopy::query()->whereIn('server', $runners)->where('status', TemplateCopyStatus::Failed)->pluck('server');

        $paused = array_values(array_filter(array_diff($runners, $down), $this->servers->isPaused(...)));

        if ($down === [] && $paused === [] && $failed->isEmpty()) {
            return HealthResult::ok((count($runners) + 1) . ' servers, all answer');
        }

        $sentences = [];

        if ($down !== []) {
            $since = SandboxServer::query()->whereIn('name', $down)->get()->keyBy('name');
            $sentences[] = $this->firstThree(array_map(fn (string $runner): string => $this->silence($runner, $since->get($runner)?->unreachable_since), $down));
        }

        if ($paused !== []) {
            $sentences[] = 'Incus on ' . $this->firstThree($paused) . ' does not respond';
        }

        if ($failed->isNotEmpty()) {
            $copies = $failed->count() === 1 ? '1 template copy' : "{$failed->count()} template copies";
            $sentences[] = "{$copies} failed on " . $this->firstThree(array_values($failed->unique()->sort()->all()));
        }

        $detail = implode('. ', $sentences);
        $action = new HealthAction('Open servers', route('servers.index'));

        return $down === [] ? HealthResult::warn($detail, $action) : HealthResult::error($detail, $action);
    }

    private function silence(string $runner, ?CarbonImmutable $since): string
    {
        if (! $this->servers->hasEverAnswered($runner)) {
            return "{$runner} has never answered";
        }

        return "{$runner} gives no answer" . ($since === null ? '' : ' since ' . $since->format($since->isToday() ? 'H:i' : 'M j, H:i'));
    }

    /** @param  list<string>  $names */
    private function firstThree(array $names): string
    {
        $more = count($names) - 3;

        return implode(', ', array_slice($names, 0, 3)) . ($more > 0 ? " and {$more} more" : '');
    }
}
