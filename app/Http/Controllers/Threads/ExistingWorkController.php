<?php

namespace App\Http\Controllers\Threads;

use App\Exceptions\ExistingWorkUnavailable;
use App\Http\Controllers\Controller;
use App\Models\Repository;
use App\Services\Remote\RemoteAudience;
use App\Services\Remote\RemoteRead;
use App\Services\Threads\ExistingWork\OpenWorkList;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The pull requests and branches a new thread can continue, for the start form. They come from {@see RemoteRead}:
 * the answer is whatever was read last, and a queued job asks GitHub again, so GitHub never holds a request up.
 * The threads that work on each item are added on every request, because they depend on who looks.
 *
 * @phpstan-import-type FetchedData from RemoteRead
 */
class ExistingWorkController extends Controller
{
    private const FRESH_SECONDS = 60;

    public function __construct(private readonly OpenWorkList $work) {}

    /** The open pull requests and the branches of one repository. */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'repo' => ['required', 'string', 'max:255'],
            'search' => ['nullable', 'string', 'max:255'],
            'number' => ['nullable', 'integer', 'min:1', 'max:2147483647'],
            'retry' => ['nullable', 'boolean'],
        ]);
        $viewer = $request->user() ?? abort(403);
        $repository = Repository::findBySlugOrAlias($validated['repo']);

        abort_unless($repository !== null && $repository->is_active && ! $repository->is_workspace, 404);

        $repositoryId = $repository->id;
        $search = (string) ($validated['search'] ?? '');
        $number = isset($validated['number']) ? (int) $validated['number'] : null;
        $fetched = $this->read(
            'existing-work:' . $repositoryId . ':' . sha1($search) . ':' . ($number ?? 0),
            static fn (): array => app(OpenWorkList::class)->fetchForRepository(Repository::query()->findOrFail($repositoryId), $search, $number),
            RemoteAudience::forUser($viewer, ['existingWork']),
            $request->boolean('retry'),
        );
        $list = $fetched['data'] === null ? null : $this->work->withThreads($viewer, $repository, $fetched['data']);

        return $this->answer([...$fetched, 'data' => $list], $list ?? ['defaultBranch' => $repository->default_branch, 'pullRequests' => [], 'branches' => [], 'hasMore' => false]);
    }

    /** The signed-in person's own open pull requests, over all repositories. */
    public function mine(Request $request): JsonResponse
    {
        $fetched = $this->work->readMine($request->user() ?? abort(403), $request->boolean('retry'));
        $pullRequests = $fetched['data'];

        return $this->answer([...$fetched, 'data' => $pullRequests], ['pullRequests' => $pullRequests ?? []]);
    }

    /**
     * @param  Closure(): array<string, mixed>  $fetch
     * @return FetchedData
     */
    private function read(string $key, Closure $fetch, RemoteAudience $audience, bool $isRetry): array
    {
        $fetched = RemoteRead::read($key, self::FRESH_SECONDS, $fetch, $audience);

        if ($isRetry && $fetched['state'] === 'unreachable') {
            RemoteRead::retry($key, $fetched);
            $fetched = RemoteRead::read($key, self::FRESH_SECONDS, $fetch, $audience);
        }

        return $fetched;
    }

    /**
     * The fetched answer, with the fields the first version of this endpoint had at the top level, so the iPhone app
     * keeps working. Nothing to show and no way to reach GitHub is a 503, as before.
     *
     * @param  array{state: string, data: mixed, updatedAt: ?string, error: ?string}  $fetched
     * @param  array<string, mixed>  $legacy
     */
    private function answer(array $fetched, array $legacy): JsonResponse
    {
        if ($fetched['state'] === 'unreachable' && $fetched['data'] === null) {
            return response()->json([...$legacy, ...$fetched, 'message' => ExistingWorkUnavailable::MESSAGE, 'error' => 'github_unavailable'], 503);
        }

        return response()->json([...$legacy, ...$fetched]);
    }
}
