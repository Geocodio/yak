<?php

namespace App\Http\Controllers\Repositories;

use App\Http\Controllers\Controller;
use App\Services\Repositories\InstallationRepositories;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class GitHubRepoSearchController extends Controller
{
    public function __invoke(Request $request, InstallationRepositories $installation): JsonResponse
    {
        $query = strtolower($request->string('q')->toString());

        [$repos, $error] = $installation->fetch();

        $available = $installation->addable($repos);

        if ($query !== '') {
            $available = array_filter(
                $available,
                fn (array $repo): bool => str_contains(strtolower($repo['name']), $query)
                    || str_contains(strtolower($repo['fullName']), $query),
            );
        }

        // `error` lets a caller tell "GitHub is unreachable" from "nothing matched".
        return response()->json([
            'repos' => array_slice(array_values($available), 0, 50),
            'error' => $error,
        ]);
    }
}
