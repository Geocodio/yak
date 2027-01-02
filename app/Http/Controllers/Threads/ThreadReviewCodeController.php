<?php

namespace App\Http\Controllers\Threads;

use App\Http\Controllers\Controller;
use App\Http\Resources\ThreadReviewFindingsData;
use App\Http\Resources\ThreadReviewRangeData;
use App\Models\Thread;
use App\Services\Threads\ThreadReviews;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * What the Review tab needs to show a pull request's review beside its code: the findings that count, and the commits pushed
 * since the review. The findings read the database; the range is a cached read that a queued job fills from GitHub.
 *
 * @phpstan-import-type ReviewRow from ThreadReviews
 */
class ThreadReviewCodeController extends Controller
{
    public function findings(Request $request, Thread $thread, int $number, ThreadReviews $reviews): JsonResponse
    {
        $row = $this->row($request, $thread, $number, $reviews);

        return response()->json(ThreadReviewFindingsData::for($row['pullRequest']['url'], $reviews->findingsThatCount($row['pullRequest']['url'])));
    }

    public function range(Request $request, Thread $thread, int $number, ThreadReviews $reviews): JsonResponse
    {
        return response()->json(ThreadReviewRangeData::for($thread, $this->row($request, $thread, $number, $reviews)));
    }

    /**
     * @return ReviewRow
     */
    private function row(Request $request, Thread $thread, int $number, ThreadReviews $reviews): array
    {
        // A hidden thread answers exactly like a missing one, and so does a pull request the thread does not hold.
        abort_unless(Gate::allows('view', $thread), 404);

        $repo = $request->query('repo');
        abort_unless($repo === null || is_string($repo), 404);

        return $reviews->rowFor($thread, $number, $repo) ?? abort(404);
    }
}
