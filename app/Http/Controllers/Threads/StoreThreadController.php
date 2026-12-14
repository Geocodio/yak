<?php

namespace App\Http\Controllers\Threads;

use App\Enums\TaskMode;
use App\Enums\ThreadVisibility;
use App\Http\Controllers\Controller;
use App\Http\Requests\Threads\StoreThreadRequest;
use App\Models\TaskAttachment;
use App\Models\Thread;
use App\Services\Threads\ExistingWork\ExistingWorkResolver;
use App\Services\Threads\ThreadAccountUnavailable;
use App\Services\Threads\ThreadStarter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\ValidationException;
use Throwable;

class StoreThreadController extends Controller
{
    public function __invoke(StoreThreadRequest $request, ThreadStarter $starter, ExistingWorkResolver $existingWork): RedirectResponse
    {
        $validated = $request->validated();

        $continues = $existingWork->resolve($validated['repo'], isset($validated['pull_request']) ? (int) $validated['pull_request'] : null, $validated['branch'] ?? null);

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
                existingWork: $continues,
                visibility: $follows?->isPrivate() === true ? ThreadVisibility::Private : ThreadVisibility::Team,
            );
        } catch (Throwable $exception) {
            TaskAttachment::discard($attachments);

            throw $exception instanceof ThreadAccountUnavailable
                ? ValidationException::withMessages(['claude_account_id' => $exception->getMessage()])
                : $exception;
        }

        // With extra repositories the dialog stays open to show per-repo progress.
        if (! empty($validated['repositories'])) {
            return back()->with('startedThreadId', $thread->public_id);
        }

        return redirect()->route('threads.show', $thread);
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
