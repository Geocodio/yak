<?php

namespace App\Http\Controllers\Reviews;

use App\Http\Controllers\Controller;
use App\Http\Resources\ThreadLinearIssuesData;
use App\Models\LinearOauthConnection;
use App\Models\User;
use App\Services\Linear\LinearTickets;
use App\Services\Remote\RemoteAudience;
use App\Services\Remote\RemoteRead;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Finds the Linear issue to link to a pull request, by its name or by words in it.
 */
class ReviewIssueSearchController extends Controller
{
    public function __invoke(Request $request, string $repoSlug, int $number): JsonResponse
    {
        [$user] = ReviewController::resolve($request, $repoSlug);
        abort_if(LinearOauthConnection::active() === null || ! app(LinearTickets::class)->isOpenTo($user), 404);
        $query = trim((string) $request->query('q'));

        if ($query === '') {
            return response()->json(['state' => 'ready', 'data' => [], 'updatedAt' => null, 'error' => null]);
        }

        $key = "review-issue-search:{$user->id}:" . md5(mb_strtolower($query));
        $userId = $user->id;
        $fetch = static fn (): array => ThreadLinearIssuesData::search($query, User::query()->findOrFail($userId));
        $audience = RemoteAudience::forUser($user, ['issueSearch']);
        $fetched = RemoteRead::read($key, 60, $fetch, $audience);

        if ($request->boolean('retry') && $fetched['state'] === 'unreachable') {
            RemoteRead::retry($key, $fetched);
            $fetched = RemoteRead::read($key, 60, $fetch, $audience);
        }

        return response()->json($fetched);
    }
}
