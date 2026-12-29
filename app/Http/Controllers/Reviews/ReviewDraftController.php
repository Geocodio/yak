<?php

namespace App\Http\Controllers\Reviews;

use App\Http\Controllers\Controller;
use App\Http\Requests\Reviews\MarkFilesViewedRequest;
use App\Http\Requests\Reviews\SaveReviewCommentRequest;
use App\Http\Resources\ReviewPageData;
use App\Models\Repository;
use App\Models\ReviewDraft;
use App\Models\User;
use App\Services\Reviews\ReviewDrafts;
use App\Services\Reviews\ReviewPlace;
use App\Services\Reviews\ReviewReads;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * What a person writes and marks before they send their review. Yak stores it at once and a job brings it to GitHub.
 * Every answer is the whole draft, in the shape of the page's `draft` prop.
 */
class ReviewDraftController extends Controller
{
    public function saveComment(SaveReviewCommentRequest $request, string $repoSlug, int $number, string $comment): JsonResponse
    {
        [$user, $repository] = ReviewController::resolve($request, $repoSlug);
        /** @var array{place: string, start_line?: int|null, head_sha?: string|null, page_sha?: string|null, body: string, quote?: string|null} $input */
        $input = $request->validated();
        // An author's comments on their own pull request are for them and for Yak, not for GitHub.
        $isKept = $request->boolean('is_kept') || ReviewPlace::parse($input['place'])?->kind !== 'code' || (ReviewReads::knownPull($user, $repository, $number)['isAuthor'] ?? false);
        $draft = ReviewDrafts::open($user, $repository, $number);

        ReviewDrafts::saveComment($draft, $comment, $input['place'], $input['start_line'] ?? null, $input['head_sha'] ?? null, $input['body'], $input['quote'] ?? null, $isKept, $input['page_sha'] ?? null);

        return self::answer($user, $repository, $draft);
    }

    public function deleteComment(Request $request, string $repoSlug, int $number, string $comment): JsonResponse
    {
        [$user, $repository] = ReviewController::resolve($request, $repoSlug);
        $draft = ReviewDrafts::open($user, $repository, $number);

        ReviewDrafts::deleteComment($draft, $comment);

        return self::answer($user, $repository, $draft);
    }

    public function markViewed(MarkFilesViewedRequest $request, string $repoSlug, int $number): JsonResponse
    {
        [$user, $repository] = ReviewController::resolve($request, $repoSlug);
        $draft = ReviewDrafts::open($user, $repository, $number);
        /** @var list<string> $paths */
        $paths = $request->validated('paths');

        ReviewDrafts::setViewed($draft, $paths, $request->boolean('is_viewed'));

        return self::answer($user, $repository, $draft->refresh());
    }

    private static function answer(User $user, Repository $repository, ReviewDraft $draft): JsonResponse
    {
        return response()->json(ReviewPageData::draft($user, $repository, $draft->number, $draft));
    }
}
