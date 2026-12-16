<?php

namespace App\Http\Controllers\Threads\PullRequests;

use App\Http\Controllers\Controller;
use App\Http\Requests\Threads\MarkPullRequestReviewedRequest;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;

/**
 * "Mark reviewed" for a pull request's author, who cannot approve their own pull request on GitHub. Records the
 * head commit under their GitHub login; a newer head commit makes the mark stale on its own.
 */
class MarkReviewedController extends Controller
{
    public function __invoke(MarkPullRequestReviewedRequest $request, Thread $thread, int $number): RedirectResponse
    {
        Gate::authorize('view', $thread);

        /** @var User $user */
        $user = $request->user();
        $login = strtolower((string) $user->github_login);
        abort_if($login === '', 422, 'Connect your GitHub account to mark a pull request reviewed.');

        $rows = ThreadRepository::query()
            ->whereIn('thread_id', $thread->idsWithSubThreads())
            ->where('pull_request_number', $number)
            ->whereNotNull('pull_request_head_sha')
            ->get();
        abort_if($rows->isEmpty(), 404);

        foreach ($rows as $row) {
            $headSha = $row->pull_request_head_sha;

            if ($headSha === null) {
                continue;
            }

            $row->pull_request_reviewed_marks = [...($row->pull_request_reviewed_marks ?? []), $login => $headSha];
            $row->save();
        }

        return back();
    }
}
