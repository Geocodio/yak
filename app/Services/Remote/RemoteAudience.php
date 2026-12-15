<?php

namespace App\Services\Remote;

use App\Events\RemoteDataChanged;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\ThreadPageRevision;
use Throwable;

/**
 * Who to tell when outside data or an action run changes. A thread audience reloads thread pages through
 * {@see ThreadPageRevision}; a user or repository audience broadcasts {@see RemoteDataChanged} with the
 * names of the Inertia props to reload.
 */
final readonly class RemoteAudience
{
    /**
     * @param  'user'|'repository'|'thread'  $kind
     * @param  list<string>  $props
     */
    private function __construct(public string $kind, public int $id, public array $props) {}

    /**
     * @param  list<string>  $props
     */
    public static function forUser(User|int $user, array $props = []): self
    {
        return new self('user', $user instanceof User ? $user->id : $user, $props);
    }

    /**
     * @param  list<string>  $props
     */
    public static function forRepository(Repository|int $repository, array $props = []): self
    {
        return new self('repository', $repository instanceof Repository ? $repository->id : $repository, $props);
    }

    /**
     * @param  list<string>  $props
     */
    public static function forThread(Thread|int $thread, array $props = []): self
    {
        return new self('thread', $thread instanceof Thread ? (int) $thread->getKey() : $thread, $props);
    }

    /**
     * The private channel a user or repository audience listens on; null for a thread.
     */
    public function channel(): ?string
    {
        return $this->kind === 'thread' ? null : "{$this->kind}.{$this->id}";
    }

    /**
     * A failure to tell anyone is reported, never thrown: the page still catches up by polling.
     */
    public function notify(): void
    {
        try {
            if ($this->kind === 'thread') {
                ThreadPageRevision::bump($this->id);

                return;
            }

            event(new RemoteDataChanged((string) $this->channel(), $this->props));
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
