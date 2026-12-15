<?php

namespace App\Http\Middleware;

use App\Channels\ChannelRegistry;
use App\Enums\TaskStatus;
use App\Http\Resources\NewThreadData;
use App\Http\Resources\OperationsPanelData;
use App\Http\Resources\SetupData;
use App\Http\Resources\UserActionRunsData;
use App\Http\Resources\VersionData;
use App\Models\ThreadListView;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\NeedsYouCount;
use App\Services\Threads\ThreadList;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /** @var array<string, mixed>|null */
    private ?array $threadList = null;

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    /**
     * A background fetch (events, diff, share) that lands between an action's redirect and the page visit that follows
     * it would age the flashed errors and messages away unseen, so a fetch keeps them for the visit.
     */
    public function handle(Request $request, Closure $next)
    {
        $response = parent::handle($request, $next);

        if (! $request->header('X-Inertia') && $request->header('Sec-Fetch-Mode') === 'cors' && $request->hasSession()) {
            $request->session()->reflash();
        }

        return $response;
    }

    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();
        // The phone's web view shows the conversation only: the drawer's data is never computed for it.
        $isEmbed = Auth::getDefaultDriver() === 'app-embed';
        $threadList = fn (): ?array => $user instanceof User ? $this->threadList ??= ThreadList::for($user) : null;

        return [
            ...parent::share($request),
            // The signed-in person's recent settings actions by kind ("Checking…", "Connecting…"); null while there are none.
            // A closure, so JSON requests through this middleware never read them.
            'userActionRuns' => fn (): ?array => ! $isEmbed && $user instanceof User ? (UserActionRunsData::for($user) ?: null) : null,
            'auth' => [
                'user' => $user === null ? null : [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'initials' => $user->initials(),
                    'isAdmin' => $user->isAdmin(),
                ],
            ],
            'flash' => function () use ($request) {
                $success = $request->session()->get('success');
                $error = $request->session()->get('error');

                return [
                    'success' => $success,
                    'error' => $error,
                    'link' => $request->session()->get('flashLink'),
                    'connectedAccount' => $request->session()->get('connectedAccount'),
                    ...($request->session()->has('claudeAccountRunKind') ? ['claudeAccountRunKind' => $request->session()->get('claudeAccountRunKind')] : []),
                    'startedThreadId' => $request->session()->get('startedThreadId'),
                    ...($request->session()->has('startedRunId') ? ['startedRunId' => $request->session()->get('startedRunId')] : []),
                    'id' => ($success !== null || $error !== null) ? (string) Str::uuid() : null,
                ];
            },
            'embed' => $isEmbed ? ['bridge' => 1] : null,
            // Present, and true, only while the web view belongs to a Mac token: pages leave out the controls that add access.
            ...(EnsureNotDesktopSession::isDesktopSession($request) ? ['isDesktopSession' => true] : []),
            'threadList' => $isEmbed ? null : fn (): ?array => $user instanceof User ? [...($threadList() ?? []), 'views' => ThreadListView::listFor($user)] : null,
            // Loaded by a partial reload when the new-thread dialog opens.
            'newThread' => Inertia::optional(fn (): array => NewThreadData::for($user)),
            'nav' => fn () => $isEmbed ? null : [
                'activeTaskCount' => $user === null ? 0 : YakTask::query()->whereIn('status', TaskStatus::activeValues())->count(),
                'needsYouCount' => $user instanceof User ? NeedsYouCount::for($user, $threadList()['needsYouCount'] ?? null) : 0,
            ],
            'operationsPanel' => fn () => ! $isEmbed && $user instanceof User && $request->is('repos', 'repos/*', 'deployments', 'deployments/*', 'pr-reviews', 'pr-reviews/*', 'observations', 'observations/*', 'automations', 'automations/*')
                ? OperationsPanelData::for()
                : null,
            'setup' => fn () => ! $isEmbed && $user instanceof User ? SetupData::for($user) : null,
            'version' => fn (): ?array => ! $isEmbed && $user instanceof User ? VersionData::current() : null,
            'docs' => ['baseUrl' => (string) config('docs.base_url')],
            // The address to forward email to, shown wherever tasks start; null while the email channel is off.
            'emailToYakAddress' => fn () => app(ChannelRegistry::class)->for('email')?->enabled() === true
                ? (string) config('yak.channels.email.inbound_address')
                : null,
            'attachmentLimits' => [
                'maxFiles' => (int) config('yak.attachments.max_files'),
                'maxFileBytes' => (int) config('yak.attachments.max_file_kb') * 1024,
            ],
        ];
    }
}
