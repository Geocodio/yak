<?php

namespace App\Http\Controllers;

use App\Http\Resources\PaletteSearchData;
use App\Services\DocsSearch;
use App\Services\PaletteSearch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PaletteSearchController extends Controller
{
    public function __invoke(Request $request, PaletteSearch $search, DocsSearch $docs): JsonResponse
    {
        $validated = $request->validate(['query' => ['nullable', 'string', 'max:100']]);

        $user = $request->user() ?? abort(401);
        $query = (string) ($validated['query'] ?? '');
        $results = PaletteSearchData::from($search->search($user, $query), $user);

        return response()->json([
            ...$results,
            'gitHubPullRequests' => $search->pullRequestsOnGitHub($user, $query, $results['pullRequests']),
            // Without its index the palette still finds everything else.
            'docs' => rescue(fn (): array => $docs->search($query), []),
        ]);
    }
}
