<?php

use App\Channels\GitHub\AppService;
use App\Exceptions\PullRequestReviewRejected;
use App\Models\GitHubInstallationToken;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    GitHubInstallationToken::factory()->create(['installation_id' => 42]);
});

it('posts a review pinned to the reviewed commit when there is one', function (string $event, ?string $sha) {
    Http::fake(['api.github.com/repos/acme/api/pulls/42/reviews' => Http::response(['id' => 77777])]);
    $comments = [['path' => 'app/Foo.php', 'line' => 12, 'body' => 'Fix me.']];

    expect(app(AppService::class)->createPullRequestReview(42, 'acme/api', 42, 'Review', $event, $comments, $sha)['id'])->toBe(77777);

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->data() === array_filter(['body' => 'Review', 'event' => $event, 'comments' => $comments, 'commit_id' => $sha]));
})->with([['APPROVE', 'reviewed-sha'], ['REQUEST_CHANGES', 'reviewed-sha'], ['COMMENT', null]]);

/** What GitHub answers to each attempt to post a review, and the reviews it lists in between. */
function fakeReviewPosts(array $posts, array $listed = []): void
{
    $answers = Http::sequence($posts);
    Http::fake(['api.github.com/repos/acme/api/pulls/42/reviews*' => fn (Request $request) => $request->method() === 'GET' ? Http::response($listed) : $answers($request)]);
}

function postReviewOnAcme(): array
{
    return app(AppService::class)->createPullRequestReview(42, 'acme/api', 42, "Review\n\nBody\n", 'REQUEST_CHANGES', [['path' => 'app/Foo.php', 'line' => 12, 'body' => 'Fix me.']], 'reviewed-sha');
}

function sentReviewPosts(): array
{
    return Http::recorded(fn (Request $request): bool => $request->method() === 'POST')->map(fn (array $exchange): array => $exchange[0]->data())->values()->all();
}

it('sends the same review again when GitHub fails for a moment', function (int $status) {
    fakeReviewPosts([Http::response('', $status), Http::response(['id' => 77777])]);

    expect(postReviewOnAcme()['id'])->toBe(77777);

    $posts = sentReviewPosts();
    expect($posts)->toHaveCount(2)
        ->and($posts[1])->toBe($posts[0])
        ->and($posts[1]['event'])->toBe('REQUEST_CHANGES');
})->with([500, 502, 429]);

it('gives up after three attempts without calling it a rejection', function () {
    fakeReviewPosts(array_fill(0, 3, Http::response('', 500)));

    expect(postReviewOnAcme(...))->toThrow(fn (RuntimeException $exception) => expect($exception)->not->toBeInstanceOf(PullRequestReviewRejected::class));
    expect(sentReviewPosts())->toHaveCount(3);
});

it('does not repeat a review that GitHub rejects', function () {
    fakeReviewPosts([Http::response(['message' => 'Unprocessable Entity'], 422)]);

    expect(postReviewOnAcme(...))->toThrow(PullRequestReviewRejected::class);
    expect(sentReviewPosts())->toHaveCount(1);
});

it('uses the review GitHub saved although it answered with an error', function (array $difference, int $id) {
    $saved = ['id' => 555, 'body' => "Review\r\n\r\nBody", 'commit_id' => 'reviewed-sha', 'submitted_at' => now()->toIso8601String()];
    fakeReviewPosts([Http::response('', 502), Http::response(['id' => 77777])], [[...$saved, ...$difference]]);

    expect(postReviewOnAcme()['id'])->toBe($id);
})->with([
    'the same review' => [[], 555],
    'another text' => [['body' => 'Other'], 77777],
    'another commit' => [['commit_id' => 'older-sha'], 77777],
    'a review from before' => [['submitted_at' => '2020-01-01T00:00:00Z'], 77777],
]);

it('reads pull requests, review comments, one comment and reactions', function () {
    Http::fake([
        'api.github.com/repos/acme/api/pulls?*' => Http::response([['number' => 1], ['number' => 2]]),
        'api.github.com/repos/acme/api/pulls/42/reviews/7/comments*' => Http::response([['id' => 111], ['id' => 112, 'path' => 'app/Bar.php']]),
        'api.github.com/repos/acme/api/pulls/comments/5' => Http::response(['body' => 'Also the list item schema.', 'user' => ['login' => 'yak-bot[bot]']]),
        'api.github.com/repos/acme/api/pulls/comments/6' => Http::response(['message' => 'Not Found'], 404),
        'api.github.com/repos/acme/api/pulls/comments/999/reactions*' => Http::response([['content' => '+1'], ['content' => '-1']]),
    ]);
    $github = app(AppService::class);

    expect(array_column($github->listOpenPullRequests(42, 'acme/api'), 'number'))->toBe([1, 2])
        ->and($github->listReviewComments(42, 'acme/api', 42, 7))->toBe([['id' => 111], ['id' => 112, 'path' => 'app/Bar.php']])
        ->and($github->getReviewComment(42, 'acme/api', 5))->toBe(['author' => 'yak-bot[bot]', 'body' => 'Also the list item schema.'])
        ->and($github->getReviewComment(42, 'acme/api', 6))->toBeNull()
        ->and(array_column($github->listCommentReactions(42, 'acme/api', 999), 'content'))->toBe(['+1', '-1']);
});

it('lists review threads with their resolution and comment ids', function () {
    Http::fake(['api.github.com/graphql' => Http::response(['data' => ['repository' => ['pullRequest' => ['reviewThreads' => ['nodes' => [
        ['id' => 'PRRT_1', 'isResolved' => true, 'comments' => ['nodes' => [['databaseId' => 1001]]]],
        ['id' => 'PRRT_2', 'isResolved' => false, 'comments' => ['nodes' => [['databaseId' => 2001], ['databaseId' => 2002]]]],
    ]]]]]])]);

    expect(app(AppService::class)->listReviewThreads(42, 'acme/api', 9))->toBe([
        ['thread_id' => 'PRRT_1', 'is_resolved' => true, 'comment_database_ids' => [1001]],
        ['thread_id' => 'PRRT_2', 'is_resolved' => false, 'comment_database_ids' => [2001, 2002]],
    ]);
    Http::assertSent(fn (Request $request): bool => str_contains($request['query'], 'reviewThreads')
        && $request['variables'] === ['owner' => 'acme', 'name' => 'api', 'number' => 9]);
});

it('throws when GraphQL answers with errors', function () {
    Http::fake(['api.github.com/graphql' => Http::response(['errors' => [['message' => 'Resource not accessible by integration']]])]);

    app(AppService::class)->listReviewThreads(42, 'acme/api', 9);
})->throws(RuntimeException::class, 'GraphQL');

it('resolves only the open threads that hold the given comments, and never throws', function () {
    $isDown = false;
    Http::fake(['api.github.com/graphql' => function (Request $request) use (&$isDown) {
        if ($isDown) {
            return Http::response(['message' => 'down'], 502);
        }

        if (str_contains($request['query'], 'resolveReviewThread')) {
            return Http::response(['data' => ['resolveReviewThread' => ['thread' => ['id' => $request['variables']['threadId']]]]]);
        }

        return Http::response(['data' => ['repository' => ['pullRequest' => ['reviewThreads' => ['nodes' => [
            ['id' => 'T1', 'isResolved' => false, 'comments' => ['nodes' => [['databaseId' => 900], ['databaseId' => 950]]]],
            ['id' => 'T2', 'isResolved' => true, 'comments' => ['nodes' => [['databaseId' => 901]]]],
            ['id' => 'T3', 'isResolved' => false, 'comments' => ['nodes' => [['databaseId' => 902]]]],
        ]]]]]]);
    }]);

    app(AppService::class)->resolveReviewThreadsOf(42, 'acme/api', 9, [900, 901]);

    $resolved = Http::recorded(fn (Request $request): bool => str_contains($request['query'], 'resolveReviewThread'))
        ->map(fn (array $pair): string => $pair[0]['variables']['threadId'])->values()->all();
    expect($resolved)->toBe(['T1']);

    $isDown = true;
    app(AppService::class)->resolveReviewThreadsOf(42, 'acme/api', 9, [900]);
});

it('replies to a review comment, and throws when GitHub rejects the reply', function () {
    Http::fake([
        'api.github.com/repos/acme/api/pulls/42/comments/9999/replies' => Http::response(['id' => 88888]),
        'api.github.com/repos/acme/api/pulls/42/comments/1/replies' => Http::response(['message' => 'Not Found'], 404),
    ]);

    expect(app(AppService::class)->replyToReviewComment(42, 'acme/api', 42, 9999, 'Fixed in c0ffee1.')['id'])->toBe(88888)
        ->and(fn () => app(AppService::class)->replyToReviewComment(42, 'acme/api', 42, 1, 'body'))->toThrow(RuntimeException::class, 'GitHub rejected review-comment reply');
    Http::assertSent(fn (Request $request): bool => $request->data() === ['body' => 'Fixed in c0ffee1.']);
});

it('updates and dismisses a review', function () {
    Http::fake([
        'api.github.com/repos/acme/api/pulls/42/reviews/77' => Http::response(['id' => 77]),
        'api.github.com/repos/acme/api/pulls/42/reviews/77/dismissals' => Http::response(['state' => 'DISMISSED']),
    ]);

    expect(app(AppService::class)->updatePullRequestReview(42, 'acme/api', 42, 77, 'New body.'))->toBeTrue();
    app(AppService::class)->dismissPullRequestReview(42, 'acme/api', 42, 77, 'Superseded.');

    Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT' && $request->data() === ['body' => 'New body.']);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT' && $request->data() === ['message' => 'Superseded.', 'event' => 'DISMISS']);
});

it('counts a comment review as dismissed and still fails on other rejections', function () {
    $rejection = fn (string $error) => Http::response(['message' => 'Validation Failed', 'errors' => [$error]], 422);
    Http::fake([
        'api.github.com/repos/acme/api/pulls/42/reviews/77/dismissals' => $rejection('Can not dismiss a commented pull request review'),
        'api.github.com/repos/acme/api/pulls/42/reviews/78/dismissals' => $rejection('Something else'),
    ]);

    app(AppService::class)->dismissPullRequestReviewOrFail(42, 'acme/api', 42, 77, 'Superseded.');

    expect(fn () => app(AppService::class)->dismissPullRequestReviewOrFail(42, 'acme/api', 42, 78, 'Superseded.'))->toThrow(RequestException::class);
});

it('marks a compare truncated only past the commits of the page or 300 files', function (int $aheadBy, int $commits, int $files, bool $isTruncated) {
    Http::fake(['api.github.com/repos/acme/api/compare/base...head*' => Http::response([
        'ahead_by' => $aheadBy,
        'commits' => array_fill(0, $commits, ['sha' => 'abc']),
        'files' => array_fill(0, $files, ['filename' => 'a.php']),
    ])]);

    expect(app(AppService::class)->compareForReview(42, 'acme/api', 'base', 'head')['isTruncated'])->toBe($isTruncated);
})->with([
    '150 commits, one page of 100' => [150, 100, 5, true],
    '120 files' => [10, 10, 120, false],
    '300 files' => [10, 10, 300, true],
    'everything' => [10, 10, 5, false],
]);

it('requests review from the given logins, and throws when GitHub rejects it', function () {
    Http::fake([
        'api.github.com/repos/acme/web/pulls/9/requested_reviewers' => Http::response(['number' => 9], 201),
        'api.github.com/repos/acme/web/pulls/8/requested_reviewers' => Http::response(['message' => 'Review cannot be requested from pull request author.'], 422),
    ]);

    app(AppService::class)->requestReviewers(42, 'acme/web', 9, ['alice', 'bob']);

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && $request['reviewers'] === ['alice', 'bob']);
    expect(fn () => app(AppService::class)->requestReviewers(42, 'acme/web', 8, ['yak-bot[bot]']))->toThrow(RuntimeException::class, 'status 422');
});

it('assigns only a login that GitHub allows', function (int $status, bool $isAssigned) {
    Http::fake([
        'api.github.com/repos/acme/web/assignees/alice' => Http::response('', $status),
        'api.github.com/repos/acme/web/issues/9/assignees' => Http::response(['number' => 9], 201),
    ]);

    expect(app(AppService::class)->assignIfAllowed(42, 'acme/web', 9, 'alice'))->toBe($isAssigned);

    Http::assertSentCount($isAssigned ? 2 : 1);
    if ($isAssigned) {
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && $request['assignees'] === ['alice']);
    }
})->with([[204, true], [404, false]]);

it('leaves a pull request with exactly the wanted risk label', function (array $current, ?string $level, int $createStatus, array $writes) {
    Http::fake([
        'api.github.com/repos/acme/web/issues/9/labels' => Http::response(array_map(fn (string $name): array => ['name' => $name], $current)),
        'api.github.com/repos/acme/web/issues/9/labels/*' => Http::response([]),
        'api.github.com/repos/acme/web/labels' => Http::response([], $createStatus),
    ]);

    app(AppService::class)->replaceRiskLabel(42, 'acme/web', 9, $level);

    $sent = Http::recorded(fn (Request $request): bool => $request->method() !== 'GET')
        ->map(fn (array $pair): array => [$pair[0]->method(), str_replace('https://api.github.com/repos/acme/web/', '', $pair[0]->url()), $pair[0]->data()])
        ->values()->all();
    expect($sent)->toBe($writes);
})->with([
    'swaps the level' => [['yak', 'risk: low'], 'high', 201, [
        ['POST', 'labels', ['name' => 'risk: high', 'color' => 'eb6834']],
        ['DELETE', 'issues/9/labels/risk%3A%20low', []],
        ['POST', 'issues/9/labels', ['labels' => ['risk: high']]],
    ]],
    'the label exists in the repository' => [[], 'medium', 422, [
        ['POST', 'labels', ['name' => 'risk: medium', 'color' => '2572cc']],
        ['POST', 'issues/9/labels', ['labels' => ['risk: medium']]],
    ]],
    'already right' => [['risk: low'], 'low', 201, []],
    'no level' => [['yak', 'risk: low'], null, 201, [['DELETE', 'issues/9/labels/risk%3A%20low', []]]],
]);

it('throws and adds no second risk label when the old one cannot be read or removed', function (int $readStatus, int $removeStatus, string $message) {
    Http::fake([
        'api.github.com/repos/acme/web/issues/9/labels' => Http::response($readStatus === 200 ? [['name' => 'risk: low']] : ['message' => 'Server Error'], $readStatus),
        'api.github.com/repos/acme/web/issues/9/labels/*' => Http::response([], $removeStatus),
        'api.github.com/repos/acme/web/labels' => Http::response([], 201),
    ]);

    expect(fn () => app(AppService::class)->replaceRiskLabel(42, 'acme/web', 9, 'high'))->toThrow($message);

    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/issues/9/labels'));
})->with(['not read' => [502, 200, 'status code 502'], 'not removed' => [200, 502, 'GitHub rejected label removal (status 502)']]);
