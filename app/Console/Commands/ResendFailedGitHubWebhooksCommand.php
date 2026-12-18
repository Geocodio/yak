<?php

namespace App\Console\Commands;

use App\Channels\GitHub\AppService;
use App\Channels\GitHub\ResentDeliveries;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * GitHub sends each webhook once and never retries a failed delivery by itself, so an event that arrives while Yak
 * restarts is lost. This command reads GitHub's list of failed deliveries and asks for each one again.
 */
#[Signature('yak:resend-failed-github-webhooks {--limit=50 : Max deliveries to ask for per run}')]
#[Description('Ask GitHub to send failed webhook deliveries again')]
class ResendFailedGitHubWebhooksCommand extends Command
{
    /** Only deliveries from after the first run count, so turning this on does not replay old events. */
    private const string START_KEY = 'github-webhook-resend-start';

    public function handle(AppService $github, ResentDeliveries $resent): int
    {
        if (blank(config('yak.channels.github.app_id')) || blank(config('yak.channels.github.private_key'))) {
            return self::SUCCESS;
        }

        $start = Carbon::createFromTimestamp((int) Cache::rememberForever(self::START_KEY, fn (): int => now()->getTimestamp()));

        try {
            $deliveries = $github->failedWebhookDeliveries($start->max(now()->subDays(3)));
        } catch (Throwable $exception) {
            Log::channel('yak')->warning('Reading the failed GitHub webhook deliveries failed', ['error' => $exception->getMessage()]);

            return self::SUCCESS;
        }

        $due = collect($deliveries)
            // Yak may have finished the work of a request that GitHub stopped waiting for, and a 4xx would fail again.
            ->reject(fn (array $delivery): bool => $delivery['status_code'] < 500 || str_contains($delivery['status'], 'awaiting headers'))
            ->unique('guid')
            ->filter(fn (array $delivery): bool => $resent->isDue($delivery['guid']))
            ->reverse();

        $lost = $due->filter(fn (array $delivery): bool => $resent->isOutOfRequests($delivery['guid']));
        $missing = $due->diffKeys($lost);
        $requested = 0;

        foreach ($missing->take((int) $this->option('limit')) as $delivery) {
            // Recorded first, so the event is known as a late one when it arrives before GitHub's answer.
            $resent->recordRequest($delivery['guid']);

            try {
                $github->resendWebhookDelivery($delivery['id']);
                $requested++;
            } catch (Throwable $exception) {
                Log::channel('yak')->warning('GitHub refused to send a webhook delivery again', ['guid' => $delivery['guid'], 'error' => $exception->getMessage()]);
            }
        }

        if ($lost->isNotEmpty()) {
            $lost->each(fn (array $delivery) => $resent->settle($delivery['guid']));

            Log::error('GitHub webhook deliveries never reached Yak', [
                'count' => $lost->count(),
                'deliveries' => $lost->take(20)->map(fn (array $delivery): array => [
                    'guid' => $delivery['guid'],
                    'event' => $delivery['event'],
                    'action' => $delivery['action'],
                    'github_repository_id' => $delivery['repository_id'],
                ])->values()->all(),
            ]);
        }

        $this->components->info("Asked GitHub for {$requested} failed deliveries again; gave up on {$lost->count()}.");

        return self::SUCCESS;
    }
}
