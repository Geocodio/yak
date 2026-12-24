<?php

namespace App\Http\Controllers\Repositories;

use App\Http\Controllers\Controller;
use App\Services\Repositories\InstallationRepositories;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * "Check again" on the add page, for a person who just chose on GitHub which of their repositories Yak may use. The page
 * that follows shows the last list while a queued job asks GitHub.
 */
class GitHubAccountsCheckController extends Controller
{
    public function __invoke(Request $request, InstallationRepositories $installation): RedirectResponse
    {
        $installation->forget($request->user() ?? abort(401));

        return back();
    }
}
