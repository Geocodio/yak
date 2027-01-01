<?php

use App\DataTransferObjects\PreviewManifest;
use App\Enums\ThreadShareMode;
use App\Enums\ThreadStatus;
use App\Models\User;
use App\Services\PreviewAccess;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Preview\ThreadPreviewDevServer;
use App\Services\Threads\ThreadSharing;
use Carbon\CarbonImmutable;
use Tests\Support\ContractFixture;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-15 12:00:00'));
    config(['yak.deployments.hostname_suffix' => 'yak.example.com']);
    $this->owner = User::factory()->create(['name' => 'Test person']);
    $this->thread = appPreviewThread($this->owner);
    $this->host = 't-k3m9p2qa7x.yak.example.com';
    $headers = phoneHeadersFor($this->owner);
    $this->ticket = fn (array $body = []) => $this->postJson(appThreadPath($this->thread, '/preview/ticket'), $body, $headers);
});

/** @return array{scheme: string, host: string, path: string, ticket: string, to: string} */
function phoneTicketParts(string $url): array
{
    $parts = parse_url($url);
    parse_str($parts['query'], $query);

    return [...$parts, 'ticket' => $query['ticket'], 'to' => $query['to']];
}

it('mints a single-use ticket for the asked path without looking at the dev server', function () {
    cachePreviewState($this->thread, 'failing', ['boom'], 'Command failed');

    $response = ($this->ticket)(['path' => '/pricing'])->assertOk()->assertJsonPath('expiresAt', '2026-11-15T12:01:00+00:00');
    ContractFixture::assertMatches('app', 'thread-preview-ticket', $response->json(), ['url']);

    $parts = phoneTicketParts($response->json('url'));
    expect([$parts['scheme'], $parts['host'], $parts['path'], $parts['to']])->toBe(['https', $this->host, '/_yak/auth', '/pricing'])
        ->and(app(PreviewAccess::class)->redeemTicket($this->host, $parts['ticket']))->toBe($this->owner->id)
        ->and(app(PreviewAccess::class)->redeemTicket($this->host, $parts['ticket']))->toBeNull()
        ->and(app(SandboxManager::class)->calls)->toBe([]);
});

it('mints a new ticket on each call, for the root or the path with its query', function () {
    $tickets = [];
    $paths = [];

    foreach ([[], ['path' => null], ['path' => ''], ['path' => '/pricing?plan=team&period=year']] as $body) {
        $parts = phoneTicketParts(($this->ticket)($body)->assertOk()->json('url'));
        $tickets[] = $parts['ticket'];
        $paths[] = $parts['to'];
    }

    expect($paths)->toBe(['/', '/', '/', '/pricing?plan=team&period=year'])
        ->and(array_unique($tickets))->toHaveCount(4)
        ->and(app(PreviewAccess::class)->redeemTicket($this->host, $tickets[0]))->toBe($this->owner->id)
        ->and(app(PreviewAccess::class)->redeemTicket($this->host, $tickets[1]))->toBe($this->owner->id);
});

it('refuses a path that could leave the host', function () {
    $paths = ['//example.org', '/\\example.org', '/a b', "/a\tb", "/a\nb", 'pricing', ['/']];

    foreach ($paths as $path) {
        ($this->ticket)(['path' => $path])->assertUnprocessable()
            ->assertJsonPath('error', 'validation_failed')
            ->assertJsonPath('details.errors.path.0', 'The path must start with a single slash and have no spaces.');
    }

    ($this->ticket)(['path' => '/' . str_repeat('a', 2048)])->assertUnprocessable()->assertJsonStructure(['details' => ['errors' => ['path']]]);
});

it('assigns the preview host only when a ticket can be minted', function () {
    $this->thread->update(['preview_hostname' => null, 'status' => ThreadStatus::Closed]);
    ($this->ticket)()->assertConflict()->assertJsonPath('error', 'thread_closed')->assertJsonPath('message', 'This thread is closed.');

    $this->thread->update(['status' => ThreadStatus::Open, 'owner_side' => 'device']);
    ($this->ticket)()->assertConflict()->assertJsonPath('error', 'thread_owned_by_device')->assertJsonPath('message', 'This thread runs on a local machine.');

    $this->thread->update(['owner_side' => 'yak']);
    config(['yak.deployments.hostname_suffix' => '']);
    ($this->ticket)()->assertStatus(503)->assertJsonPath('error', 'unavailable')->assertJsonPath('message', 'Previews are switched off on this Yak.');
    expect($this->thread->fresh()->preview_hostname)->toBeNull();

    config(['yak.deployments.hostname_suffix' => 'yak.example.com']);
    $host = phoneTicketParts(($this->ticket)()->assertOk()->json('url'))['host'];

    expect($host)->toStartWith('t-')->toEndWith('.yak.example.com')
        ->and($this->thread->fresh()->preview_hostname)->toBe($host);
});

it('binds the ticket of a share recipient to that recipient', function () {
    $this->thread->update(['visibility' => 'private']);
    $recipient = User::factory()->create();
    app(ThreadSharing::class)->apply($this->thread, $this->owner, ThreadShareMode::People, [$recipient->id]);

    $url = $this->postJson(appThreadPath($this->thread, '/preview/ticket'), [], phoneHeadersFor($recipient))->assertOk()->json('url');

    expect(app(PreviewAccess::class)->redeemTicket($this->host, phoneTicketParts($url)['ticket']))->toBe($recipient->id);
});

it('mints on the host of the asked app', function () {
    $devServer = app(ThreadPreviewDevServer::class);
    $devServer->cacheManifest($this->thread, PreviewManifest::fromArray([
        'port' => 3000,
        'apps' => [['name' => 'web', 'default' => true], ['name' => 'api', 'port' => 4000], ['name' => str_repeat('a', 64), 'port' => 4001]],
    ]));

    $parts = phoneTicketParts(($this->ticket)(['app' => 'api', 'path' => '/health'])->assertOk()->json('url'));

    expect($parts['host'])->toBe('t-k3m9p2qa7x--api.yak.example.com')
        ->and(app(PreviewAccess::class)->redeemTicket($this->host, $parts['ticket']))->toBeNull()
        ->and(app(PreviewAccess::class)->redeemTicket($parts['host'], $parts['ticket']))->toBe($this->owner->id)
        ->and(phoneTicketParts(($this->ticket)(['app' => 'web'])->assertOk()->json('url'))['host'])->toBe($this->host);

    ($this->ticket)(['app' => 'nope'])->assertUnprocessable()->assertJsonStructure(['details' => ['errors' => ['app']]]);
    ($this->ticket)(['app' => str_repeat('a', 64)])->assertUnprocessable();

    $devServer->cacheManifest($this->thread, PreviewManifest::fromArray(['port' => 3000]));
    ($this->ticket)(['app' => 'default'])->assertUnprocessable()->assertJsonStructure(['details' => ['errors' => ['app']]]);
});
