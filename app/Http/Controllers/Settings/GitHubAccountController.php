<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Jobs\RevokeGitHubGrantJob;
use App\Jobs\Settings\ConnectGitHubAccountJob;
use App\Models\ActionRun;
use App\Models\User;
use App\Services\Remote\ActionRuns;
use App\Services\Ssh\GitHubKeyDirectory;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\AbstractProvider;

class GitHubAccountController extends Controller
{
    private const RETURN_SESSION_KEY = 'github_link_return';

    public static function connectUrl(?string $returnTo = null): string
    {
        return route('settings.github.connect', $returnTo === null ? [] : ['return' => $returnTo]);
    }

    public function connect(Request $request): RedirectResponse
    {
        $returnTo = $request->query('return');

        $request->session()->put(
            self::RETURN_SESSION_KEY,
            is_string($returnTo) && $this->isLocalPath($returnTo) ? $returnTo : route('profile.edit'),
        );

        /** @var AbstractProvider $driver */
        $driver = Socialite::driver('github');

        return $driver->setScopes([])->redirect();
    }

    public function callback(Request $request): RedirectResponse
    {
        $destination = $this->pullReturnPath($request);

        if ($request->filled('error')) {
            return redirect($destination)->withErrors(['github' => 'error=' . $request->string('error')]);
        }

        // Socialite keeps the state in the session; it is checked here and only the code exchange runs in the job.
        $expectedState = (string) $request->session()->pull('state', '');

        if ($expectedState === '' || ! hash_equals($expectedState, (string) $request->input('state'))) {
            return redirect($destination)->withErrors(['github' => 'error=invalid_state']);
        }

        $code = (string) $request->input('code', '');

        if ($code === '') {
            return redirect($destination)->withErrors(['github' => 'error=invalid_state']);
        }

        $user = $this->authenticatedUser();
        ActionRuns::startAndDispatch($user, ConnectGitHubAccountJob::RUN_KIND, $user, fn (ActionRun $run) => ConnectGitHubAccountJob::dispatch($code, $user->id, $run->id));

        return redirect($destination);
    }

    public function disconnect(GitHubKeyDirectory $keyDirectory): RedirectResponse
    {
        $user = $this->authenticatedUser();
        // The same lock a token refresh holds, so a refresh in flight cannot store a new token after the columns are cleared.
        try {
            [$accessToken, $refreshToken] = Cache::lock("github-user-token:{$user->id}", 30)->block(10, function () use ($user): array {
                $user->refresh();
                $tokens = [$user->github_access_token, $user->github_refresh_token];

                $user->forceFill([
                    'github_id' => null,
                    'github_login' => null,
                    'github_linked_at' => null,
                    'github_access_token' => null,
                    'github_refresh_token' => null,
                    'github_access_token_expires_at' => null,
                    'github_refresh_token_expires_at' => null,
                ])->save();

                return $tokens;
            });
        } catch (LockTimeoutException) {
            return redirect()->route('profile.edit')->with('error', 'GitHub is busy right now. Try again in a moment.');
        }

        $keyDirectory->revoke($user);

        if ($accessToken !== null) {
            RevokeGitHubGrantJob::dispatch($user->id, $accessToken, $refreshToken);
        }

        return redirect()->route('profile.edit')->with('success', 'GitHub disconnected.');
    }

    private function pullReturnPath(Request $request): string
    {
        $stored = $request->session()->pull(self::RETURN_SESSION_KEY);

        return is_string($stored) && ($this->isLocalPath($stored) || $stored === route('profile.edit'))
            ? $stored
            : route('profile.edit');
    }

    /**
     * A single-slash path with no backslash, whitespace or control characters,
     * before or after percent-decoding, and no scheme or host.
     */
    private function isLocalPath(string $path): bool
    {
        $decoded = rawurldecode($path);

        foreach ([$path, $decoded] as $candidate) {
            if (! str_starts_with($candidate, '/') || str_starts_with($candidate, '//') || preg_match('/[\s\x00-\x1f\x7f\\\\]/', $candidate) === 1) {
                return false;
            }
        }

        $parts = parse_url($path);

        return $parts !== false && ! isset($parts['scheme']) && ! isset($parts['host']);
    }

    private function authenticatedUser(): User
    {
        $user = Auth::user();

        abort_unless($user instanceof User, 401);

        return $user;
    }
}
