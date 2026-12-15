<?php

namespace App\Http\Controllers\Threads;

use App\DataTransferObjects\PendingExistingWork;
use App\Enums\TaskMode;
use App\Enums\ThreadVisibility;
use App\Http\Controllers\Controller;
use App\Http\Requests\Threads\StoreThreadRequest;
use App\Jobs\Threads\ResolveExistingWorkJob;
use App\Models\TaskAttachment;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Remote\ActionRuns;
use App\Services\Threads\ThreadAccountUnavailable;
use App\Services\Threads\ThreadStarter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\ValidationException;
use Throwable;

class StoreThreadController extends Controller
{
    public function __invoke(StoreThreadRequest $request, ThreadStarter $starter): RedirectResponse
    {
        $validated = $request->validated();

        // Whether the pull request or branch can be continued is checked with GitHub by a job, after the thread exists.
        $pullRequest = isset($validated['pull_request']) ? (int) $validated['pull_request'] : null;
        $branch = $validated['branch'] ?? null;
        $continues = $pullRequest === null && $branch === null ? null : new PendingExistingWork($pullRequest, $branch);

        $attachments = TaskAttachment::storeFromRequest($request);

        $follows = $this->follows($request);

        try {
            $thread = $starter->start(
                $request->user() ?? abort(403),
                $validated['repo'],
                TaskMode::from($validated['mode']),
                $validated['description'],
                isset($validated['claude_account_id']) ? (int) $validated['claude_account_id'] : null,
                $validated['model'] ?? null,
                $attachments,
                $validated['repositories'] ?? [],
                effort: $validated['effort'] ?? null,
                follows: $follows,
                pendingExistingWork: $continues,
                visibility: $follows?->isPrivate() === true ? ThreadVisibility::Private : ThreadVisibility::Team,
            );
        } catch (Throwable $exception) {
            TaskAttachment::discard($attachments);

            throw $exception instanceof ThreadAccountUnavailable
                ? ValidationException::withMessages(['claude_account_id' => $exception->getMessage()])
                : $exception;
        }

        if ($continues !== null) {
            $this->resolveInBackground($thread, $continues, $request->user());
        }

        // With extra repositories the dialog stays open to show per-repo progress.
        if (! empty($validated['repositories'])) {
            return back()->with('startedThreadId', $thread->public_id);
        }

        return redirect()->route('threads.show', $thread);
    }

    private function resolveInBackground(Thread $thread, PendingExistingWork $continues, ?User $by): void
    {
        $run = ActionRuns::start($thread, ResolveExistingWorkJob::KIND, $by);
        $run->forceFill(['result' => ['pullRequest' => $continues->pullRequest, 'branch' => $continues->branch]])->save();

        ResolveExistingWorkJob::dispatch($thread->id, (int) YakTask::query()->where('thread_id', $thread->id)->value('id'), $run->id, $continues->pullRequest, $continues->branch);
    }

    /**
     * The closed thread a follow-up continues, when the person can see it.
     */
    private function follows(StoreThreadRequest $request): ?Thread
    {
        $publicId = $request->validated('follows');

        return $publicId === null ? null : Thread::query()->visibleTo($request->user())->where('public_id', $publicId)->first();
    }
}
