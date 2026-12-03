<?php

use App\Channels\GitHub\AppService as GitHubAppService;
use App\Models\GitHubInstallationToken;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config()->set('yak.channels.github.installation_id', 4242);

    GitHubInstallationToken::create([
        'installation_id' => 4242,
        'token' => 'test-token',
        'expires_at' => now()->addHour(),
    ]);
});

it('assigns a login GitHub allows', function () {
    Http::fake([
        'api.github.com/repos/acme/web/assignees/alice' => Http::response('', 204),
        'api.github.com/repos/acme/web/issues/9/assignees' => Http::response(['number' => 9], 201),
    ]);

    expect(app(GitHubAppService::class)->assignIfAllowed(4242, 'acme/web', 9, 'alice'))->toBeTrue();

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->url() === 'https://api.github.com/repos/acme/web/issues/9/assignees'
        && $request['assignees'] === ['alice']);
});

it('sends no assignee request when the login cannot be assigned', function () {
    Http::fake(['api.github.com/repos/acme/web/assignees/alice' => Http::response(['message' => 'Not Found'], 404)]);

    expect(app(GitHubAppService::class)->assignIfAllowed(4242, 'acme/web', 9, 'alice'))->toBeFalse();

    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST');
});

it('swaps the risk label for the new level', function () {
    Http::fake([
        'api.github.com/repos/acme/web/issues/9/labels' => Http::response([['name' => 'yak'], ['name' => 'risk: low']]),
        'api.github.com/repos/acme/web/labels' => Http::response(['name' => 'risk: high'], 201),
        'api.github.com/repos/acme/web/issues/9/labels/*' => Http::response([]),
    ]);

    app(GitHubAppService::class)->replaceRiskLabel(4242, 'acme/web', 9, 'high');

    expect(Http::recorded(fn (Request $request): bool => $request->method() === 'DELETE'))->toHaveCount(1);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE'
        && $request->url() === 'https://api.github.com/repos/acme/web/issues/9/labels/risk%3A%20low');

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->url() === 'https://api.github.com/repos/acme/web/labels'
        && $request['name'] === 'risk: high'
        && $request['color'] === 'eb6834');
    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->url() === 'https://api.github.com/repos/acme/web/issues/9/labels'
        && $request['labels'] === ['risk: high']);
});

it('ignores a 422 when the risk label already exists', function () {
    Http::fake([
        'api.github.com/repos/acme/web/issues/9/labels' => Http::response([]),
        'api.github.com/repos/acme/web/labels' => Http::response(['message' => 'Validation Failed'], 422),
    ]);

    app(GitHubAppService::class)->replaceRiskLabel(4242, 'acme/web', 9, 'medium');

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->url() === 'https://api.github.com/repos/acme/web/issues/9/labels'
        && $request['labels'] === ['risk: medium']);
});

it('sends no write when the PR already carries exactly the wanted label', function () {
    Http::fake(['api.github.com/repos/acme/web/issues/9/labels' => Http::response([['name' => 'risk: low']])]);

    app(GitHubAppService::class)->replaceRiskLabel(4242, 'acme/web', 9, 'low');

    Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET');
});

it('only removes risk labels when the level is null', function () {
    Http::fake([
        'api.github.com/repos/acme/web/issues/9/labels' => Http::response([['name' => 'yak'], ['name' => 'risk: low']]),
        'api.github.com/repos/acme/web/issues/9/labels/*' => Http::response([]),
    ]);

    app(GitHubAppService::class)->replaceRiskLabel(4242, 'acme/web', 9, null);

    expect(Http::recorded(fn (Request $request): bool => $request->method() === 'DELETE'))->toHaveCount(1);
    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST');
});
