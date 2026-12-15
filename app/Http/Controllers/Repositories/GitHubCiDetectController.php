<?php

namespace App\Http\Controllers\Repositories;

use App\Http\Controllers\Controller;
use App\Services\Repositories\InstallationRepositories;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class GitHubCiDetectController extends Controller
{
    /**
     * Detects which CI system a GitHub repository uses, for the add page to pre-select once a repository is picked.
     */
    public function __invoke(Request $request, InstallationRepositories $installation): JsonResponse
    {
        return response()->json(['ciSystem' => $installation->detectCiSystem($request->string('full_name')->toString())]);
    }
}
