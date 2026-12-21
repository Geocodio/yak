<?php

use App\Enums\ThreadStatus;
use App\Enums\ThreadVisibility;
use App\Models\Connection;
use App\Models\ConnectionCall;
use App\Models\ConnectionCredential;
use App\Models\LinearOauthConnection;
use App\Models\Thread;
use App\Models\ThreadConnectionRequest;
use App\Models\ThreadConnectionUse;
use App\Models\User;
use App\Services\Connections\ConnectionClientFactory;
use App\Services\Connections\SafeAddress;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__ . '/../../Support/ConnectionHelpers.php';

beforeEach(function () {
    resolveHostsPublicly();
    $this->admin = User::factory()->create(['is_admin' => true]);
    $this->member = User::factory()->create(['is_admin' => false]);
});

function connectionForm(array $overrides = []): array
{
    return [
        'name' => 'Analytics',
        'description' => 'Reads numbers.',
        'url' => 'https://mcp.example.com/mcp',
        'auth' => 'token',
        'token' => 'tok-form-secret-123',
        'account_mode' => 'shared',
        'access' => 'everyone',
        'is_sensitive' => false,
        ...$overrides,
    ];
}

it('lets an admin add a connection, reads its tools and allows the ones that only read', function () {
    fakeMcpServer();

    $this->actingAs($this->admin)->post(route('connections.store'), connectionForm())->assertRedirect();

    $connection = Connection::query()->firstOrFail();
    expect($connection->slug)->toBe('analytics')
        ->and(array_column($connection->tools, 'name'))->toBe(['read_report', 'delete_report'])
        ->and($connection->allowed_tools)->toBe(['read_report'])
        ->and($connection->last_error)->toBeNull()
        ->and($connection->credentials()->whereNull('user_id')->firstOrFail()->secret)->toBe(['token' => 'tok-form-secret-123']);
});

it('only admins add, change, check and remove connections', function () {
    $connection = Connection::factory()->create();

    $this->actingAs($this->member)->post(route('connections.store'), connectionForm())->assertForbidden();
    $this->actingAs($this->member)->patch(route('connections.update', $connection), ['name' => 'Renamed'])->assertForbidden();
    $this->actingAs($this->member)->post(route('connections.check', $connection))->assertForbidden();
    $this->actingAs($this->member)->delete(route('connections.destroy', $connection))->assertForbidden();

    expect(Connection::query()->count())->toBe(1)->and($connection->fresh()->name)->not->toBe('Renamed');
});

it('refuses an address on a private network', function () {
    app()->instance(SafeAddress::class, new SafeAddress(fn () => ['10.0.0.5']));

    $this->actingAs($this->admin)->post(route('connections.store'), connectionForm())->assertSessionHasErrors('url');

    expect(Connection::query()->count())->toBe(0);
});

it('needs a name that is not used and an https address', function () {
    Connection::factory()->create(['name' => 'Analytics']);

    $this->actingAs($this->admin)->post(route('connections.store'), connectionForm())->assertSessionHasErrors('name');
    $this->actingAs($this->admin)->post(route('connections.store'), connectionForm(['name' => 'Other', 'url' => 'http://mcp.example.com']))->assertSessionHasErrors('url');
});

it('says in words what is missing in the form', function () {
    $this->actingAs($this->admin)->post(route('connections.store'), connectionForm(['name' => '', 'url' => '']))
        ->assertSessionHasErrors(['name' => 'Give it a name.', 'url' => 'Paste the address of the MCP server.']);
    $this->actingAs($this->admin)->patch(route('connections.update', Connection::factory()->create()), ['name' => ''])
        ->assertSessionHasErrors(['name' => 'Give it a name.']);
});

it('confirms a saved form, and stays quiet for a switch that shows its own state', function () {
    $connection = Connection::factory()->create(['name' => 'Analytics', 'is_sensitive' => false]);

    $this->actingAs($this->admin)->patch(route('connections.update', $connection), ['is_sensitive' => true])->assertRedirect()->assertSessionMissing('success');
    expect($connection->fresh()->is_sensitive)->toBeTrue();

    $this->actingAs($this->admin)->patch(route('connections.update', $connection), ['name' => 'Reports'])->assertSessionHas('success', 'Reports is saved.');
});

it('says how many open threads already used a connection that becomes sensitive, and leaves them as they are', function () {
    $connection = Connection::factory()->create(['name' => 'Analytics', 'is_sensitive' => false]);
    $read = fn (Thread $thread) => ConnectionCall::factory()->create(['connection_id' => $connection->id, 'thread_id' => $thread->id]);
    $thread = Thread::factory()->create(['visibility' => ThreadVisibility::Team]);
    $read($thread);
    $read($thread);
    $read(Thread::factory()->child($thread)->create());
    $read(Thread::factory()->create(['status' => ThreadStatus::Closed]));
    Thread::factory()->create();

    $mark = fn (bool $isSensitive) => $this->actingAs($this->admin)->patch(route('connections.update', $connection), ['is_sensitive' => $isSensitive]);
    $mark(true)->assertSessionHas('success', 'Analytics is saved. 1 open thread used it before and stays open to the same people until the next use.');
    session()->forget('success');
    $mark(true)->assertSessionMissing('success');
    $mark(false)->assertSessionMissing('success');
    $read(Thread::factory()->create());
    $mark(true)->assertSessionHas('success', 'Analytics is saved. 2 open threads used it before and stay open to the same people until the next use.');

    expect($thread->fresh()->visibility)->toBe(ThreadVisibility::Team)->and(ThreadConnectionUse::query()->count())->toBe(0);
});

it('sends an OAuth connection to its sign-in', function () {
    $response = $this->actingAs($this->admin)->post(route('connections.store'), connectionForm(['auth' => 'oauth', 'token' => null]));

    $response->assertRedirect(route('connections.sign-in', Connection::query()->firstOrFail()));
});

it('leaves the sign-in of a new OAuth connection to the page in the Mac app', function () {
    [$device] = macWithHeaders();
    $device->user->forceFill(['is_admin' => true])->save();

    $response = $this->actingAs($device->user)->withSession(['desktop_session' => ['device_id' => $device->id]])
        ->from(route('connections.index'))->post(route('connections.store'), connectionForm(['auth' => 'oauth', 'token' => null]));

    $response->assertRedirect(route('connections.index'));
    expect(Connection::query()->count())->toBe(1);
});

it('changes who may use a connection and which tools are allowed', function () {
    $connection = Connection::factory()->create();

    $this->actingAs($this->admin)->patch(route('connections.update', $connection), ['access' => 'chosen', 'user_ids' => [$this->member->id], 'allowed_tools' => ['read_*'], 'is_sensitive' => true, 'is_active' => false])->assertRedirect();

    $connection->refresh();
    expect($connection->access->value)->toBe('chosen')->and($connection->users()->pluck('users.id')->all())->toBe([$this->member->id])
        ->and($connection->allowed_tools)->toBe(['read_*'])->and($connection->is_sensitive)->toBeTrue()->and($connection->is_active)->toBeFalse();
});

it('lets a person save their own token for a personal-account connection and nothing else', function () {
    $connection = Connection::factory()->personal()->create();

    $this->actingAs($this->member)->patch(route('connections.update', $connection), ['token' => 'my-own-token-1'])->assertRedirect();
    $this->actingAs($this->member)->patch(route('connections.update', $connection), ['token' => 'x1x1x1x1', 'is_sensitive' => true])->assertForbidden();

    expect($connection->credentials()->where('user_id', $this->member->id)->firstOrFail()->secret)->toBe(['token' => 'my-own-token-1'])
        ->and($connection->fresh()->is_sensitive)->toBeFalse();
});

it('removes a connection with its sign-ins, but keeps the Linear row', function () {
    $connection = Connection::factory()->create();
    ConnectionCredential::factory()->create(['connection_id' => $connection->id]);
    $linear = Connection::factory()->linear()->create(['slug' => 'linear']);

    $this->actingAs($this->admin)->delete(route('connections.destroy', $connection))->assertRedirect();
    $this->actingAs($this->admin)->delete(route('connections.destroy', $linear))->assertRedirect();

    expect(Connection::query()->pluck('id')->all())->toBe([$linear->id])->and(ConnectionCredential::query()->count())->toBe(0);
});

it('a removed connection keeps no secret and no open question, and its name is free again', function () {
    $connection = Connection::factory()->sensitive()->create(['name' => 'Billing', 'slug' => 'billing', 'oauth_client' => ['client_id' => 'abc', 'client_secret' => 'client-secret']]);
    ConnectionCredential::factory()->create(['connection_id' => $connection->id]);
    ThreadConnectionRequest::factory()->create(['connection_id' => $connection->id, 'state' => 'open']);
    $this->actingAs($this->admin)->delete(route('connections.destroy', $connection))->assertRedirect();

    expect(ConnectionCredential::query()->count())->toBe(0)->and(ThreadConnectionRequest::query()->count())->toBe(0)
        ->and(DB::table('connections')->where('id', $connection->id)->value('oauth_client'))->toBeNull();

    $this->get(route('connections.index'))->assertInertia(fn ($page) => $page->where('connections', []));
    $this->patch(route('connections.update', $connection), ['is_sensitive' => false])->assertNotFound();

    fakeMcpServer();
    $this->post(route('connections.store'), ['name' => 'Billing', 'url' => 'https://mcp.example.com', 'auth' => 'none', 'account_mode' => 'shared', 'access' => 'everyone', 'is_sensitive' => false])->assertSessionHasNoErrors();
    expect(Connection::query()->sole())->name->toBe('Billing')->slug->toBe('billing-2')->is_sensitive->toBeFalse();
});

it('checks the tools again and keeps the server error when the server fails', function () {
    $connection = Connection::factory()->create(['tools' => [['name' => 'old_tool', 'description' => '', 'inputSchema' => []]]]);
    ConnectionCredential::factory()->create(['connection_id' => $connection->id, 'user_id' => null, 'secret' => ['token' => 'tok-abcdef']]);
    Http::fake(['*' => Http::response('<html>nope</html>', 200, ['Content-Type' => 'text/html'])]);

    $this->actingAs($this->admin)->post(route('connections.check', $connection))->assertRedirect();

    expect($connection->fresh()->last_error)->toStartWith($connection->name . ': ')->not->toContain('not a tool list')
        ->and($connection->fresh()->tools[0]['name'])->toBe('old_tool');
});

it('replaces the tools after a good check and clears the sentence', function () {
    $connection = Connection::factory()->create(['last_error' => 'Old trouble.', 'tools' => [['name' => 'old_tool', 'description' => '', 'inputSchema' => []]]]);
    ConnectionCredential::factory()->create(['connection_id' => $connection->id, 'user_id' => null, 'secret' => ['token' => 'tok-abcdef']]);
    fakeMcpServer();

    $this->actingAs($this->admin)->post(route('connections.check', $connection))->assertRedirect();

    expect($connection->fresh()->last_error)->toBeNull()->and(array_column($connection->fresh()->tools, 'name'))->toBe(['read_report', 'delete_report']);
});

it('names only the scheme and host of the connection URL in the stored error', function () {
    $connection = Connection::factory()->create(['url' => 'https://mcp.example.com/mcp/path-key-456?key=secret-key-123']);
    ConnectionCredential::factory()->create(['connection_id' => $connection->id, 'user_id' => null, 'secret' => ['token' => 'tok-abcdef']]);
    $this->mock(ConnectionClientFactory::class)->shouldReceive('for')->andThrow(new RuntimeException('The endpoint [https://mcp.example.com/mcp/path-key-456?key=secret-key-123] refused.'));

    $this->actingAs($this->admin)->post(route('connections.check', $connection))->assertRedirect();

    expect($connection->fresh()->last_error)->toContain('The endpoint [https://mcp.example.com] refused.')->not->toContain('secret-key-123')->not->toContain('path-key-456');
});

it('lists the tools of a server that only speaks protocol 2025-03-26', function () {
    $connection = Connection::factory()->create();
    ConnectionCredential::factory()->create(['connection_id' => $connection->id, 'user_id' => null, 'secret' => ['token' => 'tok-abcdef']]);
    fakeMcpServer(protocolVersion: '2025-03-26');

    $this->actingAs($this->admin)->post(route('connections.check', $connection))->assertRedirect();

    expect($connection->fresh()->last_error)->toBeNull()->and(array_column($connection->fresh()->tools, 'name'))->toBe(['read_report', 'delete_report']);
});

it('keeps the full error of a server that settles on a version Yak cannot speak', function () {
    $connection = Connection::factory()->create();
    ConnectionCredential::factory()->create(['connection_id' => $connection->id, 'user_id' => null, 'secret' => ['token' => 'tok-abcdef']]);
    fakeMcpServer(protocolVersion: '2024-11-05');

    $this->actingAs($this->admin)->post(route('connections.check', $connection))->assertRedirect();

    expect($connection->fresh()->last_error)->toContain('The server chose protocol version [2024-11-05]');
});

it('signs a person out of their own account only', function () {
    $connection = Connection::factory()->personal()->create();
    $mine = ConnectionCredential::factory()->create(['connection_id' => $connection->id, 'user_id' => $this->member->id]);
    $other = ConnectionCredential::factory()->create(['connection_id' => $connection->id, 'user_id' => $this->admin->id]);

    $this->actingAs($this->member)->delete(route('connections.sign-out', $connection))->assertRedirect();

    expect(ConnectionCredential::query()->whereKey($mine->id)->exists())->toBeFalse()->and(ConnectionCredential::query()->whereKey($other->id)->exists())->toBeTrue();

    $shared = Connection::factory()->create();
    $this->actingAs($this->member)->delete(route('connections.sign-out', $shared))->assertForbidden();
});

it('shows the rows without secrets, with last uses of threads the viewer can open', function () {
    $connection = Connection::factory()->create(['oauth_client' => ['client_id' => 'client-abc', 'client_secret' => 'client-secret-xyz']]);
    ConnectionCredential::factory()->create(['connection_id' => $connection->id, 'user_id' => null, 'secret' => ['token' => 'tok-hidden-777']]);
    $open = Thread::factory()->create(['title' => 'Quarterly numbers']);
    $private = Thread::factory()->create(['title' => 'Private plan', 'visibility' => 'private', 'owner_user_id' => $this->member->id]);
    ConnectionCall::factory()->create(['connection_id' => $connection->id, 'thread_id' => $open->id, 'user_id' => $this->member->id, 'tool' => 'read_report']);
    ConnectionCall::factory()->create(['connection_id' => $connection->id, 'thread_id' => $private->id, 'user_id' => $this->member->id, 'tool' => 'read_report']);

    $response = $this->actingAs($this->admin)->get(route('connections.index'));

    $response->assertOk()->assertInertia(fn (Assert $page) => $page->component('Settings/Connections', false)
        ->where('canManage', true)
        ->where('connections.0.status', 'works')
        ->where('connections.0.tools.0.name', 'read_report'));
    $uses = collect($response->viewData('page')['props']['connections'][0]['uses']);
    expect($uses->pluck('threadTitle')->filter()->values()->all())->toBe(['Quarterly numbers'])
        ->and($response->getContent())->not->toContain('tok-hidden-777')->not->toContain('client-secret-xyz');
});

it('shows Linear once Linear is connected, and tells the member who cannot manage', function () {
    LinearOauthConnection::factory()->create();

    $this->actingAs($this->member)->get(route('connections.index'))->assertInertia(fn (Assert $page) => $page->component('Settings/Connections', false)
        ->where('canManage', false)
        ->where('connections.0.kind', 'linear')
        ->where('connections.0.status', 'works')
        ->where('connections.0.canSignIn', false));
});

it('sends the old address to the new page', function () {
    $this->actingAs($this->member)->get(route('mcp'))->assertRedirect(route('connections.index'));
});

it('a new address signs everybody out and a new token comes along with it', function () {
    $connection = Connection::factory()->personal()->create(['url' => 'https://old.example.com/mcp', 'oauth_client' => ['client_id' => 'client-abc', 'client_secret' => 'client-secret-xyz']]);
    ConnectionCredential::factory()->create(['connection_id' => $connection->id, 'user_id' => $this->member->id]);
    ConnectionCredential::factory()->create(['connection_id' => $connection->id, 'user_id' => $this->admin->id]);

    $this->actingAs($this->admin)->patch(route('connections.update', $connection), ['name' => 'Renamed', 'url' => 'https://old.example.com/mcp'])->assertRedirect();
    expect($connection->credentials()->count())->toBe(2);

    $this->actingAs($this->admin)->patch(route('connections.update', $connection), ['url' => 'https://new.example.net/mcp', 'token' => 'fresh-token-1234'])
        ->assertRedirect()->assertSessionHas('success', fn (string $text): bool => str_contains($text, 'signs in again'));

    expect($connection->credentials()->pluck('user_id')->all())->toBe([$this->admin->id])
        ->and($connection->fresh()->oauth_client)->toBeNull();

    // Also without the form's name or a token, the admin reads that the sign-ins are gone.
    $this->actingAs($this->admin)->patch(route('connections.update', $connection), ['url' => 'https://newer.example.net/mcp'])
        ->assertSessionHas('success', fn (string $text): bool => str_contains($text, 'signs in again'));
});

it('only admins get the address of a connection', function () {
    Connection::factory()->create(['url' => 'https://mcp.example.com/mcp/KEY-123?token=abc']);

    $this->actingAs($this->member)->get(route('connections.index'))->assertOk()->assertInertia(fn (Assert $page) => $page->where('connections.0.url', null));
    $this->actingAs($this->admin)->get(route('connections.index'))->assertInertia(fn (Assert $page) => $page->where('connections.0.url', 'https://mcp.example.com/mcp/KEY-123?token=abc'));
});

it('the page asks the database the same number of questions for many connections', function () {
    $count = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($this->admin)->get(route('connections.index'))->assertOk();

        return count(DB::getQueryLog());
    };
    $one = Connection::factory()->create();
    ConnectionCall::factory()->count(7)->create(['connection_id' => $one->id, 'user_id' => $this->member->id]);
    $count(); // The first visit fills the cached list of legacy servers.
    $before = $count();

    foreach (Connection::factory()->count(4)->create() as $connection) {
        ConnectionCall::factory()->count(2)->create(['connection_id' => $connection->id, 'user_id' => $this->member->id]);
    }

    expect($count())->toBe($before);
    $page = $this->actingAs($this->admin)->get(route('connections.index'))->viewData('page')['props']['connections'];
    expect(count($page[0]['uses']))->toBe(5)->and(count($page[1]['uses']))->toBe(2);
});
