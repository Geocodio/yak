<?php

use App\Channels\GitHub\AppService;
use App\Models\GitHubInstallationToken;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config()->set('yak.channels.github.app_id', '12345');
});

test('a stored installation token is used until it expires, then a new one is requested and stored', function () {
    config()->set('yak.channels.github.private_key', testRsaKey());
    $stored = GitHubInstallationToken::factory()->create(['installation_id' => 99999, 'token' => 'ghs_cached', 'expires_at' => now()->addMinutes(30)]);
    Http::fake(['api.github.com/app/installations/99999/access_tokens' => Http::response(['token' => 'ghs_fresh', 'expires_at' => now()->addHours(2)->toIso8601String()])]);
    $github = app(AppService::class);

    expect($github->getInstallationToken(99999))->toBe('ghs_cached');
    Http::assertNothingSent();

    $stored->update(['expires_at' => now()->subMinute()]);

    expect($github->getInstallationToken(99999))->toBe('ghs_fresh')
        ->and(GitHubInstallationToken::where('installation_id', 99999)->latest('id')->first()->token)->toBe('ghs_fresh');
});

test('the app signs a short lived JWT with its own key', function () {
    config()->set('yak.channels.github.private_key', testRsaKey());

    [$header, $payload, $signature] = explode('.', app(AppService::class)->generateJwt());
    $decode = fn (string $part): string => base64_decode(strtr($part, '-_', '+/'));
    $claims = json_decode($decode($payload), true);
    $publicKey = openssl_pkey_get_details(openssl_pkey_get_private(testRsaKey()))['key'];

    expect(json_decode($decode($header), true))->toBe(['alg' => 'RS256', 'typ' => 'JWT'])
        ->and($claims['iss'])->toBe('12345')
        ->and($claims['exp'])->toBeGreaterThan(now()->timestamp)->toBeLessThanOrEqual(now()->addMinutes(10)->timestamp)
        ->and($claims['iat'])->toBeLessThanOrEqual(now()->timestamp)
        ->and(openssl_verify("{$header}.{$payload}", $decode($signature), $publicKey, OPENSSL_ALGO_SHA256))->toBe(1);
});

test('the CI system is the one whose configuration the repository has', function (int $drone, int $actions, string $system) {
    GitHubInstallationToken::factory()->create(['installation_id' => 99999, 'token' => 'ghs_test', 'expires_at' => now()->addHour()]);
    Http::fake([
        'api.github.com/repos/org/my-repo/contents/.drone.yml' => Http::response(['name' => '.drone.yml'], $drone),
        'api.github.com/repos/org/my-repo/contents/.github/workflows' => Http::response([['name' => 'ci.yml', 'type' => 'file']], $actions),
    ]);

    expect(app(AppService::class)->detectCiSystem(99999, 'org/my-repo'))->toBe($system);
})->with([
    'drone' => [200, 404, 'drone'],
    'GitHub Actions' => [404, 200, 'github_actions'],
    'neither' => [404, 404, 'none'],
]);
