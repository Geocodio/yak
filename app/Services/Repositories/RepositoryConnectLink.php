<?php

namespace App\Services\Repositories;

use App\Http\Controllers\Repositories\GitHubCiDetectController;
use App\Http\Controllers\Repositories\GitHubRepoSearchController;
use App\Models\Repository;
use App\Models\Thread;
use App\Services\Remote\RemoteAudience;
use App\Services\Remote\RemoteRead;
use App\Services\Threads\ThreadAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The link a thread card sends an admin to (`/repos/create?repo=owner/name&thread=<public id>`): which GitHub
 * repository the add-repository form preselects, and where the person lands after saving.
 *
 * @phpstan-import-type FetchedData from RemoteRead
 */
class RepositoryConnectLink
{
    /**
     * `lookup` is the linked repository and its CI system, read from GitHub by a queued job (null when the link
     * names no repository); the form fills itself in when it is ready.
     *
     * @return array{lookup: FetchedData|null, thread: ?string}
     */
    public function prefill(Request $request): array
    {
        $fullName = trim((string) $request->query('repo'));
        $isLinked = preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $fullName) === 1;

        return [
            'lookup' => $isLinked ? RemoteRead::read(
                'github-addable:' . strtolower($fullName),
                60,
                static function () use ($fullName): array {
                    $repo = app(GitHubRepoSearchController::class)->addable($fullName);

                    try {
                        $ciSystem = $repo === null ? null : app(GitHubCiDetectController::class)->detectCiSystem($repo['fullName']);
                    } catch (\Throwable) {
                        $ciSystem = null;
                    }

                    return ['repo' => $repo, 'ciSystem' => $ciSystem];
                },
                RemoteAudience::forUser($request->user() ?? 0, ['prefill']),
            ) : null,
            'thread' => $request->query('thread') === null ? null : (string) $request->query('thread'),
        ];
    }

    /**
     * The thread the link came from when this person may open it, else the new repository's settings.
     */
    public function redirectAfterStore(Request $request, Repository $repository): RedirectResponse
    {
        $publicId = (string) $request->input('thread');
        $thread = $publicId === '' ? null : Thread::query()->where('public_id', $publicId)->first();

        if ($thread !== null && app(ThreadAccess::class)->canSee($request->user(), $thread)) {
            return redirect()->route('threads.show', $thread)->with('success', "{$repository->slug} is being set up. Yak continues the request when it is ready.");
        }

        return redirect()->route('repos.edit', $repository)->with('success', 'Repository created. Setup task dispatched.');
    }
}
