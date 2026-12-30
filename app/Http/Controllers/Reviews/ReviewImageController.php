<?php

namespace App\Http\Controllers\Reviews;

use App\Http\Controllers\Controller;
use App\Services\Repositories\PullRequestImages;
use App\Services\Reviews\ReviewReads;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * An image in the description or a comment of the pull request on the review page. Only text the page already read for
 * this person counts, so no other upload can be asked for.
 */
class ReviewImageController extends Controller
{
    public function __invoke(Request $request, string $repoSlug, int $number, string $asset, PullRequestImages $images): Response
    {
        [$user, $repository] = ReviewController::resolve($request, $repoSlug);
        $pull = ReviewReads::knownPull($user, $repository, $number) ?? abort(404);
        $texts = [$pull['body'], ...array_merge(...array_map(fn (array $thread): array => array_column($thread['comments'], 'body'), $pull['threads']))];
        $text = array_find($texts, fn (string $text): bool => str_contains($text, $asset)) ?? abort(404);

        try {
            return $images->stream('review:' . sha1($text), $asset, $text, $repository->github_full_name, isTimeBounded: true);
        } catch (ConnectionException) {
            abort(503, 'GitHub did not answer in time.');
        }
    }
}
