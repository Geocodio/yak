<?php

namespace App\Http\Controllers\Settings;

use App\Enums\ConnectionAccountMode;
use App\Enums\ConnectionAuth;
use App\Enums\ConnectionKind;
use App\Exceptions\ConnectionRefused;
use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureNotDesktopSession;
use App\Jobs\Settings\CheckConnectionToolsJob;
use App\Models\ActionRun;
use App\Models\Connection;
use App\Models\ConnectionCredential;
use App\Models\ThreadConnectionRequest;
use App\Models\User;
use App\Services\Connections\ConnectionAccess;
use App\Services\Connections\ConnectionOAuth;
use App\Services\Connections\ConnectionReadyTurn;
use App\Services\Remote\ActionRuns;
use App\Services\Threads\ThreadPageRevision;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Laravel\Mcp\Client\Exceptions\OAuthException;
use Throwable;

/**
 * OAuth sign-in and sign-out of a connection. The pending sign-in is bound to the session and the person who started it;
 * one started in the Mac app moves to the browser the service sends the person back to.
 */
class ConnectionSignInController extends Controller
{
    private const SESSION_KEY = 'connections.sign-in';

    private const HANDOFF_PREFIX = 'connections.sign-in-handoff:';

    private const HANDOFF_MINUTES = 15;

    public function __construct(private readonly ConnectionOAuth $oauth) {}

    public function start(Request $request, Connection $connection): RedirectResponse
    {
        $viewer = $request->user() ?? abort(401);
        abort_unless($this->maySignIn($viewer, $connection), 403);

        if ($connection->kind === ConnectionKind::Linear) {
            return redirect()->route('auth.linear.redirect');
        }

        abort_unless($connection->auth === ConnectionAuth::Oauth, 422);

        try {
            $response = $this->oauth->begin($connection, $this->localPath($request->query('return')));
        } catch (ConnectionRefused|OAuthException $exception) {
            return redirect()->route('connections.index')->with('error', $connection->name . ' could not start the sign-in: ' . $this->safeSentence($exception));
        }

        $request->session()->put(self::SESSION_KEY, ['connection' => $connection->id, 'user' => $viewer->id]);

        if (EnsureNotDesktopSession::isDesktopSession($request)) {
            $this->handOffToBrowser($request, $response);
        }

        return $response;
    }

    public function callback(Request $request): RedirectResponse
    {
        $viewer = $request->user() ?? abort(401);
        $this->takeOverFromMacApp($request, $viewer);
        $pending = $request->session()->pull(self::SESSION_KEY);
        $connection = is_array($pending) && ($pending['user'] ?? null) === $viewer->id ? Connection::query()->find((int) $pending['connection']) : null;

        if ($connection === null || ! $this->maySignIn($viewer, $connection)) {
            return redirect()->route('connections.index')->with('error', 'That sign-in did not start here. Start it again.');
        }

        try {
            ['token' => $token, 'returnTo' => $returnTo] = $this->oauth->finish($connection);
        } catch (ConnectionRefused|OAuthException $exception) {
            return redirect()->route('connections.index')->with('error', $connection->name . ' did not accept the sign-in: ' . $this->safeSentence($exception));
        }

        ConnectionCredential::query()->updateOrCreate(
            ['connection_id' => $connection->id, 'user_id' => $connection->account_mode === ConnectionAccountMode::Personal ? $viewer->id : null],
            [
                'secret' => ['access_token' => $token->accessToken, 'refresh_token' => $token->refreshToken, 'client_id' => $token->clientId, 'client_secret' => $token->clientSecret],
                'expires_at' => $token->expiresAt === null ? null : now()->setTimestamp($token->expiresAt),
                'broken_at' => null,
            ],
        );

        $this->closeSignInCards($connection, $viewer);

        ActionRuns::startAndDispatch($viewer, CheckConnectionToolsJob::runKind($connection), $viewer, fn (ActionRun $run) => CheckConnectionToolsJob::dispatch($connection->id, $viewer->id, $run->id));

        return redirect($this->localPath($returnTo) ?? route('connections.index', absolute: false))->with('success', 'Signed in to ' . $connection->name . '.');
    }

    public function destroy(Request $request, Connection $connection): RedirectResponse
    {
        $viewer = $request->user() ?? abort(401);
        $isPersonal = $connection->account_mode === ConnectionAccountMode::Personal;
        abort_unless($isPersonal || $viewer->isAdmin(), 403);

        $connection->credentials()->where('user_id', $isPersonal ? $viewer->id : null)->delete();

        return back()->with('success', 'Signed out of ' . $connection->name . '.');
    }

    /**
     * The Mac app opens the service's sign-in page in the browser, so the service sends the person back to the browser's
     * session. The pending sign-in waits under its `state`, which only the service and this person's browser see.
     */
    private function handOffToBrowser(Request $request, RedirectResponse $response): void
    {
        parse_str((string) parse_url($response->getTargetUrl(), PHP_URL_QUERY), $query);
        $state = $query['state'] ?? null;

        if (! is_string($state) || $state === '') {
            return;
        }

        foreach ((array) $request->session()->get('mcp.oauth', []) as $key => $authorization) {
            if (is_array($authorization) && ($authorization['state'] ?? null) === $state) {
                Cache::put(self::HANDOFF_PREFIX . hash('sha256', $state), [
                    'pending' => $request->session()->get(self::SESSION_KEY),
                    'authorizationKey' => 'mcp.oauth.' . $key,
                    'authorization' => $authorization,
                ], now()->addMinutes(self::HANDOFF_MINUTES));

                return;
            }
        }
    }

    /**
     * Puts a sign-in the Mac app started into this session, for the same person only.
     */
    private function takeOverFromMacApp(Request $request, User $viewer): void
    {
        $state = $request->query('state');

        if ($request->session()->has(self::SESSION_KEY) || ! is_string($state) || $state === '') {
            return;
        }

        $key = self::HANDOFF_PREFIX . hash('sha256', $state);
        $handoff = Cache::get($key);

        if (! is_array($handoff) || ($handoff['pending']['user'] ?? null) !== $viewer->id) {
            return;
        }

        Cache::forget($key);

        $request->session()->put(self::SESSION_KEY, $handoff['pending']);
        $request->session()->put($handoff['authorizationKey'], $handoff['authorization']);
    }

    private function maySignIn(User $viewer, Connection $connection): bool
    {
        if ($connection->account_mode === ConnectionAccountMode::Personal && $connection->kind !== ConnectionKind::Linear) {
            return app(ConnectionAccess::class)->mayUse($viewer, $connection);
        }

        return $viewer->isAdmin();
    }

    /**
     * A shared account answers the cards of everybody who waited for it, a personal one only those of its person. Only
     * the sign-in that closes a card goes on with its work, so two sign-ins at the same moment start one turn.
     */
    private function closeSignInCards(Connection $connection, User $viewer): void
    {
        $cards = ThreadConnectionRequest::query()->where('connection_id', $connection->id)->where('kind', 'sign_in')->where('state', 'open')
            ->when($connection->account_mode === ConnectionAccountMode::Personal, fn ($query) => $query->where(fn ($query) => $query->whereNull('user_id')->orWhere('user_id', $viewer->id)))
            ->get();

        foreach ($cards as $card) {
            if (ThreadConnectionRequest::query()->whereKey($card->id)->where('state', 'open')->update(['state' => 'done', 'decided_by_user_id' => $viewer->id]) === 0) {
                continue;
            }

            ThreadPageRevision::bump($card->thread_id);
            app(ConnectionReadyTurn::class)->start($card);
        }
    }

    /**
     * Only a path on this site: a sign-in must not send the person anywhere else.
     */
    private function localPath(mixed $path): ?string
    {
        return is_string($path) && preg_match('#^/(?![/\\\\])[^\x00-\x1f]*$#', $path) === 1 ? $path : null;
    }

    private function safeSentence(Throwable $exception): string
    {
        return $exception instanceof ConnectionRefused ? $exception->getMessage() : 'the server did not follow the sign-in steps.';
    }
}
