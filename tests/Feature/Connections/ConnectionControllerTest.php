<?php

use App\Enums\ConnectionAccess;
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

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function newConnectionForm(array $overrides = []): array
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

/** @param array<string, mixed> $attributes */
function connectionWithSharedToken(array $attributes = []): Connection
{
    $connection = Connection::factory()->create($attributes);
    ConnectionCredential::factory()->create(['connection_id' => $connection->id, 'user_id' => null, 'secret' => ['token' => 'tok-abcdef']]);

    return $connection;
}

it('lets an admin add a connection, reads its tools and allows the ones that only read', function () {
    fakeMcpServer(urls: 'mcp.example.com/*');

    $this->actingAs($this->admin)->post(route('connections.store'), newConnectionForm())
        ->assertRedirect()->assertSessionHas('success', 'Analytics is saved. Yak is checking it.');

    $connection = Connection::query()->sole();
    expect($connection->slug)->toBe('analytics')
        ->and(array_column($connection->tools, 'name'))->toBe(['read_report', 'delete_report'])
        ->and($connection->allowed_tools)->toBe(['read_report'])
        ->and($connection->last_error)->toBeNull()
        ->and($connection->credentials()->whereNull('user_id')->sole()->secret)->toBe(['token' => 'tok-form-secret-123']);
});

it('lets only admins add, change, check and remove connections', function () {
    $connection = Connection::factory()->create(['name' => 'Analytics']);
    $this->actingAs($this->member);

    $this->post(route('connections.store'), newConnectionForm(['name' => 'Other']))->assertForbidden();
    $this->patch(route('connections.update', $connection), ['name' => 'Renamed'])->assertForbidden();
    $this->post(route('connections.check', $connection))->assertForbidden();
    $this->delete(route('connections.destroy', $connection))->assertForbidden();

    expect(Connection::query()->pluck('name')->all())->toBe(['Analytics']);
});

it('refuses a new connection and a new address on a private network', function () {
    app()->instance(SafeAddress::class, new SafeAddress(fn () => ['10.0.0.5']));
    $connection = Connection::factory()->create(['url' => 'https://old.example.com/mcp']);
    $sentence = 'The address points to a private network, which is not allowed.';

    $this->actingAs($this->admin)->post(route('connections.store'), newConnectionForm())->assertSessionHasErrors(['url' => $sentence]);
    $this->patch(route('connections.update', $connection), ['url' => 'https://mcp.example.com'])->assertSessionHasErrors(['url' => $sentence]);

    expect(Connection::query()->pluck('url')->all())->toBe(['https://old.example.com/mcp']);
});

it('says in words what is wrong in the form', function (array $input, array $errors) {
    Connection::factory()->create(['name' => 'Analytics']);

    $this->actingAs($this->admin)->post(route('connections.store'), newConnectionForm($input))->assertSessionHasErrors($errors);

    expect(Connection::query()->count())->toBe(1);
})->with([
    'a used name' => [[], ['name' => 'Another connection has this name.']],
    'nothing filled in' => [['name' => '', 'url' => '', 'token' => ''], ['name' => 'Give it a name.', 'url' => 'Paste the address of the MCP server.', 'token' => 'Paste the token of the service.']],
    'http' => [['name' => 'Other', 'url' => 'http://mcp.example.com'], ['url' => 'Use a full address that starts with https://.']],
]);

it('changes who may use a connection and which tools are allowed, and confirms only a saved form', function () {
    $connection = Connection::factory()->create(['name' => 'Analytics']);
    $this->actingAs($this->admin);

    $this->patch(route('connections.update', $connection), ['access' => 'chosen', 'user_ids' => [$this->member->id], 'allowed_tools' => ['read_*'], 'is_sensitive' => true, 'is_active' => false])
        ->assertRedirect()->assertSessionMissing('success');

    $connection->refresh();
    expect($connection->access->value)->toBe('chosen')
        ->and($connection->users()->pluck('users.id')->all())->toBe([$this->member->id])
        ->and([$connection->allowed_tools, $connection->is_sensitive, $connection->is_active])->toBe([['read_*'], true, false]);

    $this->patch(route('connections.update', $connection), ['name' => ''])->assertSessionHasErrors(['name' => 'Give it a name.']);
    $this->patch(route('connections.update', $connection), ['name' => 'Reports'])->assertSessionHas('success', 'Reports is saved.');
});

it('says how many open main threads used a connection that becomes sensitive, and leaves them as they are', function () {
    $connection = Connection::factory()->create(['name' => 'Analytics']);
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

it('sends a new OAuth connection to its sign-in, but leaves that to the page in the Mac app', function () {
    $form = newConnectionForm(['auth' => 'oauth', 'token' => null]);
    $response = $this->actingAs($this->admin)->post(route('connections.store'), $form);
    $response->assertRedirect(route('connections.sign-in', Connection::query()->sole()));

    [$device] = macWithHeaders();
    $device->user->forceFill(['is_admin' => true])->save();

    $this->actingAs($device->user)->withSession(['desktop_session' => ['device_id' => $device->id]])
        ->from(route('connections.index'))->post(route('connections.store'), ['name' => 'Second'] + $form)
        ->assertRedirect(route('connections.index'));
    expect(Connection::query()->count())->toBe(2);
});

it('lets a person save their own token for a personal-account connection and nothing else', function () {
    $connection = Connection::factory()->personal()->create();
    $this->actingAs($this->member);

    $this->patch(route('connections.update', $connection), ['token' => 'my-own-token-1'])->assertRedirect();
    $this->patch(route('connections.update', $connection), ['token' => 'x1x1x1x1', 'is_sensitive' => true])->assertForbidden();
    $this->patch(route('connections.update', Connection::factory()->create()), ['token' => 'x1x1x1x1'])->assertForbidden();
    $notForThem = Connection::factory()->personal()->create(['access' => ConnectionAccess::Chosen]);
    $this->patch(route('connections.update', $notForThem), ['token' => 'x1x1x1x1'])->assertForbidden();

    expect(ConnectionCredential::query()->sole())->user_id->toBe($this->member->id)->secret->toBe(['token' => 'my-own-token-1'])
        ->and($connection->fresh()->is_sensitive)->toBeFalse();
});

it('signs everybody out when the address changes and keeps a token that comes with it', function () {
    $connection = Connection::factory()->personal()->create(['url' => 'https://old.example.com/mcp', 'oauth_client' => ['client_id' => 'client-abc', 'client_secret' => 'client-secret-xyz']]);
    ConnectionCredential::factory()->create(['connection_id' => $connection->id, 'user_id' => $this->member->id]);
    ConnectionCredential::factory()->create(['connection_id' => $connection->id, 'user_id' => $this->admin->id]);
    $this->actingAs($this->admin);

    $this->patch(route('connections.update', $connection), ['name' => 'Renamed', 'url' => 'https://old.example.com/mcp'])->assertRedirect();
    expect($connection->credentials()->count())->toBe(2);

    $sentence = ' is saved. Everybody signs in again, because the address changed.';
    $this->patch(route('connections.update', $connection), ['url' => 'https://new.example.net/mcp', 'token' => 'fresh-token-1234'])
        ->assertSessionHas('success', 'Renamed' . $sentence);
    expect($connection->credentials()->pluck('user_id')->all())->toBe([$this->admin->id])
        ->and($connection->fresh()->oauth_client)->toBeNull();

    $this->patch(route('connections.update', $connection), ['url' => 'https://newer.example.net/mcp'])->assertSessionHas('success', 'Renamed' . $sentence);
    expect($connection->credentials()->count())->toBe(0);
});

it('removes a connection with its sign-ins and secrets, hides it and frees its name', function () {
    $connection = Connection::factory()->sensitive()->create(['name' => 'Billing', 'slug' => 'billing', 'oauth_client' => ['client_id' => 'abc', 'client_secret' => 'client-secret']]);
    ConnectionCredential::factory()->create(['connection_id' => $connection->id]);
    ThreadConnectionRequest::factory()->create(['connection_id' => $connection->id, 'state' => 'open']);
    $this->actingAs($this->admin);

    $this->delete(route('connections.destroy', $connection))->assertRedirect()->assertSessionHas('success', 'Billing is removed.');

    expect(ConnectionCredential::query()->count())->toBe(0)
        ->and(ThreadConnectionRequest::query()->count())->toBe(0)
        ->and(DB::table('connections')->where('id', $connection->id)->value('oauth_client'))->toBeNull();
    $this->get(route('connections.index'))->assertInertia(fn (Assert $page) => $page->where('connections', []));
    $this->patch(route('connections.update', $connection), ['is_sensitive' => false])->assertNotFound();

    fakeMcpServer(urls: 'mcp.example.com/*');
    $this->post(route('connections.store'), ['name' => 'Billing', 'url' => 'https://mcp.example.com/mcp', 'auth' => 'none', 'account_mode' => 'shared', 'access' => 'everyone', 'is_sensitive' => false])->assertSessionHasNoErrors();
    expect(Connection::query()->sole())->name->toBe('Billing')->slug->toBe('billing-2')->is_sensitive->toBeFalse();
});

it('keeps the Linear connection when an admin removes it', function () {
    $linear = Connection::factory()->linear()->create(['slug' => 'linear']);

    $this->actingAs($this->admin)->delete(route('connections.destroy', $linear))->assertRedirect()->assertSessionHas('error');

    expect(Connection::query()->pluck('id')->all())->toBe([$linear->id]);
});

it('replaces the tools after a good check and clears the error, also for protocol 2025-03-26', function (?string $version) {
    $connection = connectionWithSharedToken(['last_error' => 'Old trouble.', 'tools' => [['name' => 'old_tool', 'description' => '', 'inputSchema' => []]]]);
    fakeMcpServer(protocolVersion: $version, urls: 'mcp.example.com/*');

    $this->actingAs($this->admin)->post(route('connections.check', $connection))->assertRedirect();

    expect($connection->fresh()->last_error)->toBeNull()
        ->and(array_column($connection->fresh()->tools, 'name'))->toBe(['read_report', 'delete_report']);
})->with(['the version Yak asks for' => null, 'an older server' => '2025-03-26']);

it('keeps the old tools and the error of the server when a check fails', function (Closure $fake, string $error) {
    $connection = connectionWithSharedToken(['name' => 'Analytics', 'tools' => [['name' => 'old_tool', 'description' => '', 'inputSchema' => []]]]);
    $fake();

    $this->actingAs($this->admin)->post(route('connections.check', $connection))->assertRedirect();

    // The page shows the words of the server, not the sentence that the agent gets.
    expect($connection->fresh()->last_error)->toStartWith('Analytics: ')->toContain($error)->not->toContain('not a tool list')
        ->and($connection->fresh()->tools[0]['name'])->toBe('old_tool');
})->with([
    'a web page' => [fn () => Http::fake(['mcp.example.com/*' => Http::response('<html>nope</html>', 200, ['Content-Type' => 'text/html'])]), 'Exception'],
    'a protocol Yak cannot speak' => [fn () => fakeMcpServer(protocolVersion: '2024-11-05', urls: 'mcp.example.com/*'), 'The server chose protocol version [2024-11-05]'],
]);

it('names only the scheme and host of the connection address in the stored error', function () {
    $connection = connectionWithSharedToken(['url' => 'https://mcp.example.com/mcp/path-key-456?key=secret-key-123']);
    $this->mock(ConnectionClientFactory::class)->shouldReceive('for')->andThrow(new RuntimeException('The endpoint [https://mcp.example.com/mcp/path-key-456?key=secret-key-123] refused.'));

    $this->actingAs($this->admin)->post(route('connections.check', $connection))->assertRedirect();

    expect($connection->fresh()->last_error)->toContain('The endpoint [https://mcp.example.com] refused.')->not->toContain('secret-key-123')->not->toContain('path-key-456');
});

it('shows the rows without secrets, the address only to admins and only uses in threads the viewer can open', function () {
    $connection = connectionWithSharedToken(['url' => 'https://mcp.example.com/mcp/KEY-123', 'oauth_client' => ['client_id' => 'client-abc', 'client_secret' => 'client-secret-xyz']]);
    $open = Thread::factory()->create(['title' => 'Quarterly numbers']);
    $private = Thread::factory()->create(['title' => 'Private plan', 'visibility' => 'private', 'owner_user_id' => $this->member->id]);
    foreach ([$open, $private] as $thread) {
        ConnectionCall::factory()->create(['connection_id' => $connection->id, 'thread_id' => $thread->id, 'user_id' => $this->member->id]);
    }

    $response = $this->actingAs($this->admin)->get(route('connections.index'));

    $response->assertOk()->assertInertia(fn (Assert $page) => $page->component('Settings/Connections', false)
        ->where('canManage', true)
        ->where('connections.0.status', 'works')
        ->where('connections.0.url', 'https://mcp.example.com/mcp/KEY-123')
        ->where('connections.0.tools.0.name', 'read_report'));
    $uses = collect($response->viewData('page')['props']['connections'][0]['uses']);
    expect($uses->pluck('threadTitle')->filter()->values()->all())->toBe(['Quarterly numbers'])
        ->and($response->getContent())->not->toContain('tok-abcdef')->not->toContain('client-secret-xyz');

    $this->actingAs($this->member)->get(route('connections.index'))->assertInertia(fn (Assert $page) => $page
        ->where('canManage', false)
        ->where('connections.0.url', null));
});

it('shows Linear once Linear is connected, and sends the old address to the page', function () {
    LinearOauthConnection::factory()->create();

    $this->actingAs($this->member)->get(route('connections.index'))->assertInertia(fn (Assert $page) => $page
        ->where('connections.0.kind', 'linear')
        ->where('connections.0.status', 'works')
        ->where('connections.0.canSignIn', false));
    $this->get(route('mcp'))->assertRedirect(route('connections.index'));
});

it('asks the database the same number of questions for many connections and shows five uses of each', function () {
    $count = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($this->admin)->get(route('connections.index'))->assertOk();

        return count(DB::getQueryLog());
    };
    $uses = fn (Connection $connection, int $number) => ConnectionCall::factory()->count($number)->create(['connection_id' => $connection->id, 'user_id' => $this->member->id]);
    $uses(Connection::factory()->create(), 7);
    $count(); // The first visit fills the cached list of legacy servers.
    $before = $count();

    Connection::factory()->count(3)->create()->each(fn (Connection $connection) => $uses($connection, 2));

    expect($count())->toBe($before);
    $rows = $this->get(route('connections.index'))->viewData('page')['props']['connections'];
    expect([count($rows[0]['uses']), count($rows[1]['uses'])])->toBe([5, 2]);
});
