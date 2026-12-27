<?php

namespace App\Services\Connections;

use App\Enums\ConnectionAccess as Access;
use App\Enums\ConnectionsOffReason;
use App\Jobs\Connections\CheckConnectionJob;
use App\Models\Connection;
use App\Models\Thread;
use App\Models\User;
use App\Services\Automations\ConnectionToolKind;
use App\Services\Threads\PublicRepos\PublicRepoConnectionGate;
use App\Services\Threads\ThreadAccess;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The connections a thread's runner offers to the agent. A thread under the limits of a public repo is offered none while
 * {@see PublicRepoConnectionGate} says off, except the tools of Sentry that read in the thread of a Sentry alert.
 */
class ThreadConnections
{
    private const DESCRIPTION_LIMIT = 500;

    /**
     * The `connections` entry of the runner start line: slug, name and tools of each connection that somebody in the thread may use, never a token or an address. The call itself checks the person again.
     *
     * @return list<array{slug: string, name: string, tools: list<array{name: string, description: string, inputSchema: array<string, mixed>|object}>}>
     */
    public function startLine(Thread $thread): array
    {
        if ($this->isOff($thread) && app(PublicRepoConnectionGate::class)->sentryKeptOn($thread)->isEmpty()) {
            return [];
        }

        app(LinearConnectionRow::class)->ensure();

        // A shared connection whose tools were never read, or not for a day, is read in the background for the next thread.
        Connection::query()->where('is_active', true)->where('account_mode', 'shared')
            ->where(fn ($query) => $query->whereNull('tools_checked_at')->orWhere('tools_checked_at', '<', now()->subDay()))
            ->pluck('id')->each(fn (int $id) => DB::afterCommit(fn () => rescue(fn () => CheckConnectionJob::dispatch($id))));

        return $this->offered($thread);
    }

    /**
     * Whether the thread is offered Sentry while its other connections are off. The page and the prompt say so from the
     * list that the runner gets, so they never promise a Sentry without a tool that Yak may use.
     */
    public function isOnlySentryOn(Thread $thread): bool
    {
        return $this->isOff($thread) && $this->offered($thread) !== [];
    }

    /**
     * Changes when the thread gains or loses a connection or a tool. A runner keeps the tools it started with, so a
     * live runner with another fingerprint offers the wrong ones. A new description of the same tool does not count.
     *
     * @param  list<array{slug: string, name: string, tools: list<array{name: string, description: string, inputSchema: array<string, mixed>|object}>}>|null  $startLine  the entries a runner starts with; worked out now when left out
     */
    public function fingerprint(Thread $thread, ?array $startLine = null): string
    {
        $tools = [];

        foreach ($startLine ?? $this->offered($thread) as $entry) {
            $names = array_column($entry['tools'], 'name');
            sort($names);
            $tools[$entry['slug']] = $names;
        }

        ksort($tools);

        return hash('sha256', (string) json_encode($tools));
    }

    /**
     * A runner may start in a request or under the thread's lock, so a person's access is read from the cache alone. An
     * access that was not read lately does not take the offer away: each call asks GitHub itself before it runs.
     */
    private function isOff(Thread $thread): bool
    {
        $gate = app(PublicRepoConnectionGate::class);

        if (($gate->offReason($thread)['reason'] ?? null) === ConnectionsOffReason::PersonWithoutWriteAccess) {
            $gate->warm($thread);
        }

        return $gate->offReason($thread, passesUnread: true) !== null;
    }

    /**
     * @return list<array{slug: string, name: string, tools: list<array{name: string, description: string, inputSchema: array<string, mixed>|object}>}>
     */
    private function offered(Thread $thread): array
    {
        $keptOn = $this->isOff($thread) ? app(PublicRepoConnectionGate::class)->sentryKeptOn($thread)->modelKeys() : null;

        if ($keptOn === []) {
            return [];
        }

        $peopleIds = app(ThreadAccess::class)->peopleWhoCanSee($thread)->pluck('id');

        return $this->entries($peopleIds, $keptOn, isReadOnly: $keptOn !== null);
    }

    /**
     * What a person's private conversation with Yak gets: the connections they may use, with only the tools that read,
     * because nobody approves a step there.
     *
     * @return list<array{slug: string, name: string, tools: list<array{name: string, description: string, inputSchema: array<string, mixed>|object}>}>
     */
    public function forPerson(User $person): array
    {
        return $this->entries(collect([$person->id]), null, isReadOnly: true);
    }

    /**
     * @param  Collection<int, int>  $peopleIds
     * @param  array<array-key, int|string>|null  $only  the ids of the connections to look at; null for all
     * @return list<array{slug: string, name: string, tools: list<array{name: string, description: string, inputSchema: array<string, mixed>|object}>}>
     */
    private function entries(Collection $peopleIds, ?array $only, bool $isReadOnly): array
    {
        $entries = Connection::query()
            ->where('is_active', true)
            ->when($only !== null, fn ($query) => $query->whereKey($only))
            ->where(fn ($query) => $query->where('access', Access::Everyone->value)
                ->orWhereHas('users', fn ($users) => $users->whereIn('users.id', $peopleIds)))
            ->orderBy('id')
            ->get()
            ->map(fn (Connection $connection): array => [
                'slug' => $connection->slug,
                'name' => $connection->name,
                'tools' => $this->toolsOf($connection, isReadOnly: $isReadOnly),
            ])
            ->filter(fn (array $entry): bool => $entry['tools'] !== [])
            ->all();

        return array_values($entries);
    }

    /**
     * @return list<array{name: string, description: string, inputSchema: array<string, mixed>|object}>
     */
    private function toolsOf(Connection $connection, bool $isReadOnly): array
    {
        $tools = [];

        foreach ($connection->tools ?? [] as $tool) {
            if ($connection->allowed_tools !== null && ! Str::is($connection->allowed_tools, $tool['name'])) {
                continue;
            }

            if ($isReadOnly && ! app(ConnectionToolKind::class)->isRead($connection, $tool['name'])) {
                continue;
            }

            $tools[] = [
                'name' => $tool['name'],
                'description' => Str::limit($tool['description'], self::DESCRIPTION_LIMIT, ''),
                'inputSchema' => $tool['inputSchema'] ? ToolSchema::restoreEmptyObjects($tool['inputSchema']) : ['type' => 'object'],
            ];
        }

        return $tools;
    }
}
