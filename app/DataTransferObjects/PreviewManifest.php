<?php

namespace App\DataTransferObjects;

final readonly class PreviewManifest
{
    public function __construct(
        public int $port,
        public string $healthProbePath,
        public string $coldStart,
        public string $checkoutRefresh,
        public int $wakeTimeoutSeconds,
        public int $coldStartTimeoutSeconds,
        public int $checkoutRefreshTimeoutSeconds,
        public int $healthProbeTimeoutSeconds,
        /** @var list<PreviewApp> never empty: a manifest without `apps` has one implicit app named `default` */
        public array $apps = [],
        private bool $declaresApps = false,
    ) {}

    /**
     * @param  array<string, mixed>|null  $data
     */
    public static function fromArray(?array $data): self
    {
        $data ??= [];
        $declared = is_array($data['apps'] ?? null) ? array_values($data['apps']) : [];

        return new self(
            port: (int) ($data['port'] ?? config('yak.deployments.default_port')),
            healthProbePath: (string) ($data['health_probe_path'] ?? config('yak.deployments.default_health_probe_path')),
            coldStart: (string) ($data['cold_start'] ?? ''),
            checkoutRefresh: (string) ($data['checkout_refresh'] ?? ''),
            wakeTimeoutSeconds: (int) ($data['wake_timeout_seconds'] ?? config('yak.deployments.default_wake_timeout_seconds')),
            coldStartTimeoutSeconds: (int) ($data['cold_start_timeout_seconds'] ?? config('yak.deployments.default_cold_start_timeout_seconds')),
            checkoutRefreshTimeoutSeconds: (int) ($data['checkout_refresh_timeout_seconds'] ?? config('yak.deployments.default_checkout_refresh_timeout_seconds')),
            healthProbeTimeoutSeconds: (int) ($data['health_probe_timeout_seconds'] ?? config('yak.deployments.default_health_probe_timeout_seconds')),
            apps: self::buildApps($declared, is_array($data['api'] ?? null) ? $data['api'] : null),
            declaresApps: $declared !== [],
        );
    }

    /**
     * @param  list<array<string, mixed>>  $declared
     * @param  array<string, mixed>|null  $topLevelApi  the `api` block of a manifest without `apps`
     * @return list<PreviewApp>
     */
    private static function buildApps(array $declared, ?array $topLevelApi): array
    {
        if ($declared === []) {
            return [new PreviewApp('default', null, '/', true, ApiAppConfig::fromArray($topLevelApi))];
        }

        $defaultIndex = array_search(true, array_map(fn (array $app): bool => (bool) ($app['default'] ?? false), $declared), true);
        $defaultIndex = $defaultIndex === false ? 0 : $defaultIndex;

        return array_map(fn (array $app, int $index): PreviewApp => new PreviewApp(
            name: (string) $app['name'],
            port: isset($app['port']) ? (int) $app['port'] : null,
            path: (string) ($app['path'] ?? '/'),
            isDefault: $index === $defaultIndex,
            api: ApiAppConfig::fromArray(is_array($app['api'] ?? null) ? $app['api'] : null),
        ), $declared, array_keys($declared));
    }

    /** The app for a name; a null name is the default app, an unknown name is null. */
    public function app(?string $name): ?PreviewApp
    {
        foreach ($this->apps as $app) {
            if ($name === null ? $app->isDefault : $app->name === $name) {
                return $app;
            }
        }

        return null;
    }

    /**
     * The app a `--<name>` host suffix addresses: only a declared, non-default app.
     * The default app lives on the base host alone.
     */
    public function appForHostSuffix(string $name): ?PreviewApp
    {
        $app = $this->declaresApps ? $this->app($name) : null;

        return $app === null || $app->isDefault ? null : $app;
    }

    public function portFor(PreviewApp $app): int
    {
        return $app->port ?? $this->port;
    }

    /** The port of the default app: what the base host and the health probe use. */
    public function defaultPort(): int
    {
        $default = $this->app(null);

        return $default === null ? $this->port : $this->portFor($default);
    }

    /** Whether any app of the manifest names a test key, so text from the sandbox may hold one. */
    public function hasTestKeys(): bool
    {
        foreach ($this->apps as $app) {
            if ($app->api !== null && $app->api->testKeys !== []) {
                return true;
            }
        }

        return false;
    }

    public function hasDeclaredApps(): bool
    {
        return $this->declaresApps;
    }

    /** Room a `--<app>` hostname suffix needs: 2 for the dashes plus the longest non-default name; 0 without declared apps. */
    public function longestAppSuffixLength(): int
    {
        if (! $this->declaresApps) {
            return 0;
        }

        $lengths = array_map(fn (PreviewApp $app): int => strlen($app->name), array_filter($this->apps, fn (PreviewApp $app): bool => ! $app->isDefault));

        return $lengths === [] ? 0 : 2 + max($lengths);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $data = [
            'port' => $this->port,
            'health_probe_path' => $this->healthProbePath,
            'cold_start' => $this->coldStart,
            'checkout_refresh' => $this->checkoutRefresh,
            'wake_timeout_seconds' => $this->wakeTimeoutSeconds,
            'cold_start_timeout_seconds' => $this->coldStartTimeoutSeconds,
            'checkout_refresh_timeout_seconds' => $this->checkoutRefreshTimeoutSeconds,
            'health_probe_timeout_seconds' => $this->healthProbeTimeoutSeconds,
        ];

        if (! $this->declaresApps && $this->apps[0]->api !== null) {
            $data['api'] = $this->apps[0]->api->toArray();
        }

        if ($this->declaresApps) {
            $data['apps'] = array_map(fn (PreviewApp $app): array => array_filter([
                'name' => $app->name,
                'default' => $app->isDefault ?: null,
                'port' => $app->port,
                'path' => $app->path === '/' ? null : $app->path,
                'api' => $app->api?->toArray(),
            ], fn (mixed $value): bool => $value !== null), $this->apps);
        }

        return $data;
    }
}
