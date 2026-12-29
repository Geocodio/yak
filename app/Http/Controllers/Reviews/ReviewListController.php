<?php

namespace App\Http\Controllers\Reviews;

use App\Http\Controllers\Controller;
use App\Http\Resources\ReviewListData;
use App\Jobs\Reviews\SyncRepositoryPullRequestsJob;
use App\Models\Repository;
use App\Models\User;
use App\Services\Reviews\PullRequestSync;
use App\Services\Reviews\UnsentComments;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;
use Inertia\Response;

class ReviewListController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $request->user() ?? abort(401);
        $this->readUnread($user);

        if ($user->hasLinkedGitHub()) {
            UnsentComments::read($user);
        }

        return Inertia::render('Reviews/Index', [
            'reviewList' => fn (): array => ReviewListData::for($user),
            'savedViews' => fn (): array => $user->review_list_views ?? [],
        ]);
    }

    /** "Try again" after GitHub did not answer. */
    public function retry(Request $request): RedirectResponse
    {
        $user = $request->user() ?? abort(401);
        ReviewListData::unread($user)->each(fn (Repository $repository) => Cache::forget(PullRequestSync::failedKey($repository)));
        $this->readUnread($user);

        return back();
    }

    private function readUnread(User $user): void
    {
        if ((int) config('yak.channels.github.installation_id') === 0) {
            return;
        }

        foreach (ReviewListData::unread($user) as $repository) {
            if (! Cache::has(PullRequestSync::failedKey($repository))) {
                SyncRepositoryPullRequestsJob::dispatch($repository->id, $user->id);
            }
        }
    }
}
