<?php

namespace App\Services\Threads;

use App\DataTransferObjects\ExistingWork;
use App\DataTransferObjects\PendingExistingWork;
use App\Enums\RepositoryEntry;
use App\Enums\RepositoryRole;
use App\Enums\TaskMode;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadKind;
use App\Enums\ThreadSource;
use App\Enums\ThreadVisibility;
use App\Jobs\ResearchYakJob;
use App\Jobs\RunYakJob;
use App\Jobs\Threads\GenerateThreadTitleJob;
use App\Models\Repository;
use App\Models\TaskAttachment;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Prompts\IdeaRules;
use App\Services\AgentJobDispatcher;
use App\Services\Automations\Events\ThreadEventSource;
use App\Services\ClaudeAccounts\ClaudeAccountResolver;
use App\Services\Connections\ConnectionSensitivity;
use App\Services\Remote\RemoteAudience;
use App\Services\Repositories\RepositoryPeople;
use App\Services\Threads\PublicRepos\RepositoryMix;
use App\Services\Threads\PullRequests\ThreadPullRequestSync;
use App\Services\Threads\Repos\RepositoryAccess;
use App\Services\Threads\Repos\RepositoryTemplateDrift;
use App\Support\AttachmentReferences;
use Closure;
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
    public function __construct(
        private readonly ClaudeAccountResolver $resolver,
        private readonly AgentJobDispatcher $dispatcher,
        private readonly RepositoryAccess $access,
    ) {}

    /**
     * @param  Collection<int, TaskAttachment>  $attachments  already stored, not yet tied to a task
     * @param  list<array{repo: string, role: string}>  $extraRepositories  research mode treats every extra as context
     * @param  ExistingWork|null  $existingWork  a branch, checked by ExistingWorkResolver, that the thread continues as its own
     * @param  PendingExistingWork|null  $pendingExistingWork  a branch or pull request that a queued job still checks with GitHub; the thread starts on it when that job is done ({@see self::launch()})
     * @param  string|null  $sendKey  stored with the thread; the database allows one thread per starter and key
     * @param  string|null  $taskSource  the `source` of the root task when it is not the one of the thread, for a built-in job whose rules (co-owner, messages) key on it
     * @param  string|null  $externalId  the `external_id` of the root task, which is what the job dedupes on
     * @param  array<string, mixed>|null  $context  the `context` of the root task, which the prompt of the job reads
     * @param  User|null  $responsible  the person the root task is responsible to
     * @param  User|null  $starter  null for work that Yak starts by itself: the thread and its task then have no person who started them, as a built-in job's always had
     * @param  bool  $launches  false when the caller dispatches the first turn itself, after its own transaction commits ({@see launch()})
     * @param  class-string<RunYakJob|ResearchYakJob>  $jobClass  the job that runs the task
     * @param  bool  $isIdea  the thread is an idea: it is on the Ideas page and its agent follows {@see IdeaRules}
     * @param  string|null  $title  the name of the thread until Yak writes one; null takes the first line of the description
     * @param  Closure(YakTask): void|null  $claim  runs in the transaction that creates the thread and its task, so a claim or a count is written with them or not at all
     *
     * @throws ValidationException when the starter cannot open a repository on GitHub, or an extra is the primary, repeated, not reachable by the GitHub App, or a second public repository
     * @throws ThreadAccountUnavailable when no usable account exists, or the chosen one is not the starter's to use
     */
    public function start(
        ?User $starter,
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
        ?PendingExistingWork $pendingExistingWork = null,
        bool $isPublishConfirmed = false,
        ?string $taskSource = null,
        ?string $externalId = null,
        ?array $context = null,
        ?User $responsible = null,
        ?Closure $claim = null,
        bool $launches = true,
        string $jobClass = RunYakJob::class,
        bool $isIdea = false,
        ?string $title = null,
    ): Thread {
        $requestedPrimary = $repo;
        ['primary' => $repo, 'extras' => $extraRepositories] = app(RepositoryMix::class)->arrange($repo, $extraRepositories);

        // The branch or pull request belongs to the repository it was picked for. Another repository does not have it.
        if (($existingWork !== null || $pendingExistingWork !== null) && $repo !== $requestedPrimary) {
            throw ValidationException::withMessages([($existingWork?->pullRequest !== null || $pendingExistingWork?->pullRequest !== null) ? 'pull_request' : 'branch' => RepositoryMix::separateThread($requestedPrimary)]);
        }

        // Work that Yak starts by itself has no person to check.
        foreach ($starter === null ? [] : [$repo, ...array_column($extraRepositories, 'repo')] as $slug) {
            $entry = app(RepositoryPeople::class)->entry($starter, $slug);

            if ($entry !== RepositoryEntry::Open) {
                throw ValidationException::withMessages(['repo' => $entry->sentence($slug)]);
            }
        }

        $this->assertExtrasAllowed($starter, $repo, $extraRepositories, $repo === $requestedPrimary ? null : $repo);

        // Work that Yak starts by itself runs on the account routed for observations, as it did before it had a thread.
        $resolved = $starter === null && in_array($taskSource, RunawayGuard::SELF_STARTED_SOURCES, true)
            ? $this->resolver->forObservation($repo)
            : $this->resolver->forNewThread($starter, $repo, $accountId, $model, $effort);

        if ($resolved->account === null) {
            throw new ThreadAccountUnavailable('No usable Claude account. Connect one in Settings, Claude accounts, or ask an admin to set up a shared account.');
        }

        if ($accountId !== null && $resolved->account->id !== $accountId) {
            throw new ThreadAccountUnavailable('That Claude account is not available to you. Pick one of your own or a shared account.');
        }

        $repository = Repository::query()->where('slug', $repo)->first();

        // A failed setup does not refuse the thread: a fresh setup is queued and the thread waits for it.
        if ($repository?->setup_status === 'failed') {
            app(RepositoryTemplateDrift::class)->dispatchSetupTask($repository, 'new thread after a failed setup');
        }

        $isRepositorySettingUp = in_array($repository?->setup_status, ['pending', 'running'], true);
        $description = trim($description);

        $task = DB::transaction(function () use ($starter, $repo, $mode, $description, $resolved, $attachments, $extraRepositories, $sendKey, $source, $visibility, $automationRunId, $follows, $existingWork, $isPublishConfirmed, $taskSource, $externalId, $context, $responsible, $claim, $isIdea, $title): YakTask {
            $thread = Thread::query()->create([
                'name' => Str::slug(Str::limit($title ?? $description, 40, '')) . '-' . Str::lower(Str::random(6)),
                'title' => Str::limit(AttachmentReferences::stripFromText($title ?? (string) strtok($description, "\n")), 120, '...'),
                'repo' => $repo,
                'kind' => ThreadKind::General,
                'source' => $source,
                'visibility' => $visibility,
                'publish_acknowledged_at' => $isPublishConfirmed ? now() : null,
                'automation_run_id' => $automationRunId,
                'created_by_user_id' => $starter?->id,
                'owner_user_id' => $starter?->id,
                'claude_account_id' => $resolved->account->id,
                'model' => $resolved->model,
                'effort' => $resolved->effort,
                'send_key' => $sendKey,
                'follows_thread_id' => $follows?->id,
                'branch' => $existingWork?->branch,
                'builds_on_existing_branch' => $existingWork !== null,
                'started_from_pull_request' => $existingWork?->pullRequestNumber(),
                'is_idea' => $isIdea,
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
                    // Research makes every repository context, which is nobody's choice.
                    'is_context_by_person' => $role === RepositoryRole::Context && $mode !== TaskMode::Research,
                    'sandbox_path' => $sandboxPath,
                    'added_by' => 'start',
                ]);
            }

            $task = YakTask::query()->create([
                'source' => $taskSource ?? $source->value,
                'repo' => $repo,
                'external_id' => $externalId ?? (($source === ThreadSource::Automation ? 'AUTO-' : 'DASH-') . Str::upper(Str::random(8))),
                'context' => $context === null ? null : json_encode($context),
                'responsible_name' => $responsible?->name,
                'responsible_user_id' => $responsible?->id,
                'description' => $description,
                'mode' => $mode,
                'author_name' => $starter?->name,
                'started_by_user_id' => $starter?->id,
                'thread_id' => $thread->id,
                'branch_name' => $existingWork?->branch,
                'pr_number' => $existingWork?->pullRequestNumber(),
                'pr_url' => $existingWork?->pullRequest['html_url'] ?? null,
            ]);

            $attachments->each(fn (TaskAttachment $attachment) => $attachment->update(['yak_task_id' => $task->id]));

            $claim?->__invoke($task);

            return $task;
        });

        $thread = $task->thread()->firstOrFail();

        // Without a request of the person, the thread takes the title of its pull request in continueOn().
        if (! PendingExistingWork::isDefaultRequest($pendingExistingWork?->pullRequest, $description)) {
            GenerateThreadTitleJob::startFor($thread->id);
        }

        app(ThreadEventSource::class)->opened($thread);

        if ($existingWork?->pullRequest !== null) {
            $this->recordPullRequest($thread, $existingWork);
        }

        // The sandbox the starter warmed while typing becomes this thread's, also when the first turn waits for existing work.
        if ($starter !== null) {
            app(WarmSandboxes::class)->claimFor($thread, $starter);
        }

        if ($pendingExistingWork !== null) {
            return $thread;
        }

        if ($launches) {
            $this->launch($thread, $task, $isRepositorySettingUp, $jobClass);
        }

        return $thread;
    }

    /**
     * Starts the first turn of a thread: it waits for a repository that is still set up, otherwise the before-turn
     * job prepares the branch in the thread's sandbox and writes the first turn.
     */
    /**
     * @param  class-string<RunYakJob|ResearchYakJob>  $jobClass
     */
    public function launch(Thread $thread, YakTask $task, ?bool $isRepositorySettingUp = null, string $jobClass = RunYakJob::class): void
    {
        $isRepositorySettingUp ??= in_array(Repository::query()->where('slug', $thread->repo)->value('setup_status'), ['pending', 'running'], true);

        // A repository still being set up has no sandbox template to start from, so the
        // first turn waits; ThreadsAwaitingRepository dispatches it when setup finishes.
        if ($isRepositorySettingUp) {
            $thread->forceFill(['blocked_reason' => ThreadBlockReason::WaitingForRepository, 'blocked_at' => now()])->save();
            // A task that waits here is not lost, so yak:reap-lost-pending must not start it.
            $task->update(['dispatched_at' => null]);

            return;
        }

        // The before-turn job prepares the branch in the thread's sandbox and writes the first turn.
        // The thread and task are committed. A queue failure must not fail the request (a repeat would
        // start a second thread). Stamping dispatched_at lets yak:reap-lost-pending re-dispatch the task.
        try {
            $this->dispatcher->dispatch($task, $jobClass);
        } catch (Throwable $exception) {
            report($exception);
            $task->update(['dispatched_at' => now()]);
        }
    }

    /**
     * Makes the thread of a pending start continue the branch or pull request GitHub has now confirmed, and starts its
     * first turn.
     */
    public function continueOn(Thread $thread, YakTask $task, ExistingWork $existingWork): void
    {
        DB::transaction(function () use ($thread, $task, $existingWork): void {
            $thread->forceFill(['branch' => $existingWork->branch, 'builds_on_existing_branch' => true, 'started_from_pull_request' => $existingWork->pullRequestNumber()])->save();
            $thread->primaryRepository()->update(['branch' => $existingWork->branch]);
            $task->forceFill(['branch_name' => $existingWork->branch, 'pr_number' => $existingWork->pullRequestNumber(), 'pr_url' => $existingWork->pullRequest['html_url'] ?? null])->save();
        });

        if ($existingWork->pullRequest !== null) {
            $this->recordPullRequest($thread, $existingWork);
        }

        $pullRequestTitle = trim((string) ($existingWork->pullRequest['title'] ?? ''));

        if ($pullRequestTitle !== '' && PendingExistingWork::isDefaultRequest($existingWork->pullRequestNumber(), $task->description)) {
            app(ThreadTitleWriter::class)->apply($thread->id, Str::limit($pullRequestTitle, ThreadTitleWriter::MAX_LENGTH, ''));
        }

        $this->launch($thread, $task);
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
     * What GitHub last said about each repository decides. The start never waits on GitHub: a registered repository
     * nobody has checked yet is let through, because automations start threads with no person to try again, and the
     * sandbox clone reports a repository GitHub cannot reach. A repository GitHub said it cannot reach is refused.
     *
     * @param  list<array{repo: string, role: string}>  $extraRepositories
     * @param  string|null  $promoted  the extra that arranging made the primary, checked like any repo a person picks
     */
    private function assertExtrasAllowed(?User $starter, string $primary, array $extraRepositories, ?string $promoted = null): void
    {
        $seen = [$primary];

        if ($promoted !== null && ($reason = $this->deniedReason($starter, $promoted)) !== null) {
            throw ValidationException::withMessages(['repos' => $reason]);
        }

        foreach ($extraRepositories as $index => $extra) {
            $reason = in_array($extra['repo'], $seen, true) ? "{$extra['repo']} is already part of this thread." : $this->deniedReason($starter, $extra['repo']);

            if ($reason !== null) {
                throw ValidationException::withMessages(["repositories.{$index}.repo" => $reason]);
            }

            $seen[] = $extra['repo'];
        }
    }

    private function deniedReason(?User $starter, string $slug): ?string
    {
        // Work that Yak starts by itself adds no repositories of a person's choosing.
        if ($starter === null) {
            return null;
        }

        $access = $this->access->lookup($slug, RemoteAudience::forUser($starter));

        return $access['state'] === 'loading' ? null : $access['result']->reason;
    }
}
