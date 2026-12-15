<?php

namespace App\Http\Controllers\Auth;

use App\Channels\Linear\OAuthService as LinearOAuthService;
use App\Http\Controllers\Controller;
use App\Jobs\Settings\ConnectLinearJob;
use App\Models\ActionRun;
use App\Services\Remote\ActionRuns;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class LinearOAuthController extends Controller
{
    private const SESSION_STATE_KEY = 'linear_oauth_state';

    public function redirect(Request $request, LinearOAuthService $service): RedirectResponse
    {
        if (! config('yak.channels.linear.oauth_client_id')) {
            abort(503, 'Linear OAuth client is not configured.');
        }

        $state = Str::random(40);
        $request->session()->put(self::SESSION_STATE_KEY, $state);

        return redirect()->away($service->authorizeUrl($state));
    }

    public function callback(Request $request): RedirectResponse
    {
        $expectedState = (string) $request->session()->pull(self::SESSION_STATE_KEY, '');
        $providedState = (string) $request->query('state', '');

        if ($expectedState === '' || ! hash_equals($expectedState, $providedState)) {
            abort(403, 'Linear OAuth state mismatch.');
        }

        if ($error = $request->query('error')) {
            return redirect()->route('settings.linear')
                ->with('error', 'Linear authorization failed: ' . $error);
        }

        $code = (string) $request->query('code', '');
        if ($code === '') {
            return redirect()->route('settings.linear')
                ->with('error', 'Linear returned no authorization code.');
        }

        $user = $request->user();

        if ($user === null) {
            abort(401);
        }

        ActionRuns::startAndDispatch($user, ConnectLinearJob::RUN_KIND, $user, fn (ActionRun $run) => ConnectLinearJob::dispatch($code, $user->id, $run->id));

        return redirect()->route('settings.linear');
    }
}
