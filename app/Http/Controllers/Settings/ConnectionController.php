<?php

namespace App\Http\Controllers\Settings;

use App\Enums\ConnectionAccountMode;
use App\Enums\ConnectionAuth;
use App\Enums\ConnectionKind;
use App\Exceptions\ClaudeCliException;
use App\Exceptions\ConnectionRefused;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\StoreConnectionRequest;
use App\Http\Requests\Settings\UpdateConnectionRequest;
use App\Http\Resources\Redesign\ConnectionsPageData;
use App\Models\Connection;
use App\Models\ConnectionCredential;
use App\Models\User;
use App\Services\Connections\ConnectionAccess as ConnectionAccessCheck;
use App\Services\Connections\ConnectionToolsChecker;
use App\Services\Connections\LinearConnectionRow;
use App\Services\Connections\SafeAddress;
use App\Services\McpServerReader;
use App\Support\Docs;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Settings, Connections. Admins add, change, check and remove connections; each person signs in for themselves.
 */
class ConnectionController extends Controller
{
    public function __construct(private readonly ConnectionToolsChecker $checker, private readonly SafeAddress $safeAddress) {}

    public function index(Request $request, McpServerReader $legacy): Response
    {
        $viewer = $request->user() ?? abort(401);
        app(LinearConnectionRow::class)->ensure();

        return Inertia::render('Settings/Connections', [
            'connections' => ConnectionsPageData::rows($viewer),
            'people' => ConnectionsPageData::people(),
            'canManage' => $viewer->isAdmin(),
            'legacyServers' => Inertia::defer(fn (): array => $this->legacyServers($legacy), 'legacy'),
            'docsUrl' => Docs::url('connections'),
        ]);
    }

    public function store(StoreConnectionRequest $request): RedirectResponse|\Symfony\Component\HttpFoundation\Response
    {
        $viewer = $request->user() ?? abort(401);
        $data = $request->validated();

        try {
            $this->safeAddress->assertAllowed($data['url']);
        } catch (ConnectionRefused $exception) {
            return back()->withErrors(['url' => $exception->getMessage()]);
        }

        $connection = Connection::query()->create([
            'name' => $data['name'],
            'slug' => $this->uniqueSlug($data['name']),
            'description' => $data['description'] ?? null,
            'kind' => ConnectionKind::Mcp,
            'url' => $data['url'],
            'auth' => $data['auth'],
            'account_mode' => $data['account_mode'],
            'access' => $data['access'],
            'is_sensitive' => $data['is_sensitive'],
            'oauth_client' => $this->oauthClient($data),
            'created_by_user_id' => $viewer->id,
        ]);
        $connection->users()->sync($data['user_ids'] ?? []);

        if ($connection->auth === ConnectionAuth::Token) {
            $this->storeToken($connection, $viewer, (string) $data['token']);
        }

        if ($connection->auth === ConnectionAuth::Oauth) {
            return Inertia::location(route('connections.sign-in', $connection));
        }

        if ($this->checker->check($connection, $viewer)) {
            $this->checker->allowReadOnly($connection);

            return back()->with('success', $connection->name . ' is connected.');
        }

        return back()->with('error', (string) $connection->last_error);
    }

    public function update(UpdateConnectionRequest $request, Connection $connection): RedirectResponse
    {
        $viewer = $request->user() ?? abort(401);
        $data = $request->validated();

        if (! $viewer->isAdmin()) {
            // A person's own token for a personal-account connection is the only change a member may make.
            abort_unless(array_keys($data) === ['token']
                && $connection->account_mode === ConnectionAccountMode::Personal
                && $connection->auth === ConnectionAuth::Token
                && app(ConnectionAccessCheck::class)->mayUse($viewer, $connection), 403);
        }

        if (isset($data['url']) && $connection->kind === ConnectionKind::Mcp) {
            try {
                $this->safeAddress->assertAllowed($data['url']);
            } catch (ConnectionRefused $exception) {
                return back()->withErrors(['url' => $exception->getMessage()]);
            }
        }

        $movesSignIns = $connection->kind === ConnectionKind::Mcp && (
            (isset($data['url']) && $data['url'] !== $connection->url)
            || (isset($data['auth']) && $data['auth'] !== $connection->auth->value)
        );

        // Sign-ins were given to the old address; a new address never receives them.
        if ($movesSignIns) {
            $connection->credentials()->delete();
            $connection->forceFill(['oauth_client' => null])->save();
        }

        if (array_key_exists('token', $data) && filled($data['token'])) {
            $this->storeToken($connection, $viewer, (string) $data['token']);
        }

        $fields = array_intersect_key($data, array_flip(['name', 'description', 'access', 'is_sensitive', 'is_active', 'allowed_tools']));

        if ($connection->kind === ConnectionKind::Mcp) {
            $fields += array_intersect_key($data, array_flip(['url', 'auth', 'account_mode']));
        }

        if (array_key_exists('oauth_client_id', $data) || array_key_exists('oauth_client_secret', $data)) {
            $fields['oauth_client'] = $this->oauthClient($data);
        }

        if ($fields !== []) {
            $connection->fill($fields)->save();
        }

        if (isset($data['user_ids'])) {
            $connection->users()->sync($data['user_ids']);
        }

        // A switch on the page already shows its new state; only the form, a token and lost sign-ins need a sentence.
        return $movesSignIns || array_key_exists('name', $data) || array_key_exists('token', $data)
            ? back()->with('success', $connection->name . ' is saved.' . ($movesSignIns ? ' Everybody signs in again, because the address changed.' : ''))
            : back();
    }

    public function destroy(Request $request, Connection $connection): RedirectResponse
    {
        abort_unless($request->user()?->isAdmin() === true, 403);

        if ($connection->kind === ConnectionKind::Linear) {
            return back()->with('error', 'Linear stays in the list. Turn it off, or disconnect it in the Linear settings.');
        }

        $connection->delete();

        return back()->with('success', $connection->name . ' is removed.');
    }

    public function check(Request $request, Connection $connection): RedirectResponse
    {
        $viewer = $request->user() ?? abort(401);
        abort_unless($viewer->isAdmin(), 403);

        if ($this->checker->check($connection, $viewer)) {
            if ($connection->allowed_tools === null) {
                $this->checker->allowReadOnly($connection);
            }

            return back()->with('success', $connection->name . ' answered with ' . count($connection->tools ?? []) . ' tools.');
        }

        return back()->with('error', (string) $connection->last_error);
    }

    private function uniqueSlug(string $name): string
    {
        $base = Str::limit(Str::slug($name) ?: 'connection', 36, '');
        $slug = $base;

        for ($number = 2; Connection::query()->where('slug', $slug)->exists(); $number++) {
            $slug = $base . '-' . $number;
        }

        return $slug;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{client_id: string, client_secret: ?string}|null
     */
    private function oauthClient(array $data): ?array
    {
        return filled($data['oauth_client_id'] ?? null)
            ? ['client_id' => (string) $data['oauth_client_id'], 'client_secret' => $data['oauth_client_secret'] ?? null]
            : null;
    }

    private function storeToken(Connection $connection, User $person, string $token): void
    {
        ConnectionCredential::query()->updateOrCreate(
            ['connection_id' => $connection->id, 'user_id' => $connection->account_mode === ConnectionAccountMode::Personal ? $person->id : null],
            ['secret' => ['token' => $token], 'expires_at' => null, 'broken_at' => null],
        );
    }

    /**
     * Servers of the host file and of the command line tool: every sandbox gets their tokens. A server with the same
     * name as an active connection is not written to the sandbox, so it is not listed.
     *
     * @return list<array<string, mixed>>
     */
    private function legacyServers(McpServerReader $reader): array
    {
        $names = Connection::query()->where('is_active', true)->pluck('slug')->merge(Connection::query()->where('is_active', true)->pluck('name'))->map(fn (string $name): string => Str::lower($name));

        try {
            $servers = $reader->deployServers()->concat($reader->userServers());
        } catch (ClaudeCliException $exception) {
            session()->flash('error', $exception->getMessage());
            $servers = $reader->deployServers();
        }

        return array_values($servers
            ->reject(fn ($server): bool => $names->contains(Str::lower($server->name)) || Str::lower($server->name) === 'linear')
            ->map(fn ($server): array => $server->toArray())
            ->all());
    }
}
