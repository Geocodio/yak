<?php

namespace App\Http\Controllers\Reviews;

use App\DataTransferObjects\TerminalSessionResult;
use App\Http\Controllers\Controller;
use App\Http\Requests\Reviews\OpenReviewTerminalRequest;
use App\Models\User;
use App\Services\Reviews\App\ReviewCopies;
use App\Services\Reviews\App\ReviewCopyShells;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;

class ReviewTerminalController extends Controller
{
    /**
     * Opens a shell in the person's own copy. It answers like the terminal of a thread: {url, token, expires_at}, or 202
     * {state: "waiting", limit} while the page should ask again.
     */
    public function __invoke(OpenReviewTerminalRequest $request, #[CurrentUser] User $person, ReviewCopies $copies, ReviewCopyShells $shells): JsonResponse
    {
        $copy = $copies->find($person, $request->repository(), $request->number(), $request->string('side')->toString());
        $result = $shells->open($person, $copy, (string) $request->headers->get('Origin'));

        return match ($result->outcome) {
            TerminalSessionResult::READY => response()->json(['url' => $result->url, 'token' => $result->token, 'expires_at' => $result->expiresAt]),
            TerminalSessionResult::REFUSED => response()->json(['error' => $result->refusal], match ($result->refusal) {
                'origin_not_allowed' => 403,
                'not_found' => 404,
                default => 409,
            }),
            default => response()->json(['state' => 'waiting', 'limit' => $result->limit, 'restoring' => false], 202),
        };
    }
}
