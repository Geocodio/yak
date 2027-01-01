<?php

use App\Http\Controllers\Api\App\WebSessionController;
use App\Models\User;
use App\Support\AppEmbedRoutes;
use Illuminate\Support\Facades\Cache;
use Tests\Support\ContractFixture;

const UNBOUND_EMBED_PATHS = [
    '//evil.test',
    '/\\evil.test',
    'https://evil.test/x',
    '/settings/devices',
    '/app/embed/../settings',
    '/app/embed/threads/abc%2F..',
    "/app/embed/threads/d0e5\t15ef",
    "/app/embed/threads/d0e5\n15ef",
    "\t//evil.test",
    '/app/embed/threads/d0e515ef#x',
    '/app/embed/threads/d0e515ef?next=/',
    '/app/embed/threads/d0e515ef/',
    '/app/embed/threads/d0e515e',
    '/threads/d0e515ef',
    '/app/embed/pr-reviews/../../123',
    '/app/embed/pr-reviews/./x/1',
    '/app/embed/deployments/42',
    '/app/embed/deployments/',
    '/app/embed/deployments/abcdefg',
    '/app/embed/deployments/abcdefghi',
    '/app/embed/pr-reviews/example/web.app',
    '/app/embed/pr-reviews/example/web.app/17/',
    '/app/embed/pr-reviews/example/web.app/x',
    '/app/embed/pr-reviews/for/example/web.app/17',
    '/app/embed/pr-reviews/a/b/c/17',
    '/app/embed/pr-reviews/my-repo//17',
    '/app/embed/pr-reviews/a%2Fb/17',
    '',
];

const BOUND_EMBED_PATHS = [
    '/app/embed/threads/d0e515ef',
    '/app/embed/deployments',
    '/app/embed/deployments/abcd1234',
    '/app/embed/pr-reviews',
    '/app/embed/pr-reviews/example/web.app/17',
    '/app/embed/pr-reviews/my-repo/17',
];

beforeEach(function () {
    [$this->device, $this->headers] = phoneWithHeaders();
});

it('mints a single-use code for a paired phone and keeps only its hash', function () {
    $file = captureYakLog();

    $response = $this->postJson('https://yak.example.com/api/app/v1/web-session', ['path' => "/app/embed/threads/d0e515ef\n"], $this->headers)->assertCreated()
        ->assertJsonStructure(['redeemUrl', 'code', 'expiresAt'])
        ->assertJsonPath('redeemUrl', 'https://yak.example.com/app/embed/session')
        ->assertHeader('Cache-Control', 'no-store, private');
    $code = $response->json('code');

    expect($code)->toStartWith('yakweb_')->and(strlen($code))->toBe(55)
        ->and(Cache::get(WebSessionController::cacheKey($code)))->toBe([
            'device_id' => $this->device->id,
            'user_id' => $this->device->user_id,
            'host' => 'yak.example.com',
            'path' => '/app/embed/threads/d0e515ef',
        ])
        ->and(Cache::has('app-embed-code:' . $code))->toBeFalse();
    ContractFixture::assertMatches('app', 'web-session', $response->json(), ['redeemUrl', 'code', 'expiresAt']);

    $log = (string) file_get_contents($file);
    expect($log)->toContain('app_embed.minted')->and($log)->not->toContain($code)
        ->and($log)->not->toContain(substr($this->headers['Authorization'], 7));
});

it('binds a code to embedded pages only', function () {
    foreach (UNBOUND_EMBED_PATHS as $path) {
        expect(AppEmbedRoutes::isEmbedPath($path))->toBeFalse(json_encode($path));
    }

    foreach (BOUND_EMBED_PATHS as $path) {
        expect(AppEmbedRoutes::isEmbedPath($path))->toBeTrue($path);
    }

    $response = $this->postJson('/api/app/v1/web-session', ['path' => '/settings/devices'], $this->headers)->assertStatus(422)->assertJsonPath('error', 'validation_failed');
    ContractFixture::assertMatches('app', 'error-web-session-path', $response->json());
    $this->postJson('/api/app/v1/web-session', ['path' => ''], $this->headers)->assertStatus(422)->assertJsonPath('error', 'validation_failed');
});

it('throttles minting per phone', function () {
    $mint = fn (array $headers) => $this->postJson('/api/app/v1/web-session', ['path' => '/app/embed/threads/d0e515ef'], $headers);
    $other = phoneHeadersFor(User::factory()->create());

    foreach (range(1, 10) as $attempt) {
        $mint($this->headers)->assertCreated();
    }

    $mint($this->headers)->assertStatus(429)->assertJsonPath('error', 'rate_limited');
    $mint($other)->assertCreated();
});
