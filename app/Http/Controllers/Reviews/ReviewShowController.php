<?php

namespace App\Http\Controllers\Reviews;

use App\Http\Controllers\Controller;
use App\Models\PullRequest;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/** One pull request. It opens on GitHub until Yak has its own review page. */
class ReviewShowController extends Controller
{
    public function __invoke(Request $request, string $repoSlug, int $number): Response
    {
        $pullRequest = PullRequest::query()->where('repo', $repoSlug)->where('number', $number)->firstOrFail();

        return Inertia::location($pullRequest->url);
    }
}
