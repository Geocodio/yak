<?php

use App\Models\Repository;
use App\Models\User;
use App\Services\Threads\Repos\RepositoryAccess;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;

beforeEach(function () {
    $keyPair = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($keyPair, $privateKey);
    config()->set('yak.channels.github.app_id', '999');
    config()->set('yak.channels.github.private_key', $privateKey);
    config()->set('yak.channels.github.installation_id', 42);
});

function fakeVisibleRepository(string $slug, array $facts = []): void
{
    Http::fake([
        'api.github.com/app/installations/42/access_tokens' => Http::response(['token' => 'ghs_x', 'expires_at' => now()->addHour()->toIso8601String()], 201),
        "api.github.com/repos/{$slug}" => Http::response([...['description' => 'Docs', 'topics' => [], 'private' => true, 'language' => 'Python', 'default_branch' => 'main', 'pushed_at' => '2026-12-10T10:00:00Z'], ...$facts]),
        "api.github.com/repos/{$slug}/installation" => Http::response(['id' => 42]),
        'api.github.com/repos/*' => Http::response([], 404),
    ]);
}

it('says a public repository the GitHub app can see but Yak does not know is not in Yak, with its facts', function () {
    fakeVisibleRepository('acme/docs', ['private' => false]);

    $result = app(RepositoryAccess::class)->check('acme/docs');

    expect($result->allowed)->toBeFalse()
        ->and($result->cause)->toBe('not_in_yak')
        ->and($result->github)->toBe(['description' => 'Docs', 'isPrivate' => false, 'language' => 'Python', 'defaultBranch' => 'main', 'pushedAt' => '2026-12-10T10:00:00Z']);
});

it('keeps the facts of a private repository off the card, because a person in the thread may not see it on GitHub', function () {
    fakeVisibleRepository('acme/docs');

    $result = app(RepositoryAccess::class)->check('acme/docs');

    expect($result->cause)->toBe('not_in_yak')
        ->and($result->github)->toBe(['description' => null, 'isPrivate' => true, 'language' => null, 'defaultBranch' => null, 'pushedAt' => null]);
});

it('treats an inactive repository like one Yak does not know', function () {
    Repository::factory()->create(['slug' => 'acme/docs', 'is_active' => false]);
    fakeVisibleRepository('acme/docs');

    $result = app(RepositoryAccess::class)->check('acme/docs');

    expect($result->allowed)->toBeFalse()->and($result->cause)->toBe('inactive');
});

it('says a repository the GitHub app cannot see is missing the app, whether or not Yak knows it', function (bool $isKnown) {
    $isKnown && Repository::factory()->create(['slug' => 'acme/docs']);
    fakeVisibleRepository('acme/other');

    $result = app(RepositoryAccess::class)->check('acme/docs');

    expect($result->allowed)->toBeFalse()
        ->and($result->cause)->toBe('app_missing')
        ->and($result->github)->toBeNull()
        ->and($result->reason)->toBe('Install the Yak GitHub app on acme/docs, or ask an admin.');
})->with([true, false]);

it('denies a repository the installation cannot reach', function () {
    Repository::factory()->create(['slug' => 'acme/docs']);
    Http::fake([
        'api.github.com/app/installations/42/access_tokens' => Http::response(['token' => 'ghs_x', 'expires_at' => now()->addHour()->toIso8601String()], 201),
        'api.github.com/repos/acme/docs' => Http::response([], 404),
    ]);

    $result = app(RepositoryAccess::class)->check('acme/docs');

    expect($result->allowed)->toBeFalse()
        ->and($result->reason)->toContain('acme/docs');
});

it('allows a known repository the installation can reach', function () {
    Repository::factory()->create(['slug' => 'acme/docs']);
    Http::fake([
        'api.github.com/app/installations/42/access_tokens' => Http::response(['token' => 'ghs_x', 'expires_at' => now()->addHour()->toIso8601String()], 201),
        'api.github.com/repos/acme/docs' => Http::response(['description' => 'Docs', 'topics' => []]),
        'api.github.com/repos/acme/docs/installation' => Http::response(['id' => 42]),
    ]);

    $result = app(RepositoryAccess::class)->check('acme/docs');

    expect($result->allowed)->toBeTrue()->and($result->reason)->toBeNull();
});

it('answers an unknown and an unreachable slug with the same body and status', function () {
    Repository::factory()->create(['slug' => 'acme/docs']);
    Http::fake([
        'api.github.com/app/installations/42/access_tokens' => Http::response(['token' => 'ghs_x', 'expires_at' => now()->addHour()->toIso8601String()], 201),
        'api.github.com/repos/acme/docs' => Http::response([], 404),
    ]);
    $user = User::factory()->create();

    $unreachable = $this->actingAs($user)->getJson('/threads/new/repository-access?repo=acme/docs');
    $unknown = $this->actingAs($user)->getJson('/threads/new/repository-access?repo=acme/ghost');

    expect($unknown->status())->toBe($unreachable->status())
        ->and($unknown->json('allowed'))->toBeFalse()
        ->and(array_keys($unknown->json()))->toBe(array_keys($unreachable->json()));
});

it('rejects a malformed repo', function (string $repo) {
    Http::fake();

    $this->actingAs(User::factory()->create())->getJson('/threads/new/repository-access?repo=' . urlencode($repo))->assertUnprocessable();

    Http::assertNothingSent();
})->with(['no-slash', 'a/b/c', 'a/b c', '../etc/passwd/x', 'acme/']);

it('throttles repository probing', function () {
    Http::fake();
    RateLimiter::clear('x');
    $user = User::factory()->create();

    foreach (range(1, 30) as $ignored) {
        $this->actingAs($user)->getJson('/threads/new/repository-access?repo=acme/ghost')->assertOk();
    }

    $this->actingAs($user)->getJson('/threads/new/repository-access?repo=acme/ghost')->assertStatus(429);
});

it('says a public repository the app is not installed on is missing the app, though the installation token can read it', function () {
    Http::fake([
        'api.github.com/app/installations/42/access_tokens' => Http::response(['token' => 'ghs_x', 'expires_at' => now()->addHour()->toIso8601String()], 201),
        'api.github.com/repos/acme/docs/installation' => Http::response(['message' => 'Not Found'], 404),
        'api.github.com/repos/acme/docs' => Http::response(['description' => 'Docs', 'private' => false, 'language' => 'PHP', 'default_branch' => 'main', 'pushed_at' => null]),
    ]);

    $result = app(RepositoryAccess::class)->check('acme/docs');

    expect($result->allowed)->toBeFalse()->and($result->cause)->toBe('app_missing');
});
