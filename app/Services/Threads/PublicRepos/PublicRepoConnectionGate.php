<?php

namespace App\Services\Threads\PublicRepos;

use App\Enums\ConnectionsOffReason;
use App\Enums\ThreadSource;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Services\CoOwner\GitHubWriteAccess;
use App\Services\Remote\RemoteAudience;
use App\Services\Threads\TurnOrigin;
use Illuminate\Support\Str;

/**
 * Connections stay on in a public-repo thread for a turn when a person started the thread, every person in it has write
 * access, and the turn comes from a person. Anything unknown counts as closed.
 */
class PublicRepoConnectionGate
{
    private const array PERSON_SOURCES = [ThreadSource::Dashboard, ThreadSource::Cli, ThreadSource::Teleport];

    /**
     * Null when connections are on. A request passes `$mayAskGitHub = false` and reads the cache only; a queued job passes true.
     * With `$passesUnread`, an access that is not in the cache (never read, or stale) does not close the gate: only for a
     * check in front of a job that asks GitHub before it does anything.
     *
     * @return array{reason: ConnectionsOffReason, text: string}|null
     */
    public function offReason(Thread $thread, bool $mayAskGitHub = false, bool $passesUnread = false): ?array
    {
        if (! $thread->hasPublicRepoLimits()) {
            return null;
        }

        $origin = TurnOrigin::for($thread);

        if (! in_array($thread->source, self::PERSON_SOURCES, true)) {
            return $this->off(ConnectionsOffReason::StartedByOutside, $this->startLabel($thread));
        }

        if (! $origin->isPerson()) {
            return $this->off(ConnectionsOffReason::TurnNotFromPerson, $origin->label());
        }

        $repository = Repository::query()->where('slug', $thread->repo)->first();
        $people = $this->people($thread, $origin->authorIds());

        if ($repository === null || $people === []) {
            return $this->off(ConnectionsOffReason::PersonWithoutWriteAccess, Str::before($people[0]->name ?? 'Yak', ' '));
        }

        foreach ($people as $person) {
            if (! $this->hasWrite($repository, $person, $mayAskGitHub) && ! ($passesUnread && GitHubWriteAccess::isUnread($repository, $person))) {
                return $this->off(ConnectionsOffReason::PersonWithoutWriteAccess, Str::before($person->name, ' '));
            }
        }

        return null;
    }

    /** Asks for the access of every person in the thread in the background, so a page can show the answer next time. */
    public function warm(Thread $thread): void
    {
        $repository = Repository::query()->where('slug', $thread->repo)->first();

        if ($repository === null) {
            return;
        }

        foreach ($this->people($thread, TurnOrigin::for($thread)->authorIds()) as $person) {
            if (! GitHubWriteAccess::isCachedWrite($repository, $person)) {
                app(GitHubWriteAccess::class)->forPage($repository, $person, RemoteAudience::forThread($thread));
            }
        }
    }

    /**
     * @param  list<int>  $authorIds  who wrote the messages of the turn
     * @return list<User> the owner first, then everybody who acted in the thread, then the authors of the turn
     */
    private function people(Thread $thread, array $authorIds): array
    {
        $owner = $thread->rootThread()->owner;
        $people = $owner === null ? [] : [$owner->id => $owner];

        foreach ($thread->participants()->with('user')->get() as $participant) {
            $people[$participant->user_id] ??= $participant->user;
        }

        foreach (User::query()->whereIn('id', $authorIds)->get() as $author) {
            $people[$author->id] ??= $author;
        }

        return array_values(array_filter($people));
    }

    private function hasWrite(Repository $repository, User $person, bool $mayAskGitHub): bool
    {
        return $mayAskGitHub
            ? app(GitHubWriteAccess::class)->check($repository, $person) === 'write'
            : GitHubWriteAccess::isCachedWrite($repository, $person);
    }

    private function startLabel(Thread $thread): string
    {
        return match ($thread->source) {
            ThreadSource::Sentry => 'a Sentry alert',
            ThreadSource::Automation => 'an automation',
            ThreadSource::Github => 'a review request',
            ThreadSource::Slack => 'Slack',
            ThreadSource::Linear => 'Linear',
            ThreadSource::Email => 'email',
            default => 'Yak',
        };
    }

    /** @return array{reason: ConnectionsOffReason, text: string} */
    private function off(ConnectionsOffReason $reason, string $subject): array
    {
        return ['reason' => $reason, 'text' => $reason->text($subject)];
    }
}
