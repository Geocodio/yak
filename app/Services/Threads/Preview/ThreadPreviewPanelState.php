<?php

namespace App\Services\Threads\Preview;

use App\DataTransferObjects\PreviewApp;
use App\Enums\ThreadKind;
use App\Enums\ThreadOwnerSide;
use App\Enums\ThreadSandboxState;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Prompts\ApiRequestRules;
use App\Services\Teleport\TeleportPageState;
use App\Services\Threads\ThreadAccess;
use App\Services\Threads\ThreadTurns;
use App\Support\PreviewHost;

/**
 * Props for the Preview dock panel. Reads recorded state only and never wakes
 * or starts anything.
 */
class ThreadPreviewPanelState
{
    public function __construct(
        private ThreadPreviewStatus $status,
        private ThreadPreviewDevServer $devServer,
        private ThreadPreviewHosts $hosts,
        private ThreadAccess $access,
    ) {}

    /**
     * @return array{state: 'ready'|'sandbox_asleep'|'waking_sandbox'|'starting_dev_server'|'failing'|'no_manifest'|'invalid_manifest'|'destroyed'|'not_created'|'not_started'|'create_failed'|'closed'|'local_machine'|'waiting_for_slot', url: ?string, host: ?string, repoLabel: string, canRestore: bool, safariFallback: bool, targets: list<array{threadId: string, title: string, kind: string, url: ?string, state: string, canRestore: bool, apps: list<array{name: string, url: ?string, path: string, isDefault: bool}>}>, awakeCap: int, personAwakeCap: int, teleportCommand: ?string, port: ?int, coldStartCommand: ?string, apps: list<array{name: string, url: ?string, path: string, isDefault: bool}>, setup: array{intent: ?string, isRunning: bool, endedWithoutManifest: bool}}
     */
    public function build(Thread $thread, ?User $viewer): array
    {
        $state = $this->stateOn($thread, $thread);
        $url = $this->urlFor($thread, $state);

        $hint = $this->devServer->manifestHint($thread);
        $targets = [$this->target($thread, $viewer, $state)];
        $children = $thread->children()
            ->whereIn('kind', [ThreadKind::Implement, ThreadKind::Mockup])
            ->where('sandbox_state', '!=', ThreadSandboxState::None)
            ->orderBy('id')
            ->get();

        foreach ($children as $child) {
            $targets[] = $this->target($child, $viewer, $this->stateOn($thread, $child));
        }

        return [
            'state' => $state,
            'url' => $url,
            'host' => $url === null ? null : $this->hosts->hostnameFor($thread),
            'repoLabel' => $thread->repo,
            'canRestore' => $this->canRestore($thread, $viewer, $state),
            'safariFallback' => (bool) config('yak.threads.preview_safari_fallback'),
            'targets' => $targets,
            'awakeCap' => (int) config('yak.threads.awake_cap'),
            'personAwakeCap' => (int) config('yak.threads.person_awake_cap'),
            'port' => $hint['port'],
            'coldStartCommand' => $hint['coldStart'],
            'apps' => $this->appsFor($thread, $url),
            'setup' => $this->setupFor($thread, $state),
            'teleportCommand' => $state === 'local_machine' ? (app(TeleportPageState::class)->for($thread, $viewer)['command'] ?: null) : null,
        ];
    }

    /**
     * The apps of the cached manifest, default first; one default app when none is cached or declared. An app
     * whose hostname would not fit a DNS label has no url.
     *
     * @return list<array{name: string, url: ?string, path: string, isDefault: bool, hasApi: bool}>
     */
    private function appsFor(Thread $thread, ?string $url): array
    {
        $apps = $this->devServer->cachedManifest($thread)->apps ?? [new PreviewApp('default', null, '/', true)];
        usort($apps, fn (PreviewApp $left, PreviewApp $right): int => $right->isDefault <=> $left->isDefault);
        $base = $url === null ? null : $this->hosts->hostnameFor($thread);
        $declared = $this->devServer->cachedManifest($thread) ?? ApiRequestRules::storedManifest($thread);
        $withApi = array_filter($declared->apps ?? [], fn (PreviewApp $app): bool => $app->api !== null);

        return array_map(function (PreviewApp $app) use ($base, $withApi): array {
            $appName = $app->isDefault ? null : $app->name;
            $isReachable = $base !== null && PreviewHost::appHostnameFits($base, $appName);

            return [
                'name' => $app->name,
                'url' => $isReachable ? 'https://' . PreviewHost::appHostname($base, $appName) . '/' : null,
                'path' => $app->path,
                'isDefault' => $app->isDefault,
                'hasApi' => $app->api !== null || array_filter($withApi, fn (PreviewApp $candidate): bool => $candidate->name === $app->name || ($candidate->isDefault && $app->isDefault)) !== [],
            ];
        }, $apps);
    }

    /**
     * The latest request the Preview card made of Claude: whether its turn still runs, and whether it
     * ended with the preview file still missing.
     *
     * @return array{intent: ?string, isRunning: bool, endedWithoutManifest: bool}
     */
    public function setupFor(Thread $thread, string $state): array
    {
        $message = ThreadTurnMessage::query()
            ->whereIn('intent', ['add_preview_manifest', 'fix_preview'])
            ->whereHas('taskRun', fn ($runs) => $runs->where('thread_id', $thread->id))
            ->latest('id')
            ->first();

        if ($message === null) {
            return ['intent' => null, 'isRunning' => false, 'endedWithoutManifest' => false];
        }

        $isRunning = ThreadTurns::activeTurn($thread)?->id === $message->task_run_id;

        return [
            'intent' => $message->intent,
            'isRunning' => $isRunning,
            'endedWithoutManifest' => ! $isRunning && $message->intent === 'add_preview_manifest' && $state === 'no_manifest',
        ];
    }

    /**
     * @return 'ready'|'sandbox_asleep'|'waking_sandbox'|'starting_dev_server'|'failing'|'no_manifest'|'invalid_manifest'|'destroyed'|'not_created'|'not_started'|'create_failed'|'closed'|'local_machine'|'waiting_for_slot'
     */
    private function stateFor(Thread $thread): string
    {
        return $this->withAsleep($thread, $this->status->webState($thread, $this->status->for($thread)['state']));
    }

    /**
     * The state of a target as the page of `$page` shows it. An idea works in the hidden workspace, and the repositories
     * it adds are only read, so its page names no app that no checkout has. Any other page keeps the plain state.
     *
     * @return 'ready'|'sandbox_asleep'|'waking_sandbox'|'starting_dev_server'|'failing'|'no_manifest'|'invalid_manifest'|'destroyed'|'not_created'|'not_started'|'create_failed'|'closed'|'local_machine'|'waiting_for_slot'
     */
    private function stateOn(Thread $page, Thread $target): string
    {
        $state = $this->stateFor($target);

        return $page->is_idea && ! $this->devServer->hasApp($target) ? 'no_manifest' : $state;
    }

    /**
     * The preview address of a thread whose columns are already loaded, for list surfaces: it runs no query
     * and never assigns a hostname. `$devServerState` is the thread's batch-read dev server state, if any.
     */
    public function loadedUrlFor(Thread $thread, ?string $devServerState = null): ?string
    {
        if ($thread->preview_hostname === null || ($thread->is_idea && $thread->has_preview_app !== true)) {
            return null;
        }

        return $this->urlFor($thread, $this->withAsleep($thread, $this->status->state($thread, $devServerState)));
    }

    /**
     * @param  'ready'|'sandbox_asleep'|'waking_sandbox'|'starting_dev_server'|'failing'|'no_manifest'|'invalid_manifest'|'destroyed'|'not_created'|'not_started'|'create_failed'|'closed'|'local_machine'|'waiting_for_slot'  $state
     * @return 'ready'|'sandbox_asleep'|'waking_sandbox'|'starting_dev_server'|'failing'|'no_manifest'|'invalid_manifest'|'destroyed'|'not_created'|'not_started'|'create_failed'|'closed'|'local_machine'|'waiting_for_slot'
     */
    private function withAsleep(Thread $thread, string $state): string
    {
        $isAsleep = $thread->isOpen()
            && $thread->owner_side === ThreadOwnerSide::Yak
            && in_array($thread->sandbox_state, [ThreadSandboxState::Paused, ThreadSandboxState::Stopped], true);

        return $isAsleep ? 'sandbox_asleep' : $state;
    }

    /** An asleep sandbox still has an address: opening it wakes the sandbox. */
    private function urlFor(Thread $thread, string $state): ?string
    {
        return in_array($state, ['ready', 'sandbox_asleep', 'waking_sandbox', 'starting_dev_server'], true) ? $this->hosts->urlFor($thread) : null;
    }

    private function canRestore(Thread $thread, ?User $viewer, string $state): bool
    {
        return in_array($state, ['destroyed', 'create_failed'], true) && $thread->hasRepository() && $this->access->canDrive($viewer, $thread);
    }

    /**
     * @param  'ready'|'sandbox_asleep'|'waking_sandbox'|'starting_dev_server'|'failing'|'no_manifest'|'invalid_manifest'|'destroyed'|'not_created'|'not_started'|'create_failed'|'closed'|'local_machine'|'waiting_for_slot'  $state
     * @return array{threadId: string, title: string, kind: string, url: ?string, state: string, canRestore: bool, apps: list<array{name: string, url: ?string, path: string, isDefault: bool}>}
     */
    private function target(Thread $thread, ?User $viewer, string $state): array
    {
        $url = $this->urlFor($thread, $state);

        return [
            'threadId' => $thread->public_id,
            'title' => $thread->title,
            'kind' => $thread->kind->value,
            'url' => $url,
            'state' => $state,
            'canRestore' => $this->canRestore($thread, $viewer, $state),
            'apps' => $this->appsFor($thread, $url),
        ];
    }
}
