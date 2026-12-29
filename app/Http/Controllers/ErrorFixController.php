<?php

namespace App\Http\Controllers;

use App\Channels\ChannelRegistry;
use App\Http\Controllers\Threads\ThreadCloseController;
use App\Http\Requests\CloseErrorFixesRequest;
use App\Jobs\Threads\CloseQuietErrorThreadJob;
use App\Models\ActionRun;
use App\Models\Thread;
use App\Models\User;
use App\Services\HealthCheck\HealthResults;
use App\Services\Remote\ActionRuns;
use App\Services\Remote\RemoteAudience;
use App\Services\Threads\ThreadList;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class ErrorFixController extends Controller
{
    public function index(Request $request): Response
    {
        /** @var User $viewer */
        $viewer = $request->user();

        return Inertia::render('ErrorFixes/Index', [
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
        $quietIds = array_column(array_filter(ThreadList::errorFixesFor($viewer)['quiet'], fn (array $row): bool => $row['owner'] === null || $row['owner']['isYou']), 'id');
        $threads = Thread::query()->withoutVisibilityScope()->whereIn('public_id', array_intersect($request->validated('threads'), $quietIds))->get()
            ->filter(fn (Thread $thread): bool => Gate::allows('drive', $thread));

        foreach ($threads as $thread) {
            ActionRuns::startAndDispatch($thread, ThreadCloseController::KIND, $viewer, fn (ActionRun $run) => CloseQuietErrorThreadJob::dispatch($run->id, $thread->id, null));
        }

        $count = $threads->count();

        return $count === 0
            ? back()->with('error', 'These threads changed or are closed already. The list is up to date now.')
            : back()->with('success', $count === 1 ? 'Yak closes 1 thread.' : "Yak closes {$count} threads.");
    }
}
