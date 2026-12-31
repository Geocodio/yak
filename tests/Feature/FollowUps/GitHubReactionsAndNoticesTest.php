<?php

use App\Channels\ChannelRegistry;
use App\Channels\GitHub\AppService;
use App\Enums\NotificationType;
use App\Jobs\SendNotificationJob;
use App\Models\GitHubInstallationToken;
use App\Models\YakTask;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config()->set('yak.channels.github.installation_id', 4242);
    GitHubInstallationToken::factory()->create(['installation_id' => 4242, 'token' => 't', 'expires_at' => now()->addHour()]);
});

it('adds a reaction on the right comment endpoint and returns its id', function (bool $isReviewComment, string $path) {
    Http::fake(['api.github.com/*' => Http::response(['id' => 9001], 201)]);

    expect(app(AppService::class)->addReaction(4242, 'acme/web', 77, 'eyes', $isReviewComment))->toBe(9001);

    Http::assertSent(fn ($request) => $request->method() === 'POST'
        && $request->url() === "https://api.github.com/repos/acme/web/{$path}/comments/77/reactions"
        && $request['content'] === 'eyes');
})->with([[false, 'issues'], [true, 'pulls']]);

it('removes a reaction on the right comment endpoint', function (bool $isReviewComment, string $path) {
    Http::fake(['api.github.com/*' => Http::response('', 204)]);

    app(AppService::class)->removeReaction(4242, 'acme/web', 77, 9001, $isReviewComment);

    Http::assertSent(fn ($request) => $request->method() === 'DELETE'
        && $request->url() === "https://api.github.com/repos/acme/web/{$path}/comments/77/reactions/9001");
})->with([[false, 'issues'], [true, 'pulls']]);

it('answers a failed reaction without throwing', function () {
    Http::fake([
        'api.github.com/graphql' => Http::response('boom', 502),
        'api.github.com/*' => Http::response([], 500),
    ]);

    expect(app(AppService::class)->addReaction(4242, 'acme/web', 77, 'eyes'))->toBeNull()
        ->and(app(AppService::class)->addNodeReaction(4242, 'PRR_node', 'EYES'))->toBeFalse();
});

it('posts no pull request comment for a task that did not come from GitHub', function (string $source, NotificationType $type) {
    $task = YakTask::factory()->success()->create(['source' => $source, 'repo' => 'acme/web', 'pr_url' => 'https://github.com/acme/web/pull/9']);

    (new SendNotificationJob($task, $type, 'render failed'))->handle(app(ChannelRegistry::class));

    Http::assertNothingSent();
})->with([
    'dashboard' => ['dashboard', NotificationType::Progress],
    'sentry' => ['sentry', NotificationType::Error],
]);
