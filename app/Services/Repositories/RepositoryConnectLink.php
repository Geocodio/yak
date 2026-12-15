<?php

namespace App\Services\Repositories;

use App\Http\Controllers\Repositories\GitHubCiDetectController;
use App\Http\Controllers\Repositories\GitHubRepoSearchController;
use App\Models\Repository;
use App\Models\Thread;
use App\Services\Threads\ThreadAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The link a thread card sends an admin to (`/repos/create?repo=owner/name&thread=<public id>`): which GitHub
 * repository the add-repository form preselects, and where the person lands after saving.
 */
class RepositoryConnectLink
{
    /**
     * @return array{repo: array<string, mixed>|null, ciSystem: ?string, thread: ?string}
     */
    public function prefill(Request $request): array
    {
        $fullName = trim((string) $request->query('repo'));
        $repo = preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $fullName) === 1 ? app(GitHubRepoSearchController::class)->addable($fullName) : null;

        return [
            'repo' => $repo,
            'ciSystem' => $repo === null ? null : app(GitHubCiDetectController::class)->detectCiSystem($repo['fullName']),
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
