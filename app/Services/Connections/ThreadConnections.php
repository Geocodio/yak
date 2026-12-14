<?php

namespace App\Services\Connections;

use App\Enums\ConnectionAccess as Access;
use App\Jobs\Connections\CheckConnectionJob;
use App\Models\Connection;
use App\Models\Thread;
use App\Services\Threads\ThreadAccess;
use Illuminate\Support\Str;

/**
 * The connections a thread's runner offers to the agent. A thread under the limits of a public repo is offered none.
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
        if ($thread->hasPublicRepoLimits()) {
            return [];
        }

        app(LinearConnectionRow::class)->ensure();
        $peopleIds = app(ThreadAccess::class)->peopleWhoCanSee($thread)->pluck('id');

        // A shared connection whose tools were never read, or not for a day, is read in the background for the next thread.
        Connection::query()->where('is_active', true)->where('account_mode', 'shared')
            ->where(fn ($query) => $query->whereNull('tools_checked_at')->orWhere('tools_checked_at', '<', now()->subDay()))
            ->pluck('id')->each(fn (int $id) => CheckConnectionJob::dispatch($id)->afterCommit());

        $entries = Connection::query()
            ->where('is_active', true)
            ->where(fn ($query) => $query->where('access', Access::Everyone->value)
                ->orWhereHas('users', fn ($users) => $users->whereIn('users.id', $peopleIds)))
            ->orderBy('id')
            ->get()
            ->map(fn (Connection $connection): array => [
                'slug' => $connection->slug,
                'name' => $connection->name,
                'tools' => $this->toolsOf($connection),
            ])
            ->filter(fn (array $entry): bool => $entry['tools'] !== [])
            ->all();

        return array_values($entries);
    }

    /**
     * @return list<array{name: string, description: string, inputSchema: array<string, mixed>|object}>
     */
    private function toolsOf(Connection $connection): array
    {
        $tools = [];

        foreach ($connection->tools ?? [] as $tool) {
            if ($connection->allowed_tools !== null && ! Str::is($connection->allowed_tools, $tool['name'])) {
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
