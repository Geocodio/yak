<?php

namespace App\Http\Resources\Redesign;

use App\Enums\ConnectionAccountMode;
use App\Enums\ConnectionAuth;
use App\Enums\ConnectionKind;
use App\Models\Connection;
use App\Models\ConnectionCall;
use App\Models\ConnectionCredential;
use App\Models\LinearOauthConnection;
use App\Models\Thread;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * The rows of Settings, Connections. The array shapes are the source of truth for `resources/js/types/connections.ts`.
 *
 * @phpstan-type ConnectionTool array{name: string, description: string, isAllowed: bool, isReadOnly: bool}
 * @phpstan-type ConnectionUse array{id: int, person: ?string, tool: string, isInThread: bool, threadTitle: ?string, threadUrl: ?string, at: string, isError: bool, error: ?string}
 * @phpstan-type ConnectionRow array{id: string, name: string, slug: string, description: ?string, kind: string, url: ?string, auth: string, accountMode: string, access: string, isSensitive: bool, isActive: bool, status: 'works'|'needs_sign_in'|'broken'|'off', lastError: ?string, toolsCheckedAt: ?string, tools: list<ConnectionTool>, personIds: list<int>, isSignedIn: bool, canSignIn: bool, canSignOut: bool, canManage: bool, uses: list<ConnectionUse>}
 */
final class ConnectionsPageData
{
    private const USES_SHOWN = 5;

    /**
     * @return list<ConnectionRow>
     */
    public static function rows(User $viewer): array
    {
        $connections = Connection::query()->with('users:id')->orderBy('id')->get();
        $credentials = ConnectionCredential::query()
            ->whereIn('connection_id', $connections->pluck('id'))
            ->where(fn ($query) => $query->whereNull('user_id')->orWhere('user_id', $viewer->id))
            ->get()->groupBy('connection_id');
        $isLinearConnected = LinearOauthConnection::active() !== null;

        $uses = self::usesOf($connections, $viewer);

        $rows = [];

        foreach ($connections as $connection) {
            $rows[] = self::row($connection, $viewer, $credentials->get($connection->id, collect()), $isLinearConnected, $uses->get($connection->id, []));
        }

        return $rows;
    }

    /**
     * @return list<array{id: int, name: string}>
     */
    public static function people(): array
    {
        return array_values(User::query()->orderBy('name')->get(['id', 'name'])->map(fn (User $person): array => ['id' => $person->id, 'name' => $person->name])->all());
    }

    /**
     * @param  Collection<int, ConnectionCredential>  $credentials
     * @param  list<ConnectionUse>  $uses
     * @return ConnectionRow
     */
    private static function row(Connection $connection, User $viewer, Collection $credentials, bool $isLinearConnected, array $uses): array
    {
        $isPersonal = $connection->account_mode === ConnectionAccountMode::Personal;
        $credential = $credentials->first(fn ($candidate): bool => $isPersonal ? $candidate->user_id === $viewer->id : $candidate->user_id === null);
        $isLinear = $connection->kind === ConnectionKind::Linear;
        $isSignedIn = match (true) {
            $isLinear => $isLinearConnected,
            $connection->auth === ConnectionAuth::None => true,
            default => $credential !== null && $credential->broken_at === null,
        };
        $canManage = $viewer->isAdmin();

        return [
            'id' => $connection->public_id,
            'name' => $connection->name,
            'slug' => $connection->slug,
            'description' => $connection->description,
            'kind' => $connection->kind->value,
            'url' => $canManage ? $connection->url : null,
            'auth' => $connection->auth->value,
            'accountMode' => $connection->account_mode->value,
            'access' => $connection->access->value,
            'isSensitive' => $connection->is_sensitive,
            'isActive' => $connection->is_active,
            'status' => match (true) {
                ! $connection->is_active => 'off',
                ! $isSignedIn => 'needs_sign_in',
                $connection->last_error !== null => 'broken',
                default => 'works',
            },
            'lastError' => $canManage || $connection->last_error === null ? $connection->last_error : $connection->name . ' did not pass its last check.',
            'toolsCheckedAt' => $connection->tools_checked_at?->toIso8601String(),
            'tools' => array_map(fn (array $tool): array => [
                'name' => $tool['name'],
                'description' => $tool['description'],
                'isAllowed' => $connection->allowed_tools === null || Str::is($connection->allowed_tools, $tool['name']),
                'isReadOnly' => ($tool['isReadOnly'] ?? false) === true,
            ], $connection->tools ?? []),
            'personIds' => array_values($connection->users->pluck('id')->map(fn ($id): int => (int) $id)->all()),
            'isSignedIn' => $isSignedIn,
            'canSignIn' => $connection->auth !== ConnectionAuth::None && ($isLinear ? $canManage : ($isPersonal || $canManage)),
            'canSignOut' => $credential !== null && ($isPersonal || $canManage),
            'canManage' => $canManage,
            'uses' => $uses,
        ];
    }

    /**
     * The last uses of every connection the viewer may see them for, in two queries however many connections there are.
     * An admin sees all uses; a member sees their own uses of personal connections.
     *
     * @param  Collection<int, Connection>  $connections
     * @return Collection<int, list<ConnectionUse>>
     */
    private static function usesOf(Collection $connections, User $viewer): Collection
    {
        $isAdmin = $viewer->isAdmin();
        $visibleIds = $connections->filter(fn (Connection $connection): bool => $isAdmin || $connection->account_mode === ConnectionAccountMode::Personal)->pluck('id');

        $ranked = ConnectionCall::query()
            ->selectRaw('connection_calls.*, ROW_NUMBER() OVER (PARTITION BY connection_id ORDER BY id DESC) AS position')
            ->whereIn('connection_id', $visibleIds)
            ->when(! $isAdmin, fn ($query) => $query->where('user_id', $viewer->id));
        $calls = ConnectionCall::query()->fromSub($ranked, 'connection_calls')->where('position', '<=', self::USES_SHOWN)
            ->with('user:id,name')->orderByDesc('id')->get();
        $threads = Thread::query()->withoutGlobalScopes()->visibleTo($viewer)->whereIn('id', $calls->pluck('thread_id')->filter())->get()->keyBy('id');

        return $calls->groupBy('connection_id')->map(fn (Collection $group): array => array_values($group->map(fn (ConnectionCall $call): array => [
            'id' => $call->id,
            'person' => $call->user?->name,
            'tool' => $call->tool,
            'isInThread' => $call->thread_id !== null,
            'threadTitle' => $threads->get($call->thread_id)?->title,
            'threadUrl' => $call->thread_id !== null && $threads->has($call->thread_id) ? route('threads.show', $threads->get($call->thread_id), false) : null,
            'at' => $call->created_at?->toIso8601String() ?? '',
            'isError' => $call->is_error,
            'error' => $call->error,
        ])->all()));
    }
}
