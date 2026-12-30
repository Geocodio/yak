<?php

use App\Channels\GitHub\AppService;
use App\Models\GitHubInstallationToken;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

const DROPPED_CONNECTION = 'cURL error 52: Empty reply from server';

beforeEach(function () {
    GitHubInstallationToken::create(['installation_id' => 12345, 'token' => 'tok-abc', 'expires_at' => now()->addHour()]);
});

it('reads a branch again when GitHub drops the connection', function () {
    Http::fake(['api.github.com/repos/acme/widgets/branches/main' => Http::sequence()
        ->pushFailedConnection(DROPPED_CONNECTION)
        ->push(['commit' => ['sha' => 'abc123']])]);

    expect(app(AppService::class)->getBranchHeadSha(12345, 'acme/widgets', 'main'))->toBe('abc123');

    Http::assertSentCount(2);
});

it('throws when GitHub keeps dropping the connection', function () {
    Http::fake(['api.github.com/*' => Http::failedConnection(DROPPED_CONNECTION)]);

    expect(fn () => app(AppService::class)->getBranchHeadSha(12345, 'acme/widgets', 'main'))->toThrow(ConnectionException::class);

    Http::assertSentCount(2);
});

it('sends a request once when a repeat is unsafe or slow', function (string $method, string $error, bool $isTimeBounded) {
    Http::fake(['api.github.com/*' => Http::failedConnection($error)]);

    expect(fn () => app(AppService::class)->installationClient(12345, $isTimeBounded)->send($method, 'https://api.github.com/repos/acme/widgets/issues'))
        ->toThrow(ConnectionException::class);

    Http::assertSentCount(1);
})->with([
    'a write' => ['POST', DROPPED_CONNECTION, false],
    'a timeout' => ['GET', 'cURL error 28: Operation timed out', false],
    'a waiting person' => ['GET', DROPPED_CONNECTION, true],
]);

it('returns an error answer without a repeat', function () {
    Http::fake(['api.github.com/*' => Http::response('', 500)]);

    expect(app(AppService::class)->installationClient(12345)->get('https://api.github.com/repos/acme/widgets')->status())->toBe(500);

    Http::assertSentCount(1);
});
