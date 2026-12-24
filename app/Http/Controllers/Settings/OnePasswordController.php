<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Jobs\Settings\CheckOnePasswordVaultJob;
use App\Models\ActionRun;
use App\Models\OnePasswordVault;
use App\Models\User;
use App\Services\Remote\ActionRuns;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The 1Password vault a person lets Yak ask for keys from.
 */
class OnePasswordController extends Controller
{
    public function index(Request $request): Response
    {
        $vault = OnePasswordVault::query()->where('user_id', $this->user($request)->id)->first();

        return Inertia::render('Settings/OnePassword', [
            'vault' => $vault === null || $vault->vault_id === null ? null : [
                'name' => (string) $vault->name,
                'itemsCount' => (int) $vault->items_count,
                'checkedAt' => $vault->checked_at?->toIso8601String(),
                'isBroken' => $vault->broken_at !== null,
            ],
            'docsUrl' => config('docs.base_url') . config('docs.anchors.keys'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $this->user($request);
        $token = $request->validate(['token' => ['required', 'string', 'max:4096', 'regex:/^\s*ops_[A-Za-z0-9+\/=_-]{20,}\s*$/']], ['token.regex' => 'This is not a service account token. It starts with ops_.'])['token'];

        OnePasswordVault::query()->updateOrCreate(['user_id' => $user->id], ['token' => trim($token), 'vault_id' => null, 'name' => null, 'items_count' => null, 'checked_at' => null, 'broken_at' => null]);
        // A check of the token before this one must not answer for the new one.
        ActionRuns::latest($user, CheckOnePasswordVaultJob::RUN_KIND)?->fail('Replaced by a new token.');

        return $this->startCheck($user);
    }

    public function check(Request $request): RedirectResponse
    {
        $user = $this->user($request);
        abort_unless(OnePasswordVault::query()->where('user_id', $user->id)->exists(), 404);

        return $this->startCheck($user);
    }

    public function destroy(Request $request): RedirectResponse
    {
        OnePasswordVault::query()->where('user_id', $this->user($request)->id)->delete();

        return back()->with('success', 'Yak forgot your 1Password token.');
    }

    private function startCheck(User $user): RedirectResponse
    {
        ActionRuns::startAndDispatch($user, CheckOnePasswordVaultJob::RUN_KIND, $user, fn (ActionRun $run) => CheckOnePasswordVaultJob::dispatch($user->id, $run->id));

        return back();
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
