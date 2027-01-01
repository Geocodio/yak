<?php

namespace App\Providers;

use App\Agents\BrokerAgentRunner;
use App\Channels\Linear\LinearIssueClient;
use App\Contracts\AgentRunner;
use App\Events\RepositoryBecamePublic;
use App\Events\RepositoryKnownNotPublic;
use App\Models\BuildMac;
use App\Models\Device;
use App\Models\Repository;
use App\Models\User;
use App\Services\AppDiskUsage;
use App\Services\IncusSandboxManager;
use App\Services\PullRequestDescription\ImageRenderer;
use App\Services\Repositories\RepositoryPeople;
use App\Services\Sandboxes\SandboxServers;
use App\Services\SandboxPoolUsage;
use App\Services\Settings\EditableSettings;
use App\Services\Telemetry\Contracts\TelemetrySink;
use App\Services\Telemetry\Sinks\DatabaseSink;
use App\Services\Telemetry\Sinks\NullSink;
use App\Services\Telemetry\Telemetry;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\PublicRepos\DemoteExtrasOfPublicRepo;
use App\Services\Threads\PublicRepos\DestroyPreviewsOfPublicRepo;
use App\Services\Threads\PublicRepos\InvalidateTemplateOfPublicRepo;
use App\Services\Threads\PublicRepos\RenewTokensOfPrivateThreads;
use App\Services\Threads\PublicRepos\StartQueuesOfKnownRepo;
use App\Services\Threads\PublicRepos\StopThreadsOfPublicRepo;
use App\Services\Threads\RedisBrokerStreams;
use App\Services\VideoRenderer;
use App\Services\VideoThumbnailer;
use App\Support\PublicId;
use App\Support\ThreadUnavailablePage;
use App\Telemetry\Servers;
use Carbon\CarbonImmutable;
use Cbox\TelemetryUi\Facades\TelemetryUi;
use Cbox\TelemetryUi\Panels\Builtin;
use Database\Seeders\Redesign\DemoLinearIssueClient;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;

class AppServiceProvider extends ServiceProvider
{
    /**
     * App API paths that skip the `app-device` limit because they have their own limiter.
     *
     * @var list<string>
     */
    private const APP_DEVICE_UNTHROTTLED_PATHS = [
        'api/app/v1/threads/*/events',
        'api/app/v1/threads/*/events/*',
        'api/app/v1/threads/*/files',
        'api/app/v1/threads/*/files/*',
        'api/app/v1/threads/*/diff/files/*',
    ];

    /**
     * Register any application services.
     */
    public function register(): void
    {
        // spatie/laravel-prometheus (pulled in by laravel-queue-metrics) serves
        // an unauthenticated /prometheus route by default. Yak exports metrics
        // through laravel-telemetry instead, so the route stays off. This runs
        // in register() because the route is added while that package boots.
        config(['prometheus.enabled' => false]);

        $this->app->singleton(IncusSandboxManager::class);
        // One per request and job, so the many checks of one page share a single read.
        $this->app->scoped(RepositoryPeople::class);
        $this->app->singleton(EditableSettings::class);
        $this->app->singleton(BrokerStreams::class, fn (): BrokerStreams => new RedisBrokerStreams('threads', 'threads-commands', static fn (): array => app(SandboxServers::class)->names()));
        $this->app->singleton(SandboxServers::class);

        $this->app->bind(AgentRunner::class, BrokerAgentRunner::class);

        if ($this->app->environment('local') && config('yak.channels.linear.demo')) {
            $this->app->bind(LinearIssueClient::class, DemoLinearIssueClient::class);
        }

        // VideoRenderer's constructor takes a primitive `string $videoDir`
        // which Laravel's container can't auto-resolve; without a binding,
        // RenderVideoJob fails to instantiate and every walkthrough ships
        // as the raw browser webm with no Remotion composite.
        $this->app->bind(VideoRenderer::class, fn () => new VideoRenderer(videoDir: base_path('video')));

        $this->app->bind(ImageRenderer::class, fn () => new ImageRenderer(videoDir: base_path('video')));

        $this->app->bind(VideoThumbnailer::class, fn () => new VideoThumbnailer(
            overlayPath: base_path('video/fixtures/play-overlay.png'),
        ));

        // Telemetry is local-only and opt-out: with the flag off the null
        // sink is bound and every emitter short-circuits before it.
        $this->app->singleton(TelemetrySink::class, function (): TelemetrySink {
            return (bool) config('yak.telemetry.enabled', true) ? new DatabaseSink : new NullSink;
        });

        $this->app->singleton(Telemetry::class, fn () => new Telemetry(
            sink: app(TelemetrySink::class),
            enabled: (bool) config('yak.telemetry.enabled', true),
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        $this->applyEditableSettings();

        // A local app is reached only through a preview proxy (Yak's, on HTTPS) or directly; trusting its forwarded
        // scheme and host keeps redirects on https, so a preview in a frame never jumps to an http address.
        if ($this->app->environment('local')) {
            TrustProxies::at('*');
        }
        Inertia::handleExceptionsUsing(ThreadUnavailablePage::for(...));

        foreach (['thread', 'child', 'task', 'deployment'] as $parameter) {
            Route::pattern($parameter, PublicId::ROUTE_PATTERN);
        }

        app(AppDiskUsage::class)->registerGauges();
        app(SandboxPoolUsage::class)->registerGauges();
        app(Servers\ServerGauges::class)->register();
        $this->configureTelemetryUi();
        $this->configureCliRateLimiters();

        // Flux previously registered this namespace so `<x-layouts::auth.simple>`
        // resolves to resources/views/layouts/auth/simple.blade.php.
        Blade::anonymousComponentNamespace('layouts', 'layouts');

        Event::listen(RepositoryBecamePublic::class, StopThreadsOfPublicRepo::class);
        Event::listen(RepositoryBecamePublic::class, DemoteExtrasOfPublicRepo::class);
        Event::listen(RepositoryBecamePublic::class, RenewTokensOfPrivateThreads::class);
        Event::listen(RepositoryBecamePublic::class, DestroyPreviewsOfPublicRepo::class);
        Event::listen(RepositoryBecamePublic::class, InvalidateTemplateOfPublicRepo::class);
        Event::listen(RepositoryKnownNotPublic::class, StartQueuesOfKnownRepo::class);

        // Listeners in app/Listeners are auto-discovered. Registering
        // RecordAiUsage here as well made every AI SDK call write two
        // ai_usages rows, doubling API spend on the Costs page.
    }

    /**
     * Saved Limits overrides replace config values at boot. Queue workers boot once and run for days, so each job
     * reapplies them from the cache, which a save clears.
     */
    protected function applyEditableSettings(): void
    {
        $settings = $this->app->make(EditableSettings::class);
        $settings->apply();

        Event::listen(JobProcessing::class, fn () => $settings->apply());
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }

    /**
     * Every signed-in user may read the System section's telemetry: sign-in
     * is already limited to the allowed Google Workspace domains. The panels
     * of the servers page are registered on a hidden page of the package,
     * whose own System and Hosts pages are removed.
     */
    private function configureTelemetryUi(): void
    {
        Gate::define('manageYak', fn (User $user): bool => $user->isAdmin());
        Gate::define('manageRepository', fn (User $user, Repository $repository): bool => app(RepositoryPeople::class)->canAdminister($user, $repository));
        Gate::define('viewTelemetryUi', fn (?User $user): bool => $user !== null);

        // The Servers page asks for these panels one by one, and a panel is only served from a registered page.
        TelemetryUi::removePage('system')->removePage('hosts');
        TelemetryUi::page('servers', 'Servers', hidden: true);
        // The package's host page counts series without a host label as that host's, so runners would mix in.
        TelemetryUi::setPanels('host-detail', [Builtin\Detail\HostServices::class, Builtin\HostLogs::class]);

        foreach ([
            Servers\ServersMemory::class, Servers\ServersCpu::class, Servers\ServersDisk::class,
            Servers\ServersAwake::class, Servers\ServersNetworkIn::class, Servers\ServersNetworkOut::class,
            Servers\ServerMemory::class, Servers\ServerCpu::class, Servers\ServerDisk::class,
            Servers\ServerNetwork::class, Servers\ServerLog::class,
            Builtin\SystemMemory::class, Builtin\SystemFilesystem::class, Builtin\SystemNetwork::class, Servers\MainServerLog::class,
        ] as $panel) {
            TelemetryUi::panel($panel, 'servers');
        }

        TelemetryUi::metricPanel(
            id: 'yak-app-disk',
            title: 'App disk',
            metric: 'yak_app_disk_usage_bytes',
            page: 'servers',
            unit: 'bytes',
            by: 'state',
            subtitle: 'Used and size of the disk that holds Yak storage',
        );
    }

    protected function configureCliRateLimiters(): void
    {
        RateLimiter::for('cli-device', function (Request $request): Limit {
            $device = $request->attributes->get('device');

            if ($request->is('api/cli/v1/threads/*/session/*')) {
                return Limit::none();
            }

            return Limit::perMinute(120)->by($device instanceof Device ? 'device:' . $device->id : 'ip:' . $request->ip());
        });

        RateLimiter::for('cli-session', function (Request $request): Limit {
            $device = $request->attributes->get('device');

            return Limit::perMinute(1200)->by($device instanceof Device ? 'device:' . $device->id : 'ip:' . $request->ip());
        });

        RateLimiter::for('mac', function (Request $request): Limit {
            $mac = $request->attributes->get('mac');

            return Limit::perMinute(1200)->by($mac instanceof BuildMac ? 'mac:' . $mac->id : 'ip:' . $request->ip());
        });

        RateLimiter::for('cli-device-code', fn (Request $request): Limit => Limit::perMinute(10)->by('ip:' . $request->ip()));

        RateLimiter::for('app-instance', fn (Request $request): Limit => Limit::perMinute(60)->by('ip:' . $request->ip()));

        RateLimiter::for('app-device-code', fn (Request $request): Limit => Limit::perMinute(10)->by('ip:' . $request->ip()));

        RateLimiter::for('app-web-session', function (Request $request): Limit {
            $device = $request->attributes->get('device');

            return Limit::perMinute(10)->by($device instanceof Device ? 'web-session:' . $device->id : 'web-session-ip:' . $request->ip());
        });

        // Its own bucket per device, so no unnamed throttle elsewhere (a polled web route) can lock a person out of stopping agents.
        RateLimiter::for('app-composer', function (Request $request): Limit {
            $device = $request->attributes->get('device');

            return Limit::perMinute(30)->by($device instanceof Device ? 'composer:' . $device->id : 'composer-ip:' . $request->ip());
        });

        RateLimiter::for('app-search', function (Request $request): Limit {
            $device = $request->attributes->get('device');

            return Limit::perMinute(30)->by($device instanceof Device ? 'search:user:' . $device->user_id : 'search-ip:' . $request->ip());
        });

        RateLimiter::for('app-existing-work', function (Request $request): Limit {
            $device = $request->attributes->get('device');

            return Limit::perMinute(60)->by($device instanceof Device ? 'existing-work:device:' . $device->id : 'existing-work-ip:' . $request->ip());
        });

        RateLimiter::for('app-embed-redeem', fn (Request $request): Limit => Limit::perMinute(30)->by('embed-redeem:' . $request->ip()));

        RateLimiter::for('app-desktop-redeem', fn (Request $request): Limit => Limit::perMinute(30)->by('desktop-redeem:' . $request->ip()));

        RateLimiter::for('app-device', function (Request $request): Limit {
            if ($request->is(...self::APP_DEVICE_UNTHROTTLED_PATHS)) {
                return Limit::none();
            }

            $device = $request->attributes->get('device');

            return Limit::perMinute(240)->by($device instanceof Device ? 'device:' . $device->id : 'ip:' . $request->ip());
        });

        RateLimiter::for('app-events', function (Request $request): Limit {
            $device = $request->attributes->get('device');

            return Limit::perMinute(1200)->by($device instanceof Device ? 'events:' . $device->id : 'events-ip:' . $request->ip());
        });

        RateLimiter::for('app-files', function (Request $request): Limit {
            $device = $request->attributes->get('device');

            return Limit::perMinute(1200)->by($device instanceof Device ? 'files:' . $device->id : 'files-ip:' . $request->ip());
        });
    }
}
