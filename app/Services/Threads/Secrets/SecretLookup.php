<?php

namespace App\Services\Threads\Secrets;

use App\Enums\ThreadSandboxState;
use App\Models\Thread;
use App\Models\ThreadSecret;
use App\Models\ThreadSecretSandbox;
use App\Services\Threads\ActiveRequester;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Collection;

/**
 * Answers the broker's proxy: which hidden keys the sandbox at an address may use on a website right now.
 */
class SecretLookup
{
    public function __construct(private readonly ThreadSecrets $secrets, private readonly ActiveRequester $requesters) {}

    /**
     * Null when no key of the sandbox's thread is approved for the website. An empty list when one is, and it pauses
     * because the running work is not that of the person who approved it. A program that a teammate's turn left running in
     * the sandbox counts as the work that runs now: they share one sandbox.
     *
     * @return list<array{placeholder: string, value: string}>|null
     */
    public function for(string $host, string $containerIp): ?array
    {
        $holder = $this->holderAt($containerIp);

        if ($holder === null) {
            return null;
        }

        $approved = $this->secrets->activeFor($holder)->filter(fn (ThreadSecret $secret): bool => $secret->value !== null && in_array($host, $secret->hosts, true));

        if ($approved->isEmpty()) {
            return null;
        }

        $workers = $approved->contains(fn (ThreadSecret $secret): bool => $secret->audience === 'person') ? $this->peopleAtWork($holder) : collect();

        return array_values($approved
            ->filter(fn (ThreadSecret $secret): bool => $secret->audience === 'thread' || ($secret->user_id !== null && $workers->isNotEmpty() && $workers->every(fn (?int $id): bool => $id === $secret->user_id)))
            ->map(fn (ThreadSecret $secret): array => ['placeholder' => ThreadSecrets::placeholder($secret, (string) $holder->sandbox_container), 'value' => (string) $secret->value])
            ->all());
    }

    /**
     * The open thread whose sandbox runs at the address. An address can be given to another container later, so the row
     * counts only while the thread still has the container the keys were written to.
     */
    private function holderAt(string $containerIp): ?Thread
    {
        $rows = ThreadSecretSandbox::query()->where('container_ip', $containerIp)->latest('updated_at')->get();

        foreach ($rows as $row) {
            $thread = Thread::query()->withoutGlobalScopes()->find($row->thread_id);

            if ($thread !== null && $thread->isOpen() && $thread->sandbox_state === ThreadSandboxState::Running && $thread->sandbox_container === $row->container) {
                return $thread;
            }
        }

        return null;
    }

    /**
     * For whom the threads in this sandbox work now: a research sub-thread shares the sandbox of its parent. Null stands
     * for work that nobody asked for.
     *
     * @return Collection<int, int|null>
     */
    private function peopleAtWork(Thread $holder): Collection
    {
        return Thread::query()->withoutGlobalScopes()->where('parent_thread_id', $holder->id)->where('sandbox_container', $holder->sandbox_container)->get()
            ->prepend($holder)
            ->filter(fn (Thread $thread): bool => ThreadTurns::activeTurn($thread) !== null)
            ->map(fn (Thread $thread): ?int => $this->requesters->for($thread)?->id)
            ->values()
            ->toBase();
    }
}
