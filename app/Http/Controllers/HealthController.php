<?php

namespace App\Http\Controllers;

use App\Services\HealthCheck\HealthResults;
use App\Services\HealthCheck\HealthSection;
use App\Services\HealthCheck\Registry;
use App\Services\Remote\RemoteAudience;
use App\Support\Docs;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

class HealthController extends Controller
{
    /**
     * Maps a check ID to the most relevant docs anchor. Used to render a
     * "?" icon link next to each row so users can jump straight to the
     * section explaining how to configure or fix that dependency.
     *
     * @var array<string, string>
     */
    private const DOCS_ANCHOR_BY_CHECK = [
        'queue-worker' => 'troubleshooting',
        'last-task-completed' => 'troubleshooting',
        'incus-daemon' => 'architecture.sandbox',
        'sandbox-servers' => 'architecture.sandbox',
        'sandbox-base-template' => 'architecture.sandbox',
        'claude-accounts' => 'accounts',
        'repositories' => 'repositories',
        'webhook-signatures' => 'troubleshooting.webhooks',
        'slack' => 'channels.slack',
        'linear' => 'channels.linear',
        'sentry' => 'channels.sentry',
        'github' => 'channels.github',
        'drone' => 'channels.drone',
    ];

    public function index(): Response
    {
        $registry = app(Registry::class);

        $systemIds = array_map(fn ($check): string => $check->id(), $registry->forSection(HealthSection::System));
        $channelIds = array_map(fn ($check): string => $check->id(), $registry->forSection(HealthSection::Channels));

        return Inertia::render('Health/Index', [
            'systemChecks' => array_map(fn (string $id) => $this->checkMeta($registry, $id), $systemIds),
            'channelChecks' => array_map(fn (string $id) => $this->checkMeta($registry, $id), $channelIds),
            'systemResults' => HealthResults::for($systemIds, RemoteAudience::forUser((int) auth()->id(), ['systemResults', 'channelResults'])),
            'channelResults' => HealthResults::for($channelIds, RemoteAudience::forUser((int) auth()->id(), ['systemResults', 'channelResults'])),
        ]);
    }

    public function refreshAll(): RedirectResponse
    {
        $registry = app(Registry::class);

        foreach ($registry->ids() as $id) {
            HealthResults::refresh($id);
        }

        return back();
    }

    public function refreshOne(string $check): RedirectResponse
    {
        abort_unless(in_array($check, app(Registry::class)->ids(), true), 404);

        HealthResults::refresh($check);

        return back();
    }

    /**
     * @return array{id: string, name: string, docsUrl: ?string}
     */
    private function checkMeta(Registry $registry, string $id): array
    {
        $anchor = self::DOCS_ANCHOR_BY_CHECK[$id] ?? null;

        return [
            'id' => $id,
            'name' => $registry->nameFor($id),
            'docsUrl' => $anchor !== null ? Docs::url($anchor) : null,
        ];
    }
}
