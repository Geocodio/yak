<?php

namespace App\Http\Controllers;

use App\Http\Requests\Reviews\AddReviewCommentRequest;
use App\Http\Requests\Reviews\AskReviewQuestionRequest;
use App\Http\Requests\Reviews\ReviewPlaceRequest;
use App\Http\Resources\ActionRunData;
use App\Http\Resources\ReviewQuestionData;
use App\Jobs\Reviews\AddReviewCommentJob;
use App\Models\ActionRun;
use App\Models\AskMessage;
use App\Models\User;
use App\Services\Remote\ActionRuns;
use App\Services\Reviews\ReviewQuestions;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;

/**
 * A person's questions about one pull request, and the comments they make from them. Every read starts at the signed-in
 * person, so the questions of somebody else do not exist here, for an admin too. Nothing here waits for Claude or GitHub.
 */
class ReviewQuestionController extends Controller
{
    public function index(ReviewPlaceRequest $request, #[CurrentUser] User $person): JsonResponse
    {
        $questions = $person->reviewQuestions()->where('review_repository_id', $request->repository()->id)->where('review_number', $request->number())->oldest('id')->get();

        return response()->json(['questions' => $questions->map(fn (AskMessage $question): array => ReviewQuestionData::from($question))->values()])
            ->header('Cache-Control', 'no-store, private');
    }

    public function store(AskReviewQuestionRequest $request, #[CurrentUser] User $person, ReviewQuestions $questions): JsonResponse
    {
        $question = $questions->ask($person, $request->repository(), $request->number(), $request->string('place')->toString(), $request->validated('quote'), $request->string('question')->toString(), $request->string('send_key')->toString(), $request->filled('instead_of') ? $request->integer('instead_of') : null);

        return response()->json(['question' => ReviewQuestionData::from($question)], 201);
    }

    public function comment(AddReviewCommentRequest $request, #[CurrentUser] User $person): JsonResponse
    {
        $repository = $request->repository();
        $body = $request->string('body')->toString();
        $place = $request->string('place')->toString();
        $kind = "review-comment:{$request->number()}:{$person->id}:" . substr(sha1("{$place}\0{$body}"), 0, 12);
        $run = ActionRuns::startAndDispatch($repository, $kind, $person, fn (ActionRun $run) => AddReviewCommentJob::dispatch($run->id, $person->id, $repository->id, $request->number(), $place, $request->validated('quote'), $body));

        return response()->json(['run' => ActionRunData::for($run)], 202);
    }

    public function commentState(ReviewPlaceRequest $request, #[CurrentUser] User $person): JsonResponse
    {
        $run = ActionRun::query()->where('subject_type', $request->repository()->getMorphClass())->where('subject_id', $request->repository()->id)
            ->where('started_by_user_id', $person->id)->findOrFail((int) $request->route('run'));

        return response()->json(['run' => ActionRunData::for($run)]);
    }
}
