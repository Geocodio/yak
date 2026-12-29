<?php

namespace App\Http\Controllers;

use App\Http\Requests\Reviews\AskReviewQuestionRequest;
use App\Http\Requests\Reviews\ReviewPlaceRequest;
use App\Http\Resources\ReviewQuestionData;
use App\Models\AskMessage;
use App\Models\User;
use App\Services\Reviews\ReviewQuestions;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;

/**
 * A person's questions about one pull request. Every read starts at the signed-in
 * person, so the questions of somebody else do not exist here, for an admin too. Nothing here waits for Claude or GitHub. A comment made
 * from an answer goes through the pending review of the page.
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
}
