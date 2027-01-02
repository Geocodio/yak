<?php

namespace App\Services\Automations;

use App\Models\Automation;
use App\Models\Connection;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Services\Connections\ConnectionAccess;
use App\Services\McpServerReader;
use App\Services\Remote\RemoteAudience;
use App\Services\Remote\RemoteRead;
use App\Services\Threads\Repos\RepositoryAccess;
use App\Services\Threads\ThreadAccess;
use Illuminate\Support\Facades\Cache;

/**
 * What an automation could use, as one person may see it: repositories, the connections and tools they may use, other
 * automations, people and the team limits. It reads only the database and caches; nothing here waits on an outside
 * service. Owner: setup.
 *
 * @phpstan-type Tool array{name: string, kind: string, description: string}
 * @phpstan-type Inventory array{
 *     repositories: array<int, array{slug: string, default_branch: string|null, ci_system: string|null, is_public: bool, automation_pr_budget: int}>,
 *     connections: array<int, array{slug: string, name: string, tools: array<int, Tool>}>,
 *     automations: array<int, array{name: string, trigger: string, is_active: bool, repositories: array<int, string>}>,
 *     people: array<int, string>,
 *     team: array{defaults: array<string, int|string>, ceilings: array<string, int>},
 *     is_admin: bool,
 * }
 */
class AutomationInventory
{
    private const CACHE_SECONDS = 60;

    public function __construct(
        private readonly ConnectionAccess $access,
        private readonly ConnectionToolKind $toolKind,
        private readonly AutomationAccess $automationAccess,
        private readonly Guardrails $guardrails,
    ) {}

    /**
     * @param  bool  $fresh  skip the minute of cache, as a check right before a person turns something on does
     * @param  Thread|null  $thread  the conversation that reads it: then it names only the repositories that everyone who asked there can open
     * @return Inventory
     */
    public function for(User $person, bool $fresh = false, ?Thread $thread = null): array
    {
        $key = "automation-inventory:{$person->id}";

        if ($fresh) {
            Cache::forget($key);
        }

        /** @var Inventory $inventory */
        $inventory = Cache::remember($key, self::CACHE_SECONDS, fn (): array => $this->build($person));

        return $thread === null ? $inventory : $this->openToReadersOfHandedOver($thread, $this->openToEveryoneIn($thread, $inventory));
    }

    /**
     * @param  Inventory  $inventory
     * @return Inventory
     */
    private function openToEveryoneIn(Thread $thread, array $inventory): array
    {
        $named = [...array_column($inventory['repositories'], 'slug'), ...array_merge(...array_column($inventory['automations'], 'repositories'))];
        $open = app(RepositoryAccess::class)->slugsOpenToEveryoneIn($thread, array_values(array_unique($named)));

        return [
            ...$inventory,
            'repositories' => array_values(array_filter($inventory['repositories'], fn (array $repository): bool => in_array($repository['slug'], $open, true))),
            // An automation that works in a closed repository can say in its name what that one is about.
            'automations' => array_values(array_filter($inventory['automations'], fn (array $automation): bool => array_diff($automation['repositories'], $open) === [])),
        ];
    }

    /**
     * The new owner of a conversation did not choose who reads it: the earlier one did. So after a handover it names only the
     * connections and automations that everybody who can read it may see. The repositories of a team thread are checked only
     * for the earlier owners: every team setup thread names those of its owner, and one teammate without access to GitHub
     * would leave none to propose for.
     *
     * @param  Inventory  $inventory
     * @return Inventory
     */
    private function openToReadersOfHandedOver(Thread $thread, array $inventory): array
    {
        $formerOwnerIds = $thread->rootThread()->former_owner_ids;

        if ($formerOwnerIds === null) {
            return $inventory;
        }

        foreach (app(ThreadAccess::class)->peopleWhoCanSee($thread)->get() as $person) {
            $theirs = $this->for($person);
            // An entry differs when it names a repository that they cannot open, so it goes as a whole.
            $inventory['connections'] = array_values(array_filter($inventory['connections'], fn (array $entry): bool => in_array($entry, $theirs['connections'], true)));
            $inventory['automations'] = array_values(array_filter($inventory['automations'], fn (array $entry): bool => in_array($entry, $theirs['automations'], true)));

            if ($thread->isPrivate() || in_array($person->id, $formerOwnerIds, true)) {
                $inventory['repositories'] = array_values(array_filter($inventory['repositories'], fn (array $entry): bool => in_array($entry, $theirs['repositories'], true)));
            }
        }

        return $inventory;
    }

    /**
     * The MCP servers, read from the cache that a queued job fills: `claude mcp list` never runs in a request.
     *
     * @return array{state: string, servers: list<array{name: string, source: string}>}
     */
    public function mcpServers(User $person): array
    {
        $read = RemoteRead::read(
            'automation-inventory:mcp-servers',
            3600,
            static fn (): array => app(McpServerReader::class)->all()->map(fn ($server): array => ['name' => $server->name, 'source' => $server->source])->values()->all(),
            RemoteAudience::forUser($person),
        );

        /** @var list<array{name: string, source: string}> $servers */
        $servers = is_array($read['data']) ? $read['data'] : [];

        return ['state' => $read['state'], 'servers' => $servers];
    }

    /**
     * The tools that change something in a connection the person may use, by the name that `allowed_writes` keeps.
     *
     * @param  Inventory  $inventory
     * @return list<string>
     */
    public function writeToolNames(array $inventory): array
    {
        $names = [];

        foreach ($inventory['connections'] as $connection) {
            foreach ($connection['tools'] as $tool) {
                if ($tool['kind'] === 'write') {
                    $names[] = "{$connection['slug']}.{$tool['name']}";
                }
            }
        }

        return $names;
    }

    /**
     * @return Inventory
     */
    private function build(User $person): array
    {
        $connections = [];

        foreach (Connection::query()->where('is_active', true)->orderBy('name')->get() as $connection) {
            if (! $this->access->mayUse($person, $connection)) {
                continue;
            }

            $connections[] = [
                'slug' => $connection->slug,
                'name' => $connection->name,
                'tools' => collect($connection->tools ?? [])->map(fn (array $tool): array => [
                    'name' => (string) $tool['name'],
                    'kind' => $this->toolKind->isRead($connection, (string) $tool['name']) ? 'read' : 'write',
                    'description' => mb_substr($tool['description'], 0, 200),
                ])->values()->all(),
            ];
        }

        return [
            'repositories' => Repository::query()->selectable()->where('is_active', true)->orderBy('slug')->get()->filter(fn (Repository $repository): bool => $this->automationAccess->mayOpenRepository($person, $repository->slug))->map(fn (Repository $repository): array => [
                'slug' => $repository->slug,
                'default_branch' => $repository->default_branch,
                'ci_system' => $repository->ci_system,
                'is_public' => $repository->isPublicOnGitHub(),
                'automation_pr_budget' => $repository->automation_pr_budget,
            ])->all(),
            'connections' => $connections,
            'automations' => $this->automationAccess->visibleTo(Automation::query(), $person)->where('is_draft', false)->orderBy('name')->get()->map(fn (Automation $automation): array => [
                'name' => $automation->name,
                'trigger' => $automation->trigger->value,
                'is_active' => $automation->is_active,
                'repositories' => $this->automationAccess->openAmong(array_values(array_filter($automation->repositories ?: [$automation->repository], is_string(...))), $person),
            ])->all(),
            'people' => User::query()->orderBy('name')->pluck('name')->all(),
            'team' => ['defaults' => $this->guardrails->defaults(), 'ceilings' => $this->guardrails->ceilings()],
            'is_admin' => $person->isAdmin(),
        ];
    }
}
