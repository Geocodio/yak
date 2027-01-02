<?php

namespace App\Http\Middleware;

use App\Channels\ChannelRegistry;
use App\Enums\TaskStatus;
use App\Http\Resources\ChangelogPopoutData;
use App\Http\Resources\LookData;
use App\Http\Resources\NewThreadData;
use App\Http\Resources\OperationsPanelData;
use App\Http\Resources\RepositoryAccessData;
use App\Http\Resources\ReviewListData;
use App\Http\Resources\SetupData;
use App\Http\Resources\UserActionRunsData;
use App\Http\Resources\VersionData;
use App\Models\LinearOauthConnection;
use App\Models\Thread;
use App\Models\ThreadListView;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Automations\AutomationDigest;
use App\Services\DeployDrain;
use App\Services\Linear\LinearTickets;
use App\Services\Threads\NeedsYouCount;
use App\Services\Threads\ThreadIdeas;
use App\Services\Threads\ThreadList;
use App\Support\Changelog\Changelog;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /** The pages in the list of Settings, whose rows show live counts, and the pages that the phone's drawer lists above them. */
    private const PAGES_WITH_COUNTS = [
        'settings/*', 'prompts', 'prompts/*', 'skills', 'channels', 'repos', 'repos/*', 'pr-reviews', 'pr-reviews/*', 'deployments', 'deployments/*',
        'analytics', 'costs', 'usage', 'health', 'system', 'system/*', 'threads/log', 'reviews', 'ideas', 'automations', 'automations/*', 'observations', 'observations/open',
    ];

    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /** Sent by a visit that opens a thread from another page: the browser keeps the sidebar it has, which is live. */
    public const string KEEPS_SIDEBAR_HEADER = 'X-Yak-Keeps-Sidebar';

    /** @var array<string, mixed>|null */
    private ?array $threadList = null;

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    /**
     * A background fetch (events, diff, share) that lands between an action's redirect and the page visit that follows
     * it would age the flashed errors and messages away unseen, so a fetch keeps them for the visit. So does a page that
     * the browser loads ahead of a click.
     */
    public function handle(Request $request, Closure $next)
    {
        // The preview proxy's auth calls copy the visitor's headers; an Inertia visit to an app under preview must not
        // turn Yak's internal answer into a "reload at /internal/…" that sends the visitor there.
        if ($request->is('internal/*')) {
            return $next($request);
        }

        $response = parent::handle($request, $next);

        $isFetch = ! $request->header('X-Inertia') && $request->header('Sec-Fetch-Mode') === 'cors';

        if (($isFetch || self::isLoadedAhead($request)) && $request->hasSession()) {
            $request->session()->reflash();
        }

        return $response;
    }

    /**
     * A new release normally makes an open page reload. The visit that brings the result of a form back to the same page
     * must not: the reload would lose the result, and a page with an unsaved draft blocks it. The page keeps its version
     * for that one answer, so its next visit reloads.
     */
    public function version(Request $request): ?string
    {
        $isFormResult = $request->hasSession()
            && $request->session()->get('_flash.old', []) !== []
            && $request->header('Referer') === $request->fullUrl();

        return ($isFormResult ? $request->header('X-Inertia-Version') : null) ?? parent::version($request);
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
        $threadList = fn (): ?array => $user instanceof User ? $this->threadList ??= ThreadList::for($user, withSidebarExtras: true) : null;
        // The list costs more than the thread itself, so opening a thread does not wait for it. Every other answer has it.
        $isSidebarSent = ! ($request->hasHeader(self::KEEPS_SIDEBAR_HEADER) && $request->routeIs('threads.show'));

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
                if (self::isLoadedAhead($request)) {
                    return ['success' => null, 'error' => null, 'link' => null, 'connectedAccount' => null, 'id' => null];
                }

                $success = $request->session()->get('success');
                $error = $request->session()->get('error');

                return [
                    'success' => $success,
                    'error' => $error,
                    'link' => $request->session()->get('flashLink'),
                    // The address that takes the change back, posted when the person presses Undo in the message.
                    ...($request->session()->has('flashUndo') ? ['undo' => $request->session()->get('flashUndo')] : []),
                    'connectedAccount' => $request->session()->get('connectedAccount'),
                    ...($request->session()->has('claudeAccountRunKind') ? ['claudeAccountRunKind' => $request->session()->get('claudeAccountRunKind')] : []),
                    ...($request->session()->has('startedRunId') ? ['startedRunId' => $request->session()->get('startedRunId')] : []),
                    ...($request->session()->has('callUrl') ? ['callUrl' => $request->session()->get('callUrl')] : []),
                    'id' => ($success !== null || $error !== null) ? (string) Str::uuid() : null,
                ];
            },
            'embed' => $isEmbed ? ['bridge' => 1] : null,
            // Present, and true, only while the web view belongs to a Mac token: pages leave out the controls that add access.
            ...(EnsureNotDesktopSession::isDesktopSession($request) ? ['isDesktopSession' => true] : []),
            // Present, and true, only on a full page load in a Mac browser of a person with the Mac app: the page offers to open there.
            ...(! $isEmbed && $user instanceof User && self::mayOfferMacApp($request) && $user->hasMacDevice() ? ['hasMacApp' => true] : []),
            // Present only while the person's look is not the default; `?look=classic` in any address leaves it out.
            ...(! $isEmbed && $user instanceof User && $request->query('look') !== 'classic' && ! $user->currentLook()->isDefault()
                ? ['look' => LookData::from($user->currentLook())]
                : []),
            'threadList' => $isEmbed ? null : Inertia::once(fn (): ?array => $user instanceof User ? [...($threadList() ?? []), 'views' => ThreadListView::listFor($user)] : null)->fresh($isSidebarSent),
            // Loaded by a partial reload when access or an account arrives; the dialog itself reads `threads.new.form`.
            'newThread' => Inertia::optional(fn (): array => [...NewThreadData::for($user), 'hasLinear' => LinearOauthConnection::active() !== null]),
            'nav' => $isEmbed ? null : Inertia::once(fn (): array => [
                'activeTaskCount' => $user === null ? 0 : YakTask::query()->whereIn('status', TaskStatus::activeValues())->count(),
                'needsYouCount' => $user instanceof User ? NeedsYouCount::for($user, $threadList()['needsYouCount'] ?? null) : 0,
                // Present, and true, only for a person with a list of Linear tickets: the phone's drawer links to it.
                ...($user instanceof User && app(LinearTickets::class)->isOffered($user) ? ['hasLinearTickets' => true] : []),
            ])->fresh($isSidebarSent),
            ...(! $isEmbed && $user instanceof User ? self::waitingCount($request, 'reviewCount', static fn (): int => ReviewListData::countFor($user)) : []),
            ...(! $isEmbed && $user instanceof User ? self::waitingCount($request, 'automationCount', static fn (): int => app(AutomationDigest::class)->needsYouCount($user)) : []),
            'operationsPanel' => fn () => ! $isEmbed && $user instanceof User && $request->is(...self::PAGES_WITH_COUNTS)
                ? OperationsPanelData::for($user)
                : null,
            'setup' => fn () => ! $isEmbed && $user instanceof User ? SetupData::for($user) : null,
            'repositoryAccess' => fn (): ?array => ! $isEmbed && $user instanceof User ? RepositoryAccessData::for($user) : null,
            'version' => fn (): ?array => ! $isEmbed && $user instanceof User ? VersionData::current() : null,
            // Present, and true, only for a signed-in person outside an embed: the yak, its questions in the palette and the conversation behind the page.
            ...(! $isEmbed && $user instanceof User ? ['hasAsk' => true] : []),
            // Present, and true, only while the newest changelog entry is one this person has not seen.
            ...(! $isEmbed && $user instanceof User && ! $request->hasHeader('X-Inertia-Partial-Data') && self::hasUnreadChangelog($user)
                ? ['changelogUnread' => true, ...self::changelogPopout($user)]
                : []),
            // Present, and true, only while the day came that this person let an idea rest until. Only a page load asks for it.
            ...(! $isEmbed && $user instanceof User && $request->isMethod('GET') && ! $request->expectsJson() && ! $request->hasHeader('X-Inertia-Partial-Data') && app(ThreadIdeas::class)->hasAwakeFor($user, $request->routeIs('threads.show') && $request->route('thread') instanceof Thread ? $request->route('thread') : null) ? ['hasAwakeIdea' => true] : []),
            // Set while a deploy drains the queues, so every page can say that new work waits.
            'yakUpdate' => fn (): ?array => ! $isEmbed && $user instanceof User ? DeployDrain::forPage() : null,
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

    /**
     * How much waits for the person behind an item of the navigation, such as Reviews. A page load leaves the key out while
     * nothing waits; a reload that asks for it always gets it, so the number can go away.
     *
     * @param  Closure(): int  $read
     * @return array<string, int>
     */
    private static function waitingCount(Request $request, string $key, Closure $read): array
    {
        $partial = $request->header('X-Inertia-Partial-Data');
        $isAsked = $partial !== null && in_array($key, explode(',', $partial), true);
        // An image or a file passes through here too: only a visit or a document that a browser asks for shows the number.
        $isPageLoad = $partial === null && $request->isMethod('GET') && ! $request->expectsJson()
            && ($request->hasHeader('X-Inertia') || str_contains((string) $request->header('Accept'), 'text/html'));

        if (! $isAsked && ! $isPageLoad) {
            return [];
        }

        $count = $read();

        return $count > 0 || $isAsked ? [$key => $count] : [];
    }

    /**
     * The newest unseen feature for the popout, under its own key; empty when there is none.
     *
     * @return array{changelogPopout?: array{title: string, lineHtml: string, imageUrl: string|null, moreCount: int, releasedAt: string}}
     */
    private static function changelogPopout(User $user): array
    {
        $features = rescue(fn () => Changelog::unseenFeatures(Changelog::baselineFor($user)), null, true);

        return $features === null || $features->isEmpty() ? [] : ['changelogPopout' => ChangelogPopoutData::from($features)];
    }

    /**
     * A first load of a page in a browser on a Mac: an Inertia visit stays where it is, and the Mac app's own window never offers itself.
     */
    private static function mayOfferMacApp(Request $request): bool
    {
        $userAgent = (string) $request->userAgent();

        return $request->isMethod('GET')
            && ! $request->hasHeader('X-Inertia')
            && str_contains($userAgent, 'Macintosh')
            && ! str_contains($userAgent, ' YakDesktop/')
            && ! EnsureNotDesktopSession::isDesktopSession($request);
    }

    /** A page the browser asks for before the person clicks; they may never open it. */
    private static function isLoadedAhead(Request $request): bool
    {
        return $request->header('Purpose') === 'prefetch';
    }

    private static function hasUnreadChangelog(User $user): bool
    {
        // A changelog failure must never take down the shell.
        $newest = rescue(fn () => Changelog::latestReleasedAt(), null, true);

        if ($newest === null) {
            return false;
        }

        return $user->changelog_seen_at === null
            ? $newest->greaterThanOrEqualTo(now()->subDays(7))
            : $newest->greaterThan($user->changelog_seen_at);
    }
}
