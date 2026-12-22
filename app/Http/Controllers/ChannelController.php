<?php

namespace App\Http\Controllers;

use App\Channels\ChannelRegistry;
use App\Services\HealthCheck\HealthResults;
use App\Services\Remote\RemoteAudience;
use App\Support\Docs;
use Inertia\Inertia;
use Inertia\Response;

class ChannelController extends Controller
{
    /**
     * Channel metadata keyed by slug. Ordered so GitHub (required)
     * sits first and optional channels follow.
     *
     * @var list<array{slug: string, name: string, description: string, docs_anchor: string, health_check_id: string, required: bool}>
     */
    private const CHANNELS = [
        [
            'slug' => 'github',
            'name' => 'GitHub',
            'description' => 'Required. Yak opens PRs against your GitHub org via a GitHub App. CI check runs trigger retries. Write /yak on an issue to start work.',
            'docs_anchor' => 'channels.github',
            'health_check_id' => 'github',
            'required' => true,
        ],
        [
            'slug' => 'slack',
            'name' => 'Slack',
            'description' => 'Users mention @yak in a channel or thread; Yak replies with a Block Kit card and opens a PR.',
            'docs_anchor' => 'channels.slack',
            'health_check_id' => 'slack',
            'required' => false,
        ],
        [
            'slug' => 'linear',
            'name' => 'Linear',
            'description' => 'Yak installs as a Linear Agent. Assign any issue to Yak and it takes over in the agent session.',
            'docs_anchor' => 'channels.linear',
            'health_check_id' => 'linear',
            'required' => false,
        ],
        [
            'slug' => 'sentry',
            'name' => 'Sentry',
            'description' => 'Sentry alerts routed to Yak by an issue alert rule become fix tasks.',
            'docs_anchor' => 'channels.sentry',
            'health_check_id' => 'sentry',
            'required' => false,
        ],
        [
            'slug' => 'email',
            'name' => 'Email',
            'description' => 'Forward an email with a note on top and Yak starts a task. Accepted from your sign-in address and the extra addresses on your profile.',
            'docs_anchor' => 'channels.email',
            'health_check_id' => 'email',
            'required' => false,
        ],
        [
            'slug' => 'drone',
            'name' => 'Drone CI',
            'description' => 'Polled for CI results when a repo uses Drone instead of GitHub Actions. No webhooks needed.',
            'docs_anchor' => 'channels.drone',
            'health_check_id' => 'drone',
            'required' => false,
        ],
    ];

    public function __invoke(): Response
    {
        return Inertia::render('Channels/Index', [
            'channels' => fn () => $this->channels(),
        ]);
    }

    /**
     * @return list<array{name: string, slug: string, isChecking: bool, isStale: bool, status: string, statusLabel: string, message: ?string, description: string, docsUrl: string, enabled: bool, required: bool, address: ?string}>
     */
    private function channels(): array
    {
        $channels = app(ChannelRegistry::class);

        return array_values(array_map(function (array $meta) use ($channels): array {
            $enabled = $channels->for($meta['slug'])?->enabled() ?? false;
            $fetched = $enabled ? HealthResults::one($meta['health_check_id'], RemoteAudience::forUser((int) auth()->id(), ['channels'])) : null;
            $result = $fetched['data'] ?? null;

            [$status, $statusLabel] = $this->statusFor($meta, $enabled, $result, $fetched['state'] ?? null);

            return [
                'name' => $meta['name'],
                'slug' => $meta['slug'],
                'status' => $status,
                'statusLabel' => $statusLabel,
                'message' => $result['message'] ?? null,
                'isChecking' => ($fetched['state'] ?? null) === 'loading',
                'isStale' => ($fetched['state'] ?? null) === 'unreachable',
                'description' => $meta['description'],
                'docsUrl' => Docs::url($meta['docs_anchor']),
                'enabled' => $enabled,
                'required' => $meta['required'],
                'address' => $meta['slug'] === 'email' && $enabled ? (string) config('yak.channels.email.inbound_address') : null,
            ];
        }, self::CHANNELS));
    }

    /**
     * @param  array{required: bool}  $meta
     * @param  array{status: string}|null  $result
     * @return array{0: string, 1: string}
     */
    private function statusFor(array $meta, bool $enabled, ?array $result, ?string $state): array
    {
        if (! $enabled) {
            return $meta['required'] ? ['warn', 'Required'] : ['idle', 'Not connected'];
        }

        if ($result === null) {
            return match ($state) {
                'loading' => ['idle', 'Checking'],
                'unreachable' => ['warn', 'Not checked'],
                default => ['ok', 'Connected'],
            };
        }

        return match ($result['status']) {
            'ok' => ['ok', 'Ok'],
            'warn' => ['warn', 'Warn'],
            'fail' => ['fail', 'Error'],
            default => ['idle', 'Not connected'],
        };
    }
}
