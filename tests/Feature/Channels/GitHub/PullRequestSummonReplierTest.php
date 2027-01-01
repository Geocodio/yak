<?php

use App\Channels\GitHub\PullRequestSummonReplier;
use App\Models\GitHubInstallationToken;
use App\Models\Repository;
use App\Models\YakTask;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    config()->set('yak.channels.github.installation_id', 99);
    GitHubInstallationToken::create(['installation_id' => 99, 'token' => 't', 'expires_at' => now()->addHour()]);
});

it('replies in the review thread, and on the pull request when that fails', function (int $status, array $paths) {
    Http::fake([
        'api.github.com/repos/acme/web/pulls/9/comments/555/replies' => Http::response(['id' => 1], $status),
        'api.github.com/repos/acme/web/issues/9/comments' => Http::response(['id' => 1], 201),
    ]);

    app(PullRequestSummonReplier::class)->reply('acme/web', 9, 555, 'On it.');

    expect(Http::recorded()->map(fn (array $pair): array => [str_replace('https://api.github.com/repos/acme/web', '', $pair[0]->url()), $pair[0]['body']])->all())
        ->toBe(array_map(fn (string $path): array => [$path, 'On it.'], $paths));
})->with([
    'a thread' => [201, ['/pulls/9/comments/555/replies']],
    'a locked thread' => [422, ['/pulls/9/comments/555/replies', '/issues/9/comments']],
]);

it('replies for a task with a link to it', function () {
    Http::fake(['api.github.com/repos/acme/web/issues/9/comments' => Http::response(['id' => 1], 201)]);
    Repository::factory()->create(['slug' => 'web', 'github_full_name' => 'acme/web']);
    $task = YakTask::factory()->create(['repo' => 'web', 'pr_number' => 9, 'summon_review_comment_id' => null]);

    app(PullRequestSummonReplier::class)->replyForTask($task, 'Done.');

    Http::assertSent(fn (Request $request): bool => str_starts_with($request['body'], "Done.\n\n[")
        && str_contains($request['body'], route('threads.show', $task->thread()->first())));
});
