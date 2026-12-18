<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\UpdateDeepReviewSettingsRequest;
use App\Http\Resources\DeepReviewSettingsData;
use App\Models\Repository;
use App\Models\User;
use App\Services\DeepReview\DeepReviewSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Settings › PR review: the deep review values every repository starts from, for admins. A repository overrides some of
 * them from its own PR review settings, see {@see self::updateRepository()}.
 */
class PrReviewSettingsController extends Controller
{
    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->isAdmin(), 403);

        return Inertia::render('Settings/PrReview', ['deepReview' => DeepReviewSettingsData::for(null)]);
    }

    public function update(UpdateDeepReviewSettingsRequest $request, DeepReviewSettings $settings): RedirectResponse
    {
        $settings->storeGlobal($request->validated());

        return back()->with('success', 'PR review settings saved.');
    }

    public function reset(Request $request, DeepReviewSettings $settings): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->isAdmin(), 403);

        $settings->storeGlobal([]);

        return back()->with('success', 'PR review settings reset to the defaults.');
    }

    /**
     * Saves exactly the values this repository overrides; what the request leaves out follows the global value again.
     */
    public function updateRepository(UpdateDeepReviewSettingsRequest $request, Repository $repository, DeepReviewSettings $settings): RedirectResponse
    {
        $settings->storeRepository($repository, $request->validated());

        return back()->with('success', 'Review overrides saved.');
    }
}
