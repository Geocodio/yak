<?php

namespace App\Services\HealthCheck;

use App\DataTransferObjects\SandboxReference;
use App\Enums\TemplateCopyStatus;
use App\Models\SandboxServer;
use App\Models\SandboxTemplateCopy;
use App\Services\Sandboxes\SandboxServers;

/**
 * Says which runner servers give no answer and which template copies failed. It reads Redis and the
 * database only, so it answers inside the request.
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
        $action = new HealthAction('Open servers', route('servers.index'));

        foreach ($runners as $runner) {
            if (! $this->servers->isReachable($runner)) {
                $since = SandboxServer::query()->where('name', $runner)->first()?->unreachable_since;

                return HealthResult::error("{$runner} gives no answer" . ($since === null ? '' : " since {$since->format('H:i')}"), $action);
            }
        }

        $failed = SandboxTemplateCopy::query()->whereIn('server', $runners)->where('status', TemplateCopyStatus::Failed)->pluck('server');

        if ($failed->isNotEmpty()) {
            $copies = $failed->count() === 1 ? '1 template copy' : "{$failed->count()} template copies";

            return HealthResult::warn("{$copies} failed on {$failed->unique()->sort()->implode(', ')}", $action);
        }

        return HealthResult::ok((count($runners) + 1) . ' servers, all answer');
    }
}
