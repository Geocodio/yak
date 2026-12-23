<?php

namespace App\Services\Threads\Repos;

use App\Channels\GitHub\AppService;
use App\DataTransferObjects\RepositoryAccessResult;
use App\Enums\RepositorySetupStatus;
use App\Models\Repository;
use App\Models\ThreadEvent;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Repositories\RepositoryPeople;
use App\Services\Threads\ThreadEventPublisher;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Puts the current state of an added repository into the thread's conversation as a stored
 * `repository` event; the page keeps the latest event per repo as one card. The event rides
 * the thread's own channel, so a private thread's card never leaves it.
 */
class RepositoryCardPublisher
{
    public function __construct(private readonly ThreadEventPublisher $events, private readonly AppService $github) {}

    public function publish(ThreadRepository $repository): void
    {
        $state = match ($repository->setup_status) {
            RepositorySetupStatus::Pending, RepositorySetupStatus::Cloning => 'running',
            RepositorySetupStatus::Setup => 'setup',
            RepositorySetupStatus::Ready => 'done',
            RepositorySetupStatus::Failed => 'setup_failed',
        };
        $finished = in_array($state, ['done', 'setup_failed'], true);

        $this->append($repository->thread_id, [
            'id' => $repository->id,
            'repo' => $repository->repo,
            'role' => $repository->role->value,
            'state' => $state,
            'path' => $repository->sandbox_path,
            'reason' => $repository->add_reason,
            'cloneSeconds' => null,
            'setupSeconds' => $finished && $repository->setup_started_at !== null ? (int) $repository->setup_started_at->diffInSeconds(now(), absolute: true) : null,
            'output' => $repository->setup_output,
            'error' => $repository->setup_error,
        ]);
    }

    /**
     * The card for a repository Yak cannot reach. `cause` is `not_in_yak`, `inactive` or `app_missing`; `github` carries
     * the facts the GitHub app can see; `repositorySlug` is the stored repository when it is switched off; `admins` are
     * the people who can connect it, or the ones a member asked; `askedBy` and `askedAt` say a member asked them;
     * `noAdminNotified` says an ask reached nobody.
     *
     * A denial that carries no ask of its own keeps the ask of the newest card for the repository, so a repeated denial
     * neither shows the ask button again nor asks the admins again.
     *
     * @param  array{id: int, name: string}|null  $askedBy
     * @param  list<array{id: int, name: string}>|null  $admins
     */
    public function publishDenied(int $threadId, string $slug, string $role, ?string $reason, RepositoryAccessResult $result, ?array $askedBy = null, ?string $askedAt = null, ?array $admins = null, bool $noAdminNotified = false): void
    {
        $previous = $askedBy === null && $askedAt === null && ! $noAdminNotified ? $this->latest($threadId, $slug) : null;

        if ($previous !== null && ($previous['state'] ?? null) === 'no_access') {
            $askedBy = $previous['askedBy'] ?? null;
            $askedAt = $previous['askedAt'] ?? null;
            $admins ??= $askedAt !== null ? ($previous['admins'] ?? null) : null;
            $noAdminNotified = (bool) ($previous['noAdminNotified'] ?? false);
        }

        $this->append($threadId, [
            'id' => null,
            'repo' => $slug,
            'role' => $role,
            'state' => 'no_access',
            'path' => null,
            'reason' => $reason,
            'cloneSeconds' => null,
            'setupSeconds' => null,
            'output' => null,
            'error' => $result->reason,
            'cause' => $result->cause,
            'github' => $result->github,
            'repositorySlug' => $result->repositorySlug,
            'admins' => $admins ?? $this->adminsFor($result)->map(fn (User $admin): array => ['id' => $admin->id, 'name' => $admin->name])->all(),
            'installUrl' => $result->cause === RepositoryAccessResult::APP_MISSING ? $this->installUrl() : null,
            'askedBy' => $askedBy,
            'askedAt' => $askedAt,
            'noAdminNotified' => $noAdminNotified,
        ]);
    }

    /**
     * The admins who can do something about it: for a repository that Yak has, those who can open its page.
     *
     * @return Collection<int, User>
     */
    public function adminsFor(RepositoryAccessResult $result): Collection
    {
        $admins = User::query()->admins()->orderBy('name');
        $repository = $result->repositorySlug === null ? null : Repository::query()->withoutVisibilityScope()->where('slug', $result->repositorySlug)->first();

        if ($repository !== null) {
            app(RepositoryPeople::class)->scopePeople($admins, $repository);
        }

        return $admins->get();
    }

    /**
     * The repository became reachable: the card collapses to one line.
     */
    public function publishConnected(int $threadId, string $slug): void
    {
        $latest = $this->latest($threadId, $slug);

        $this->append($threadId, [
            'id' => null,
            'repo' => $slug,
            'role' => $latest['role'] ?? 'changes',
            'state' => 'connected',
            'path' => null,
            'reason' => $latest['reason'] ?? null,
            'cloneSeconds' => null,
            'setupSeconds' => null,
            'output' => null,
            'error' => null,
            'connectedAt' => now()->toIso8601String(),
        ]);
    }

    /**
     * The newest card of a repository in a thread, with its `repo` compared without regard to case.
     *
     * @return array<string, mixed>|null
     */
    public function latest(int $threadId, string $slug): ?array
    {
        return $this->latestEvent($threadId, $slug)?->payload;
    }

    public function latestEvent(int $threadId, string $slug): ?ThreadEvent
    {
        return ThreadEvent::query()->where('thread_id', $threadId)->where('type', 'repository')->orderByDesc('sequence')->get()
            ->first(fn (ThreadEvent $event): bool => mb_strtolower((string) ($event->payload['repo'] ?? '')) === mb_strtolower($slug));
    }

    /**
     * Where an owner of the GitHub organization installs the app, or null when GitHub does not name the app.
     */
    private function installUrl(): ?string
    {
        try {
            $login = $this->github->confirmedAppBotLogin();
        } catch (Throwable) {
            return null;
        }

        return $login === null ? null : 'https://github.com/apps/' . str_replace('[bot]', '', $login) . '/installations/new';
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function append(int $threadId, array $data): void
    {
        try {
            $this->events->append($threadId, 'repository', $data);
        } catch (Throwable $exception) {
            Log::channel('yak')->warning('Repository card could not be published', ['thread_id' => $threadId, 'error' => $exception->getMessage()]);
        }
    }
}
