<?php

namespace App\Http\Controllers\Threads;

use App\DataTransferObjects\PendingExistingWork;
use App\Enums\TaskMode;
use App\Enums\ThreadVisibility;
use App\Http\Controllers\Controller;
use App\Http\Requests\Threads\StoreThreadRequest;
use App\Models\TaskAttachment;
use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\ExistingWork\ResolveExistingWork;
use App\Services\Threads\ThreadAccountUnavailable;
use App\Services\Threads\ThreadPublishGuard;
use App\Services\Threads\ThreadStarter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\ValidationException;
use Throwable;

class StoreThreadController extends Controller
{
    public function __invoke(StoreThreadRequest $request, ThreadStarter $threads): RedirectResponse
    {
        $validated = $request->validated();

        // Whether the pull request or branch can be continued is checked with GitHub by a job, after the thread exists.
        $pullRequest = isset($validated['pull_request']) ? (int) $validated['pull_request'] : null;
        $branch = $validated['branch'] ?? null;
        $continues = $pullRequest === null && $branch === null ? null : new PendingExistingWork($pullRequest, $branch);

        $attachments = TaskAttachment::storeFromRequest($request);

        $follows = $this->follows($request);
        $starter = $request->user() ?? abort(403);
        $visibility = $this->visibility($validated['visibility'] ?? ($request->isIdea() ? ThreadVisibility::Private->value : null), $follows, $starter);

        try {
            $thread = $threads->start(
                $starter,
                $validated['repo'],
                $request->isIdea() ? TaskMode::Fix : TaskMode::from($validated['mode']),
                $validated['description'],
                isset($validated['claude_account_id']) ? (int) $validated['claude_account_id'] : null,
                $validated['model'] ?? null,
                $attachments,
                $validated['repositories'] ?? [],
                effort: $validated['effort'] ?? null,
                follows: $follows,
                pendingExistingWork: $continues,
                visibility: $visibility,
                isPublishConfirmed: $visibility === ThreadVisibility::Private && ($follows === null || ! ThreadPublishGuard::waitsForOwner($follows)),
                isIdea: $request->isIdea(),
            );
        } catch (Throwable $exception) {
            TaskAttachment::discard($attachments);

            throw $exception instanceof ThreadAccountUnavailable
                ? ValidationException::withMessages(['claude_account_id' => $exception->getMessage()])
                : $exception;
        }

        // An idea picks its own workspace and visibility, which say nothing about the next change.
        if (! $request->isIdea()) {
            $this->rememberPicks($starter, $validated, $follows);
        }

        if ($continues !== null) {
            ResolveExistingWork::start($thread, $continues, $request->user());
        }

        return redirect()->route('threads.show', $thread);
    }

    /**
     * What the person picked in the form, else their default. A follow-up of a private thread carries its conversation
     * forward, so it stays private whatever was picked.
     */
    private function visibility(?string $picked, ?Thread $follows, User $starter): ThreadVisibility
    {
        if ($follows?->isPrivate() === true) {
            return ThreadVisibility::Private;
        }

        return ThreadVisibility::tryFrom((string) $picked) ?? $starter->default_thread_visibility;
    }

    /**
     * The next new-thread form starts where this one ended: the same repositories, account and visibility. A follow-up of
     * a private thread had no visibility choice, so it leaves the visibility alone.
     *
     * @param  array<string, mixed>  $validated
     */
    private function rememberPicks(User $starter, array $validated, ?Thread $follows): void
    {
        $visibility = $follows?->isPrivate() === true ? null : ThreadVisibility::tryFrom((string) ($validated['visibility'] ?? ''));

        $starter->forceFill([
            'last_thread_picks' => [
                'repo' => $validated['repo'],
                'repositories' => array_values(array_map(fn (array $extra): array => ['repo' => $extra['repo'], 'role' => $extra['role']], $validated['repositories'] ?? [])),
                'claudeAccountId' => isset($validated['claude_account_id']) ? (string) $validated['claude_account_id'] : null,
            ],
            'default_thread_visibility' => $visibility ?? $starter->default_thread_visibility,
        ])->save();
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
