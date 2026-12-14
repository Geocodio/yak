<?php

namespace App\Http\Controllers\Threads;

use App\Exceptions\ExistingWorkUnavailable;
use App\Http\Controllers\Controller;
use App\Models\Repository;
use App\Services\Threads\ExistingWork\OpenWorkList;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * The pull requests and branches a new thread can continue, for the start form. Read beside the page, so GitHub never
 * holds the page up.
 */
class ExistingWorkController extends Controller
{
    public function __construct(private readonly OpenWorkList $work) {}

    /** The open pull requests and the branches of one repository. */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'repo' => ['required', 'string', 'max:255'],
            'search' => ['nullable', 'string', 'max:255'],
            'number' => ['nullable', 'integer', 'min:1', 'max:2147483647'],
        ]);
        $viewer = $request->user() ?? abort(403);
        $repository = Repository::findBySlugOrAlias($validated['repo']);

        abort_unless($repository !== null && $repository->is_active && ! $repository->is_workspace, 404);

        return $this->answer(fn (): array => $this->work->forRepository($viewer, $repository, (string) ($validated['search'] ?? ''), isset($validated['number']) ? (int) $validated['number'] : null));
    }

    /** The signed-in person's own open pull requests, over all repositories. */
    public function mine(Request $request): JsonResponse
    {
        $viewer = $request->user() ?? abort(403);

        return $this->answer(fn (): array => ['pullRequests' => $this->work->mine($viewer)]);
    }

    /**
     * @param  Closure(): array<string, mixed>  $read
     */
    private function answer(Closure $read): JsonResponse
    {
        try {
            return response()->json($read());
        } catch (Throwable $exception) {
            report($exception);

            return response()->json(['message' => ExistingWorkUnavailable::MESSAGE, 'error' => 'github_unavailable'], 503);
        }
    }
}
