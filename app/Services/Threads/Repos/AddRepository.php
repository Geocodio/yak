<?php

namespace App\Services\Threads\Repos;

use App\DataTransferObjects\AddRepositoryOutcome;
use App\Enums\RepositoryRole;
use App\Enums\RepositorySetupStatus;
use App\Events\ThreadRepositoryChanged;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\PublicRepos\RepositoryMix;
use Throwable;

/**
 * Adds a repository to a running thread on Claude's request. Nothing is cloned and no row
 * is created for a repository Yak cannot reach.
 */
class AddRepository
{
    public function __construct(
        private readonly RepositoryAccess $access,
        private readonly SandboxManager $sandboxes,
        private readonly ThreadGitHubCredentials $credentials,
        private readonly ExtraRepositorySetup $setup,
        private readonly RepositoryCardPublisher $cards,
        private readonly RepositoryMix $mix,
        private readonly ThreadRepositoryRoles $roles,
    ) {}

    public function add(Thread $thread, string $slug, RepositoryRole $role, string $reason): AddRepositoryOutcome
    {
        $slug = trim($slug);

        if ($role === RepositoryRole::Primary || preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $slug) !== 1) {
            return new AddRepositoryOutcome('invalid', message: 'Give a repository as owner/name, with role changes or context.');
        }

        if ($thread->hasPublicRepoLimits()) {
            return new AddRepositoryOutcome('invalid', message: RepositoryMix::LIMITED_THREAD_HAS_NO_EXTRAS);
        }

        if ($thread->is_idea && $role === RepositoryRole::Changes) {
            return new AddRepositoryOutcome('invalid', message: 'An idea only reads repositories. Add it with the role context. The work on it is a new thread that you start with create_thread.');
        }

        // The slug Yak stores for a repository it knows, found by slug or GitHub name, is the one every check and the new row use.
        $lowered = mb_strtolower($slug);
        $slug = Repository::query()->where(fn ($match) => $match->whereRaw('lower(slug) = ?', [$lowered])->orWhereRaw('lower(github_full_name) = ?', [$lowered]))->value('slug') ?? $slug;

        // Nothing about the repository is looked up before everyone who asked here is known to be able to open it.
        $refusal = $this->access->refusalForThread($thread, $slug);

        if ($refusal !== null) {
            return new AddRepositoryOutcome('no_access', message: $refusal);
        }

        $existing = $thread->repositories()->whereRaw('lower(repo) = ?', [mb_strtolower($slug)])->first();

        if ($existing !== null && ! ($role === RepositoryRole::Changes && $existing->role === RepositoryRole::Context)) {
            return new AddRepositoryOutcome('duplicate', $existing->sandbox_path);
        }

        if ($role === RepositoryRole::Changes && $this->mix->isPublic($slug)) {
            return new AddRepositoryOutcome('invalid', message: RepositoryMix::publicChanges($slug));
        }

        if ($existing?->is_context_by_person) {
            return new AddRepositoryOutcome('invalid', message: "A person chose {$slug} as context in this thread, so it stays read only here. Ask them whether you may change it. If they agree, give its work to a sub-thread, which opens its own pull request.");
        }

        if ($existing?->setup_status === RepositorySetupStatus::Failed) {
            return new AddRepositoryOutcome('setup_failed', $existing->sandbox_path, $existing->setup_error);
        }

        if ($existing !== null) {
            $this->roles->promoteToChanges($existing);
            // The change can make the thread wait for its owner; a token that pushes must not stay in the sandbox then.
            $this->credentials->ensureFresh($thread->refresh());

            return new AddRepositoryOutcome('promoted', $existing->sandbox_path);
        }

        $path = ThreadRepository::sandboxPathFor($slug, $role, array_values($thread->repositories()->get()->map(fn (ThreadRepository $repository): string => $repository->sandbox_path)->all()));

        $result = $this->access->check($slug);

        if (! $result->allowed) {
            $this->cards->publishDenied($thread->id, $slug, $role->value, $reason !== '' ? $reason : null, $result);

            return new AddRepositoryOutcome('no_access', message: $result->agentMessage($slug));
        }

        $mkdir = $this->sandboxes->exec($thread, ['mkdir', '-p', ThreadRepository::EXTRAS_ROOT]);

        if ($mkdir->failed()) {
            $stderr = trim($mkdir->errorOutput());

            return new AddRepositoryOutcome('setup_failed', message: 'Could not create ' . ThreadRepository::EXTRAS_ROOT . ' in the sandbox' . ($stderr === '' ? '.' : ": {$stderr}"));
        }

        $repository = $thread->repositories()->create([
            'repo' => $slug,
            'role' => $role,
            'sandbox_path' => $path,
            'setup_status' => RepositorySetupStatus::Pending,
            'added_by' => 'claude',
            'add_reason' => $reason !== '' ? $reason : null,
        ]);
        ThreadRepositoryChanged::dispatch($thread, $repository);

        try {
            $this->credentials->refresh($thread->refresh());
        } catch (Throwable $exception) {
            $repository->update(['setup_status' => RepositorySetupStatus::Failed, 'setup_error' => 'Could not give the sandbox access to the repository.']);
            ThreadRepositoryChanged::dispatch($thread, $repository);

            return new AddRepositoryOutcome('setup_failed', $path, $repository->setup_error);
        }

        $outcome = $this->setup->setUp($thread, $repository);

        return $outcome->status === RepositorySetupStatus::Ready
            ? new AddRepositoryOutcome('added', $path)
            : new AddRepositoryOutcome('setup_failed', $path, $outcome->error);
    }
}
