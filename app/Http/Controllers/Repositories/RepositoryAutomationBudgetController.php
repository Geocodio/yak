<?php

namespace App\Http\Controllers\Repositories;

use App\Http\Controllers\Controller;
use App\Models\Repository;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Sets how many pull requests all automations together may have open in a repository. 0 allows none. Owner: handoff
 */
class RepositoryAutomationBudgetController extends Controller
{
    public function __invoke(Request $request, Repository $repository): RedirectResponse
    {
        abort_unless($request->user()?->isAdmin() === true, 403);
        $validated = $request->validate(['automation_pr_budget' => ['required', 'integer', 'min:0', 'max:50']]);

        $repository->forceFill(['automation_pr_budget' => $validated['automation_pr_budget']])->save();

        return back()->with('success', $validated['automation_pr_budget'] === 0 ? 'Automations may not open pull requests here.' : "Automations may have {$validated['automation_pr_budget']} pull requests open here.");
    }
}
