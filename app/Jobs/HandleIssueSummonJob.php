<?php

namespace App\Jobs;

use App\Channels\GitHub\AllowedPeople;
use App\Channels\GitHub\AppService;
use App\Channels\GitHub\GitHubIssue;
use App\Enums\HeldEventKind;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\AgentJobDispatcher;
use App\Services\ClarificationAnswerSubmitter;
use App\Services\FollowUpTaskFactory;
use App\Services\Repositories\RepositoryPeople;
use App\Services\ResponsiblePersonResolver;
use App\Services\TaskIntentClassification;
use App\Services\TaskLogger;
use App\Services\Tasks\OpenWork;
use App\Services\Tasks\StoppedTaskReplies;
use App\Services\Teleport\HeldEvents;
use App\Services\Threads\ThreadAccess;
use App\Services\Threads\ThreadLiveQuestions;
use App\Services\YakCommenterAccess;
use App\Support\ChannelCard;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

/**
 * Answers a `/yak` summon on a GitHub issue, written in the text of a new issue or in a comment. The first one starts
 * work; a later one answers Yak's question, follows up on the pull request or the answer, waits behind a running task or
 * retries a stopped one.
 *
 * @phpstan-type Issue array{number: int, title: string, body: string, url: string}
 * @phpstan-type Person array{id: int, login: string}
 */
class HandleIssueSummonJob implements ShouldQueue
{
    use Queueable;

    /** Longer than the wait for an earlier comment and the classifier's own limit together. */
    public int $timeout = 90;

    public int $tries = 1;

    private const int REPEAT_HOURS = 24;

    /**
     * @param  int  $githubRepoId  0 when the delivery had none
     * @param  Issue  $issue
     * @param  Person  $person
     * @param  string  $instructions  the text after the prefix
     * @param  int|null  $commentId  null when the text of the issue itself holds the summon
     * @param  string  $summonUrl  the address of what the person wrote
     */
    public function __construct(
        public readonly string $repoFullName,
        public readonly int $githubRepoId,
        public readonly array $issue,
        public readonly array $person,
        public readonly string $instructions,
        public readonly ?int $commentId,
        public readonly string $summonUrl,
    ) {
        $this->onQueue('default');
    }

    public function handle(AppService $github): void
    {
        $installationId = (int) config('yak.channels.github.installation_id');

        if ($installationId <= 0) {
            return;
        }

        $name = "github-issue-summon:{$this->repoFullName}#{$this->issue['number']}";
        $seen = "{$name}:" . ($this->commentId ?? 'issue');

        // GitHub can send one delivery twice.
        if (! Cache::add($seen, true, now()->addHours(self::REPEAT_HOURS))) {
            return;
        }

        try {
            // Two comments that arrive together take turns, so the second finds the work of the first.
            Cache::lock($name, 60)->block(30, fn () => $this->answer($github, $installationId));
        } catch (Throwable $exception) {
            Cache::forget($seen);

            throw $exception;
        }
    }

    private function answer(AppService $github, int $installationId): void
    {
        if (! app(AllowedPeople::class)->permits($this->repoFullName, $this->person)) {
            return;
        }

        if ($this->commentId === null) {
            $github->addIssueReaction($installationId, $this->repoFullName, $this->issue['number'], 'eyes');
        } else {
            $github->addReaction($installationId, $this->repoFullName, $this->commentId, 'eyes');
        }

        $say = fn (string $text): bool => $github->commentOnPullRequest($installationId, $this->repoFullName, $this->issue['number'], $text);
        $repository = Repository::resolveFromGitHub($this->githubRepoId, $this->repoFullName);

        if ($repository === null || ! $repository->is_active) {
            $say("I can't work on this issue: this repository is not set up in Yak.");

            return;
        }

        $user = User::query()->where('github_id', $this->person['id'])->first();
        $conversation = $this->conversation($repository, $user);
        $work = app(OpenWork::class)->find(fn (): Builder => clone $conversation, isAddressed: true);

        if ($work !== null && app(HeldEvents::class)->holdIfDeviceOwned($this->head($work['task']), HeldEventKind::Summon, "{$this->person['login']} asked Yak on the issue", Str::limit($this->instructions, 500))) {
            return;
        }

        // An answer cannot turn into a code change, so a request for one is new work on the same issue.
        $mode = $work === null || $work['kind'] === OpenWork::RESEARCH
            ? app(TaskIntentClassification::class)->classify("{$this->instructions}\n\n{$this->issue['title']}", $work === null ? TaskMode::Fix : TaskMode::Research)
            : null;

        if ($work === null || ($work['kind'] === OpenWork::RESEARCH && $mode === TaskMode::Fix)) {
            $this->start($repository, $user, $mode ?? TaskMode::Fix);

            return;
        }

        $reply = $this->continueWork($work, $user);

        if ($reply !== null) {
            $say($reply);
        }
    }

    /**
     * The work on this issue that the person may take part in. A thread they cannot see, also because it uses a
     * repository that is closed to them, and work that moved to a repository where they may not start Yak, is not
     * continued, and nothing says that it exists. What the person writes to any task of a conversation reaches its newest
     * work, so that has to be open to them as well.
     *
     * @return Builder<YakTask>
     */
    private function conversation(Repository $repository, ?User $user): Builder
    {
        $threadIds = GitHubIssue::tasks($repository->slug, $this->issue['number'])->whereNotNull('thread_id')->distinct()->pluck('thread_id');
        $hidden = Thread::query()->withoutGlobalScopes()->whereKey($threadIds)->get()
            ->filter(fn (Thread $thread): bool => $user === null ? $thread->isPrivate() || ! $this->mayUseAll($thread) : ! app(ThreadAccess::class)->canSee($user, $thread))
            ->modelKeys();
        $repositories = Repository::query()->where('is_active', true)
            ->whereIn('slug', GitHubIssue::tasks($repository->slug, $this->issue['number'])->distinct()->pluck('repo'))->get()
            ->filter(fn (Repository $worked): bool => $worked->is($repository) || app(AllowedPeople::class)->permits($worked->github_full_name, $this->person))
            ->pluck('slug');

        $isOpen = fn (YakTask $task): bool => $repositories->contains($task->repo) && ! in_array($task->thread_id, $hidden, true);
        $open = GitHubIssue::tasks($repository->slug, $this->issue['number'])->get()
            ->filter(fn (YakTask $task): bool => $isOpen($task) && $isOpen($this->head($task)));

        return GitHubIssue::tasks($repository->slug, $this->issue['number'])->whereKey($open->modelKeys());
    }

    /** Whether somebody whom Yak does not know may start it in every repository that the thread and its family use. */
    private function mayUseAll(Thread $thread): bool
    {
        $slugs = app(RepositoryPeople::class)->repositoriesOfFamily($thread);
        $used = Repository::query()->whereIn('slug', $slugs)->get();

        // Nobody can be checked for a repository that Yak no longer has.
        return $used->count() === count($slugs)
            && $used->every(fn (Repository $repository): bool => strcasecmp($repository->github_full_name, $this->repoFullName) === 0 || app(AllowedPeople::class)->permits($repository->github_full_name, $this->person));
    }

    /** The task whose branch, session and thread a follow-up continues; an answer has a thread of its own beside it. */
    private function head(YakTask $task): YakTask
    {
        return YakTask::headOf($task->conversation()) ?? $task;
    }

    private function start(Repository $repository, ?User $user, TaskMode $mode): void
    {
        $name = $user->name ?? $this->person['login'];
        $people = app(ResponsiblePersonResolver::class);

        $task = YakTask::create([
            'source' => 'github',
            'repo' => $repository->slug,
            'external_id' => GitHubIssue::externalId($repository->slug, $this->issue['number']),
            'external_url' => $this->issue['url'],
            'title' => Str::limit($this->issue['title'], 200, ''),
            'description' => $this->instructions,
            'mode' => $mode,
            'context' => json_encode(['github_issue' => $this->issue]),
            'channel_card' => $this->card(),
            'author_name' => $name,
            'author_user_id' => $user?->id,
            'started_by_user_id' => $user?->id,
            'responsible_name' => $people->resolve(null, $name, $repository->slug),
            'responsible_user_id' => $user === null ? null : $people->resolveUser(null, $user, $repository->slug)?->id,
            'status' => TaskStatus::Pending,
        ]);

        TaskLogger::info($task, 'Task created', ['source' => 'github', 'repo' => $task->repo, 'issue' => $this->issue['number']]);

        app(AgentJobDispatcher::class)->dispatch($task, $mode === TaskMode::Research ? ResearchYakJob::class : RunYakJob::class);
    }

    /**
     * Hands the text to the work it is for. What the work says about it later reaches the issue by itself.
     *
     * @param  array{kind: string, task: YakTask}  $work
     * @return string|null what to say on the issue now
     */
    private function continueWork(array $work, ?User $user): ?string
    {
        $task = $work['task'];
        $name = $user->name ?? $this->person['login'];

        if ($work['kind'] === OpenWork::CLARIFICATION) {
            $this->answerQuestion($task, $name, $user);

            return null;
        }

        if ($work['kind'] === OpenWork::ACTIVE) {
            $this->queueMessage($task, $name, $user);

            return null;
        }

        if ($work['kind'] === OpenWork::STOPPED) {
            return app(StoppedTaskReplies::class)->handle($task, $this->instructions, 'github_review', $name, authorUserId: $user?->id, channelCard: $this->card());
        }

        $isAnswerOnly = $work['kind'] !== OpenWork::RESEARCH && ! $this->mayChange($task, $user);
        $followUp = app(FollowUpTaskFactory::class)->create($task, $this->instructions, 'github', authorName: $name, replier: $user, channelCard: $this->card(), answerOnly: $isAnswerOnly);

        return $followUp === null ? 'That work just ended. Comment `/yak` again and I start new work.' : null;
    }

    /** The person who asked for the work may have it changed; anybody else only with words that clearly ask for that. */
    private function mayChange(YakTask $task, ?User $user): bool
    {
        $root = $task->rootTask();
        $thread = $task->thread_id === null ? null : Thread::query()->withoutGlobalScopes()->find($task->thread_id);

        return app(YakCommenterAccess::class)->mayChange(
            $user->github_login ?? $this->person['login'],
            $root->author_user_id === null ? $root->author_name : User::query()->whereKey($root->author_user_id)->value('github_login'),
            $thread,
            $this->instructions,
        );
    }

    /** One question takes an option's number or name; several take the text as the answer to all of them. */
    private function answerQuestion(YakTask $task, string $name, ?User $user): void
    {
        $answers = app(ClarificationAnswerSubmitter::class);

        // A held step keeps the text from Claude for now, so it waits in the queue like any other message.
        if (! ThreadLiveQuestions::mayReachClaude($task, $user, 'github')) {
            $this->queueMessage($task, $name, $user);

            return;
        }

        $isAnswered = $answers->submitReply($task, $this->instructions, $name, 'github', $user)
            || $answers->submit($task, [], $this->instructions, $name, 'github', $user);

        // Somebody else answered first: the text still reaches Yak as the next message.
        if (! $isAnswered) {
            $this->queueMessage($task, $name, $user);
        }
    }

    private function queueMessage(YakTask $task, string $name, ?User $user): void
    {
        PendingSteeringMessage::queueFor($task, $this->instructions, 'github_review', authorName: $name, authorUserId: $user?->id, channelCard: $this->card());
    }

    /**
     * @return array<string, mixed>
     */
    private function card(): array
    {
        return ChannelCard::gitHubIssue($this->issue['number'], $this->issue['title'], $this->summonUrl);
    }
}
