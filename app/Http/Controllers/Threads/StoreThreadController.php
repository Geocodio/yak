<?php

namespace App\Http\Controllers\Threads;

use App\DataTransferObjects\PendingExistingWork;
use App\Enums\TaskMode;
use App\Enums\ThreadVisibility;
use App\Http\Controllers\Controller;
use App\Http\Requests\Threads\StoreThreadRequest;
use App\Jobs\Threads\LinkThreadLinearIssueJob;
use App\Models\ActionRun;
use App\Models\TaskAttachment;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Linear\LinearTickets;
use App\Services\Projects\ProjectMoves;
use App\Services\Remote\ActionRuns;
use App\Services\Threads\ExistingWork\ResolveExistingWork;
use App\Services\Threads\ThreadAccountUnavailable;
use App\Services\Threads\ThreadPublishGuard;
use App\Services\Threads\ThreadStarter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Str;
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

        $starter = $request->user() ?? abort(403);
        $ticket = $validated['linear_issue'] ?? null;
        $ticketText = $ticket === null ? null : $this->ticketText($starter, $ticket, $validated);
        $description = $ticketText['text'] ?? $validated['description'] ?? PendingExistingWork::defaultRequest((int) $pullRequest);
        $attachments = TaskAttachment::storeFromRequest($request);

        $follows = $this->follows($request);
        $visibility = $this->visibility($validated['visibility'] ?? ($request->isIdea() ? ThreadVisibility::Private->value : null), $follows, $starter);
        $project = $request->project($follows, $visibility);
        $visibility = $project !== null ? ThreadVisibility::Team : $visibility;
        $idea = $this->idea($request);

        try {
            $thread = $threads->start(
                $starter,
                $validated['repo'],
                $request->isIdea() ? TaskMode::Fix : TaskMode::from($validated['mode']),
                $description,
                isset($validated['claude_account_id']) ? (int) $validated['claude_account_id'] : null,
                $validated['model'] ?? null,
                $attachments,
                $validated['repositories'] ?? [],
                effort: $validated['effort'] ?? null,
                follows: $follows,
                pendingExistingWork: $continues,
                visibility: $visibility,
                isPublishConfirmed: $visibility === ThreadVisibility::Private && ($follows === null || ! ThreadPublishGuard::waitsForOwner($follows)),
                context: ($ticketText['images'] ?? []) === [] ? null : ['linear_images' => $ticketText['images']],
                isIdea: $request->isIdea(),
                title: $ticketText['title'] ?? (PendingExistingWork::isDefaultRequest($pullRequest, $description) ? "Pull request #{$pullRequest}" : null),
                claim: function (YakTask $task) use ($project, $starter, $idea, $validated): void {
                    if ($project !== null) {
                        app(ProjectMoves::class)->startIn($task->thread()->firstOrFail(), $project, $starter);
                    }

                    if ($idea !== null) {
                        Thread::query()->withoutGlobalScopes()->whereKey($task->thread_id)->update(['idea_thread_id' => $idea->id, 'idea_request' => $validated['idea_request'], 'idea_request_version' => $validated['idea_request_version'] ?? null]);
                    }
                },
            );
        } catch (Throwable $exception) {
            TaskAttachment::discard($attachments);

            throw $exception instanceof ThreadAccountUnavailable
                ? ValidationException::withMessages(['claude_account_id' => $exception->getMessage()])
                : $exception;
        }

        // An idea picks its own workspace and visibility, which say nothing about the next change.
        if (! $request->isIdea()) {
            $this->rememberPicks($starter, $validated, $follows, $ticket !== null || $project !== null);
        }

        if ($ticket !== null) {
            ActionRuns::startAndDispatch($thread, LinkThreadLinearIssueJob::kindFor($ticket), $starter, fn (ActionRun $run) => LinkThreadLinearIssueJob::dispatch($run->id, $thread->id, $starter->id, $ticket));
        }

        if ($continues !== null) {
            ResolveExistingWork::start($thread, $continues, $request->user());
        }

        return redirect()->route('threads.show', $thread);
    }

    /**
     * The first message of a thread for a Linear ticket, from the text that a job read when the person picked it.
     *
     * @param  array<string, mixed>  $validated
     * @return array{title: string, text: string, images: list<array{reference: string, url: string, name: string}>}
     */
    private function ticketText(User $starter, string $ticket, array $validated): array
    {
        $attachedImages = max([0, ...array_map(fn (mixed $reference): int => (int) Str::after((string) $reference, 'Image #'), array_values((array) ($validated['attachment_refs'] ?? [])))]);

        return app(LinearTickets::class)->startingText($starter, $ticket, (string) ($validated['description'] ?? ''), $attachedImages)
            ?? throw ValidationException::withMessages(['linear_issue' => "Linear has not sent the text of {$ticket} yet. Your note is still here. Try again in a moment."]);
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
     * The next new-thread form starts where this one ended: the same repositories and visibility. The account
     * follows the repository, so it is not kept. A follow-up of a private thread had no visibility choice, and the team
     * of a Linear ticket or a project can make it, so those leave the visibility alone.
     *
     * @param  array<string, mixed>  $validated
     */
    private function rememberPicks(User $starter, array $validated, ?Thread $follows, bool $hasNoVisibilityChoice): void
    {
        $visibility = $hasNoVisibilityChoice || $follows?->isPrivate() === true ? null : ThreadVisibility::tryFrom((string) ($validated['visibility'] ?? ''));

        $starter->forceFill([
            'last_thread_picks' => [
                'repo' => $validated['repo'],
                'repositories' => array_values(array_map(fn (array $extra): array => ['repo' => $extra['repo'], 'role' => $extra['role']], $validated['repositories'] ?? [])),
            ],
            'default_thread_visibility' => $visibility ?? $starter->default_thread_visibility,
        ])->save();
    }

    /**
     * The idea whose text this change builds. Research builds nothing, and an idea that is gone stops no start.
     */
    private function idea(StoreThreadRequest $request): ?Thread
    {
        $publicId = $request->validated('idea');

        return $publicId === null || $request->validated('mode') !== TaskMode::Fix->value ? null : Thread::query()->visibleTo($request->user())->where('public_id', $publicId)->where('is_idea', true)->whereNull('parent_thread_id')->first();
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
