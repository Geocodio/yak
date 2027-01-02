<?php

namespace App\Http\Controllers\Api\App;

use App\Http\Controllers\Controller;
use App\Http\Resources\ActionRunData;
use App\Models\ActionRun;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Services\Repositories\RepositoryPeople;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class ActionRunController extends Controller
{
    /**
     * The run a queued action answered with, so a client can see it end. Visible to the person who started it, while
     * they can open its repository, and to anyone who may view the thread it belongs to; every other run answers like a
     * missing one.
     */
    public function show(Request $request, int $actionRun): JsonResponse
    {
        $user = $request->user() ?? abort(401);
        $run = ActionRun::query()->findOrFail($actionRun);
        // Unscoped: a hidden subject must not look like one that was deleted.
        $subject = $run->subject()->withoutGlobalScopes()->first();
        $mayView = ($run->started_by_user_id === $user->id && $this->canOpenRepositoryOf($user, $run, $subject))
            || ($subject instanceof Thread && Gate::forUser($user)->allows('view', $subject));

        abort_unless($mayView, 404);

        return response()->json(ActionRunData::for($run));
    }

    private function canOpenRepositoryOf(User $user, ActionRun $run, ?Model $subject): bool
    {
        $people = app(RepositoryPeople::class);

        // A review action belongs to the person, and its kind names the repository: `review.merge:{repository}:{number}`.
        if (preg_match('/^review\.[a-z-]+:(\d+):/', $run->kind, $matches) === 1) {
            $subject = Repository::query()->withoutGlobalScopes()->find((int) $matches[1]);
        }

        return match (true) {
            $subject instanceof Thread => $people->canSeeThread($user, $subject),
            $subject instanceof Repository => $people->canSee($user, $subject),
            default => true,
        };
    }
}
