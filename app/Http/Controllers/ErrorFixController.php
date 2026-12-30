<?php

namespace App\Http\Controllers;

use App\Channels\ChannelRegistry;
use App\Http\Controllers\Threads\ThreadCloseController;
use App\Http\Requests\CloseErrorFixesRequest;
use App\Jobs\Threads\CloseQuietErrorThreadsJob;
use App\Models\Thread;
use App\Models\User;
use App\Services\HealthCheck\HealthResults;
use App\Services\Remote\ActionRuns;
use App\Services\Remote\RemoteAudience;
use App\Services\Threads\ThreadList;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;
use Inertia\Response;

/** The "Open" view of Observations: the threads that Yak started for an error, a failed check or a broken preview. */
class ErrorFixController extends Controller
{
    public function index(Request $request): Response
    {
        /** @var User $viewer */
        $viewer = $request->user();

        return Inertia::render('Observations/Open', [
            'errorFixes' => Inertia::defer(fn (): array => ThreadList::errorFixesFor($viewer)),
            'isSentryDown' => fn (): bool => app(ChannelRegistry::class)->for('sentry')?->enabled() === true
                && (HealthResults::one('sentry', RemoteAudience::forUser($viewer->id, ['isSentryDown']))['data']['status'] ?? null) === 'fail',
        ]);
    }

    /**
     * Closes the threads the person saw under "Nothing to merge". One that a teammate claimed or that has work again stays open.
     */
    public function close(CloseErrorFixesRequest $request): RedirectResponse
    {
        /** @var User $viewer */
        $viewer = $request->user();
        // The second of two clicks at once finds the threads of the first one closing.
        $count = Cache::lock('error-fixes-close', 30)->block(10, function () use ($request, $viewer): int {
            // The list holds only what the viewer may see, and whoever sees a thread may close it.
            $quietIds = array_column(array_filter(ThreadList::errorFixesFor($viewer)['quiet'], fn (array $row): bool => $row['owner'] === null || $row['owner']['isYou']), 'id');
            $threadIds = array_values(array_map(intval(...), Thread::query()->withoutVisibilityScope()->whereIn('public_id', array_intersect($request->validated('threads'), $quietIds))->orderBy('id')->pluck('id')->all()));

            if ($threadIds !== []) {
                CloseQuietErrorThreadsJob::dispatch(ActionRuns::startMany(Thread::class, $threadIds, ThreadCloseController::KIND, $viewer));
            }

            return count($threadIds);
        });

        return $count === 0
            ? back()->with('error', 'These threads changed or are closed already. The list is up to date now.')
            : back()->with('success', $count === 1 ? 'Yak closes 1 thread.' : "Yak closes {$count} threads.");
    }
}
