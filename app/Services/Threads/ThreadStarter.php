<?php

namespace App\Services\Threads;

use App\DataTransferObjects\ExistingWork;
use App\Enums\RepositoryRole;
use App\Enums\TaskMode;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadKind;
use App\Enums\ThreadSource;
use App\Enums\ThreadVisibility;
use App\Jobs\RunYakJob;
use App\Jobs\Threads\GenerateThreadTitleJob;
use App\Models\Repository;
use App\Models\TaskAttachment;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\AgentJobDispatcher;
use App\Services\ClaudeAccounts\ClaudeAccountResolver;
use App\Services\Connections\ConnectionSensitivity;
use App\Services\Threads\PublicRepos\RepositoryMix;
use App\Services\Threads\PullRequests\ThreadPullRequestSync;
use App\Services\Threads\Repos\RepositoryAccess;
use App\Support\AttachmentReferences;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Creates a thread from the start screen: the thread, its primary repository,
 * the root task, and the before-turn job that writes the first turn.
 */
class ThreadStarter
{
    /**
     * Time after which no further extra repository check starts. One time-bounded check
     * takes at most 6 s (3 s token request plus 3 s repository request), so the worst case
     * is 3 + 6 = 9 s before the resolver and the transaction, inside the 10 s answer limit.
     */
    private const ACCESS_CHECK_BUDGET_SECONDS = 3;

    public function __construct(
        private readonly ClaudeAccountResolver $resolver,
        private readonly AgentJobDispatcher $dispatcher,
        private readonly RepositoryAccess $access,
    ) {}

    /**
     * @param  Collection<int, TaskAttachment>  $attachments  already stored, not yet tied to a task
     * @param  list<array{repo: string, role: string}>  $extraRepositories  research mode treats every extra as context
     * @param  ExistingWork|null  $existingWork  a branch, checked by ExistingWorkResolver, that the thread continues as its own
     * @param  string|null  $sendKey  stored with the thread; the database allows one thread per starter and key
     *
     * @throws ValidationException when an extra is the primary, repeated, not reachable by the GitHub App, or a second public repository
     * @throws ThreadAccountUnavailable when no usable account exists, or the chosen one is not the starter's to use
     */
    public function start(
        User $starter,
        string $repo,
        TaskMode $mode,
        string $description,
        ?int $accountId,
        ?string $model,
        Collection $attachments = new Collection,
        array $extraRepositories = [],
        ?string $sendKey = null,
        ?string $effort = null,
        ThreadSource $source = ThreadSource::Dashboard,
        ThreadVisibility $visibility = ThreadVisibility::Team,
        ?int $automationRunId = null,
        ?Thread $follows = null,
        ?ExistingWork $existingWork = null,
    ): Thread {
        $requestedPrimary = $repo;
        ['primary' => $repo, 'extras' => $extraRepositories] = app(RepositoryMix::class)->arrange($repo, $extraRepositories);

        // The branch or pull request belongs to the repository it was picked for. Another repository does not have it.
        if ($existingWork !== null && $repo !== $requestedPrimary) {
            throw ValidationException::withMessages([$existingWork->pullRequest !== null ? 'pull_request' : 'branch' => RepositoryMix::separateThread($requestedPrimary)]);
        }

        $this->assertExtrasAllowed($repo, $extraRepositories, $repo === $requestedPrimary ? null : $repo);

        $resolved = $this->resolver->forNewThread($starter, $repo, $accountId, $model, $effort);

        if ($resolved->account === null) {
            throw new ThreadAccountUnavailable('No usable Claude account. Connect one in Settings, Claude accounts, or ask an admin to set up a shared account.');
        }

        if ($accountId !== null && $resolved->account->id !== $accountId) {
            throw new ThreadAccountUnavailable('That Claude account is not available to you. Pick one of your own or a shared account.');
        }

        $setupStatus = Repository::query()->where('slug', $repo)->value('setup_status');

        if ($setupStatus === 'failed') {
            throw ValidationException::withMessages(['repo' => "Setup failed for {$repo}. Open the repository and re-run setup first."]);
        }

        $isRepositorySettingUp = in_array($setupStatus, ['pending', 'running'], true);
        $description = trim($description);

        $task = DB::transaction(function () use ($starter, $repo, $mode, $description, $resolved, $attachments, $extraRepositories, $sendKey, $source, $visibility, $automationRunId, $follows, $existingWork): YakTask {
            $thread = Thread::query()->create([
                'name' => Str::slug(Str::limit($description, 40, '')) . '-' . Str::lower(Str::random(6)),
                'title' => Str::limit(AttachmentReferences::stripFromText((string) strtok($description, "\n")), 120, '...'),
                'repo' => $repo,
                'kind' => ThreadKind::General,
                'source' => $source,
                'visibility' => $visibility,
                'automation_run_id' => $automationRunId,
                'created_by_user_id' => $starter->id,
                'owner_user_id' => $starter->id,
                'claude_account_id' => $resolved->account->id,
                'model' => $resolved->model,
                'effort' => $resolved->effort,
                'send_key' => $sendKey,
                'follows_thread_id' => $follows?->id,
                'branch' => $existingWork?->branch,
                'builds_on_existing_branch' => $existingWork !== null,
                'started_from_pull_request' => $existingWork?->pullRequestNumber(),
            ]);

            if ($follows !== null) {
                app(ConnectionSensitivity::class)->copyUses($follows, $thread);
            }

            ThreadRepository::query()->create(['thread_id' => $thread->id, 'repo' => $repo, 'role' => RepositoryRole::Primary, 'sandbox_path' => ThreadRepository::sandboxPathFor($repo, RepositoryRole::Primary), 'branch' => $existingWork?->branch]);

            $takenPaths = [];

            foreach ($extraRepositories as $extra) {
                $role = $mode === TaskMode::Research ? RepositoryRole::Context : RepositoryRole::from($extra['role']);
                $takenPaths[] = $sandboxPath = ThreadRepository::sandboxPathFor($extra['repo'], $role, $takenPaths);
                ThreadRepository::query()->create([
                    'thread_id' => $thread->id,
                    'repo' => $extra['repo'],
                    'role' => $role,
                    'sandbox_path' => $sandboxPath,
                    'added_by' => 'start',
                ]);
            }

            $task = YakTask::query()->create([
                'source' => $source->value,
                'repo' => $repo,
                'external_id' => ($source === ThreadSource::Automation ? 'AUTO-' : 'DASH-') . Str::upper(Str::random(8)),
                'description' => $description,
                'mode' => $mode,
                'author_name' => $starter->name,
                'started_by_user_id' => $starter->id,
                'thread_id' => $thread->id,
                'branch_name' => $existingWork?->branch,
                'pr_number' => $existingWork?->pullRequestNumber(),
                'pr_url' => $existingWork?->pullRequest['html_url'] ?? null,
            ]);

            $attachments->each(fn (TaskAttachment $attachment) => $attachment->update(['yak_task_id' => $task->id]));

            return $task;
        });

        $thread = $task->thread()->firstOrFail();

        GenerateThreadTitleJob::startFor($thread->id);

        if ($existingWork?->pullRequest !== null) {
            $this->recordPullRequest($thread, $existingWork);
        }

        // A repository still being set up has no sandbox template to start from, so the
        // first turn waits; ThreadsAwaitingRepository dispatches it when setup finishes.
        if ($isRepositorySettingUp) {
            $thread->forceFill(['blocked_reason' => ThreadBlockReason::WaitingForRepository, 'blocked_at' => now()])->save();

            return $thread;
        }

        app(WarmSandboxes::class)->claimFor($thread, $starter);

        // The before-turn job prepares the branch in the thread's sandbox and writes the first turn.
        // The thread and task are committed. A queue failure must not fail the request (a repeat would
        // start a second thread). Stamping dispatched_at lets yak:reap-lost-pending re-dispatch the task.
        try {
            $this->dispatcher->dispatch($task, RunYakJob::class);
        } catch (Throwable $exception) {
            report($exception);
            $task->update(['dispatched_at' => now()]);
        }

        return $thread;
    }

    /** The pull request is the thread's own from the start, so its page shows it and its CI results and reviews arrive here. */
    private function recordPullRequest(Thread $thread, ExistingWork $existingWork): void
    {
        try {
            app(ThreadPullRequestSync::class)->recordLinked($thread->primaryRepository()->firstOrFail(), (array) $existingWork->pullRequest);
        } catch (Throwable $exception) {
            // The row is saved before its refresh jobs are queued; a queue failure must not fail the request.
            report($exception);
        }
    }

    /**
     * @param  list<array{repo: string, role: string}>  $extraRepositories
     * @param  string|null  $promoted  the extra that arranging made the primary, checked like any repo a person picks
     */
    private function assertExtrasAllowed(string $primary, array $extraRepositories, ?string $promoted = null): void
    {
        $seen = [$primary];
        $deadline = hrtime(true) + self::ACCESS_CHECK_BUDGET_SECONDS * 1_000_000_000;

        if ($promoted !== null) {
            $reason = $this->access->check($promoted)->reason;

            if ($reason !== null) {
                throw ValidationException::withMessages(['repos' => $reason]);
            }
        }

        foreach ($extraRepositories as $index => $extra) {
            if (in_array($extra['repo'], $seen, true)) {
                $reason = "{$extra['repo']} is already part of this thread.";
            } elseif (hrtime(true) > $deadline) {
                $reason = "GitHub took too long to answer for {$extra['repo']}. Try again in a moment.";
            } else {
                $reason = $this->access->check($extra['repo'])->reason;
            }

            if ($reason !== null) {
                throw ValidationException::withMessages(["repositories.{$index}.repo" => $reason]);
            }

            $seen[] = $extra['repo'];
        }
    }
}
