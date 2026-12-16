<?php

namespace App\Services\Repositories;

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
     * The repository the add page preselects (null when the link names none, or a malformed name) and the thread
     * the person returns to after saving.
     *
     * @return array{repo: ?string, thread: ?string}
     */
    public function prefill(Request $request): array
    {
        $fullName = trim((string) $request->query('repo'));
        $isLinked = preg_match('#^(?!\.\.?/)[A-Za-z0-9_.-]+/(?!\.\.?$)[A-Za-z0-9_.-]+$#', $fullName) === 1;

        return [
            'repo' => $isLinked ? $fullName : null,
            'thread' => $request->query('thread') === null ? null : (string) $request->query('thread'),
        ];
    }

    /**
     * The thread the link came from when this person may open it, else null.
     */
    public function threadRedirect(Request $request, string $message): ?RedirectResponse
    {
        $publicId = (string) $request->input('thread');
        $thread = $publicId === '' ? null : Thread::query()->where('public_id', $publicId)->first();

        if ($thread !== null && app(ThreadAccess::class)->canSee($request->user(), $thread)) {
            return redirect()->route('threads.show', $thread)->with('success', $message);
        }

        return null;
    }

    /**
     * The thread the link came from when this person may open it, else the new repository's settings.
     */
    public function redirectAfterStore(Request $request, Repository $repository): RedirectResponse
    {
        return $this->threadRedirect($request, "{$repository->slug} is being set up. Yak continues the request when it is ready.")
            ?? redirect()->route('repos.edit', $repository)->with('success', 'Repository created. Setup task dispatched.');
    }
}
