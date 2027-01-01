<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\UpdateAutomationTeamSettingsRequest;
use App\Models\DigestPreference;
use App\Models\Repository;
use App\Models\User;
use App\Services\Automations\Guardrails;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The limits that automations follow and the digest of the viewer. The limits and the budgets of pull requests are for admins; the digest is for everybody.
 */
class AutomationTeamSettingsController extends Controller
{
    public function show(Request $request, Guardrails $guardrails): Response
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        $isAdmin = $user->isAdmin();
        $digest = DigestPreference::query()->where('user_id', $user->id)->first() ?? new DigestPreference;

        return Inertia::render('Settings/Automations', [
            'canEditTeam' => $isAdmin,
            'guardrails' => ['defaults' => $guardrails->defaults(), 'ceilings' => $guardrails->ceilings(), 'shipped' => ['defaults' => Guardrails::DEFAULTS, 'ceilings' => Guardrails::CEILINGS]],
            'repositories' => $isAdmin
                ? Repository::query()->where('is_active', true)->selectable()->orderBy('slug')->get(['slug', 'automation_pr_budget'])->map(fn (Repository $repository): array => ['slug' => $repository->slug, 'prBudget' => $repository->automation_pr_budget])->all()
                : [],
            'digest' => ['isEnabled' => $digest->isSent(), 'sendAt' => $digest->send_at, 'channel' => $digest->channel === 'email' ? 'email' : 'slack', 'timezone' => $digest->timezone],
        ]);
    }

    public function update(UpdateAutomationTeamSettingsRequest $request, Guardrails $guardrails): RedirectResponse
    {
        $guardrails->saveTeam($request->array('defaults'), $request->array('ceilings'));

        return back()->with('success', 'Limits saved.');
    }
}
