<?php

namespace App\Http\Resources;

use App\Enums\DeviceKind;
use App\Enums\ThreadListFilter;
use App\Models\Device;
use App\Models\User;
use App\Services\Push\Apns\ApnsConfig;
use App\Services\Ssh\TerminalSessions;
use App\Services\Threads\NeedsYouCount;
use App\Support\DesktopChannel;

/**
 * What the app needs at launch and when it switches instance. The push block carries the bundle id and environment, never the key.
 */
final class AppMeData
{
    /**
     * @return array{
     *     user: array{id: int, name: string, email: string, initials: string, isAdmin: bool},
     *     device: array{id: int, name: string, kind: string, pairedAt: ?string},
     *     instance: array{name: string, url: string, version: ?string},
     *     needsYouCount: int,
     *     realtime: ?array{key: string, host: string, port: int, scheme: string},
     *     desktopChannel: ?string,
     *     terminal: array{wsUrl: string},
     *     attachments: array{maxFiles: int, maxFileBytes: int},
     *     push: array{apns: bool, bundleId: ?string, environment: string},
     *     features: array{liveActivities: bool, widgets: bool},
     *     web: array{embed: int, pages: list<string>},
     *     threadFilters: list<string>,
     *     previews: array{hostSuffix: ?string}
     * }
     */
    public static function from(User $user, Device $device): array
    {
        $apns = app(ApnsConfig::class);
        $isApnsConfigured = $apns->isConfigured();

        $realtime = self::realtime();
        $hasDesktopChannel = $realtime !== null && $device->kind === DeviceKind::Mac && filled(config('broadcasting.connections.reverb.secret'));

        return [
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'initials' => $user->initials(),
                'isAdmin' => $user->isAdmin(),
            ],
            'device' => [
                'id' => $device->id,
                'name' => $device->name,
                'kind' => $device->kind->value,
                'pairedAt' => $device->created_at?->toIso8601String(),
            ],
            'instance' => [
                'name' => (string) (config('yak.instance_name') ?: config('app.name')),
                'url' => rtrim((string) config('app.url'), '/'),
                'version' => config('app.version'),
            ],
            'needsYouCount' => NeedsYouCount::for($user),
            'realtime' => $realtime,
            'desktopChannel' => $hasDesktopChannel ? DesktopChannel::privateNameFor($device) : null,
            'terminal' => ['wsUrl' => TerminalSessions::socketUrl()],
            'attachments' => [
                'maxFiles' => (int) config('yak.attachments.max_files'),
                'maxFileBytes' => (int) config('yak.attachments.max_file_kb') * 1024,
            ],
            'push' => [
                'apns' => $isApnsConfigured,
                'bundleId' => $apns->bundleId(),
                'environment' => $apns->environment(),
            ],
            'features' => ['liveActivities' => $isApnsConfigured && $device->kind === DeviceKind::Phone, 'widgets' => true],
            'web' => ['embed' => 1, 'pages' => ['deployments', 'pr-reviews']],
            'threadFilters' => array_map(fn (ThreadListFilter $filter): string => $filter->value, ThreadListFilter::cases()),
            'previews' => ['hostSuffix' => strtolower((string) config('yak.deployments.hostname_suffix')) ?: null],
        ];
    }

    /**
     * @return ?array{key: string, host: string, port: int, scheme: string}
     */
    private static function realtime(): ?array
    {
        $reverb = (array) config('broadcasting.connections.reverb');
        $options = (array) ($reverb['options'] ?? []);

        if (config('broadcasting.default') !== 'reverb' || empty($reverb['key']) || empty($options['host'])) {
            return null;
        }

        return [
            'key' => (string) $reverb['key'],
            'host' => (string) $options['host'],
            'port' => (int) ($options['port'] ?? 443),
            'scheme' => (string) ($options['scheme'] ?? 'https'),
        ];
    }
}
