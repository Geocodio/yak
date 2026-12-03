<?php

use App\Channels\GitHub\AppService as GitHubAppService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $keyPair = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($keyPair, $privateKey);

    config()->set('yak.channels.github.installation_id', 12345);
    config()->set('yak.channels.github.app_id', '999');
    config()->set('yak.channels.github.private_key', $privateKey);

    $this->token = ['api.github.com/app/installations/*/access_tokens' => Http::response(['token' => 'tok-abc', 'expires_at' => now()->addHour()->toIso8601String()])];
});

/**
 * @return mixed the Http::fake answer for a kind of failure
 */
function failingAnswer(string $kind): mixed
{
    return match ($kind) {
        'refusal' => Http::response(['message' => 'Unprocessable'], 422),
        'server error' => Http::response('', 500),
        default => fn () => throw new ConnectionException('timed out'),
    };
}

it('updates the body of a pull request review', function () {
    Http::fake($this->token + ['api.github.com/repos/acme/widgets/pulls/42/reviews/77' => Http::response(['id' => 77])]);

    expect(app(GitHubAppService::class)->updatePullRequestReview(12345, 'acme/widgets', 42, 77, 'New body.'))->toBeTrue();

    Http::assertSent(fn ($request): bool => $request->method() === 'PUT'
        && str_ends_with($request->url(), '/repos/acme/widgets/pulls/42/reviews/77')
        && $request['body'] === 'New body.');
});

it('answers false and does not throw when a review update fails', function (string $kind) {
    Http::fake($this->token + ['api.github.com/repos/acme/widgets/pulls/42/reviews/77' => failingAnswer($kind)]);

    expect(app(GitHubAppService::class)->updatePullRequestReview(12345, 'acme/widgets', 42, 77, 'New body.'))->toBeFalse();
})->with(['refusal', 'server error', 'lost connection']);

it('updates a check run', function () {
    Http::fake($this->token + ['api.github.com/repos/acme/widgets/check-runs/55' => Http::response(['id' => 55])]);

    $payload = ['status' => 'completed', 'conclusion' => 'neutral', 'output' => ['title' => 'Done', 'summary' => 'x']];

    expect(app(GitHubAppService::class)->updateCheckRun(12345, 'acme/widgets', 55, $payload))->toBeTrue();

    Http::assertSent(fn ($request): bool => $request->method() === 'PATCH'
        && str_ends_with($request->url(), '/repos/acme/widgets/check-runs/55')
        && $request['conclusion'] === 'neutral');
});

it('answers false and does not throw when a check run update fails', function (string $kind) {
    Http::fake($this->token + ['api.github.com/repos/acme/widgets/check-runs/55' => failingAnswer($kind)]);

    expect(app(GitHubAppService::class)->updateCheckRun(12345, 'acme/widgets', 55, ['status' => 'in_progress']))->toBeFalse();
})->with(['refusal', 'server error', 'lost connection']);
