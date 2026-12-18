<?php

use App\Channels\GitHub\AppService as GitHubAppService;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $keyPair = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($keyPair, $privateKey);

    config()->set('yak.channels.github.installation_id', 12345);
    config()->set('yak.channels.github.app_id', '999');
    config()->set('yak.channels.github.private_key', $privateKey);
});

it('posts a COMMENT review with line-level comments', function () {
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response(['token' => 'tok-abc', 'expires_at' => now()->addHour()->toIso8601String()]),
        'api.github.com/repos/acme/api/pulls/42/reviews' => Http::response([
            'id' => 77777,
            'state' => 'COMMENTED',
        ]),
    ]);

    $result = app(GitHubAppService::class)->createPullRequestReview(
        12345,
        'acme/api',
        42,
        'Review body text.',
        'COMMENT',
        [
            ['path' => 'app/Foo.php', 'line' => 12, 'body' => 'Fix me.'],
        ],
    );

    expect($result['id'])->toBe(77777);

    Http::assertSent(function ($request): bool {
        if (! str_contains($request->url(), '/pulls/42/reviews')) {
            return false;
        }

        $body = json_decode((string) $request->body(), true);

        return $body['event'] === 'COMMENT'
            && $body['body'] === 'Review body text.'
            && count($body['comments']) === 1
            && $body['comments'][0]['path'] === 'app/Foo.php';
    });
});

it('lists open PRs with pagination', function () {
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response(['token' => 'x', 'expires_at' => now()->addHour()->toIso8601String()]),
        'api.github.com/repos/acme/api/pulls?state=open*' => Http::sequence()
            ->push([
                ['number' => 1, 'html_url' => 'u1', 'title' => 't', 'body' => 'b', 'draft' => false, 'user' => ['login' => 'a'], 'head' => ['ref' => 'h', 'sha' => 's1'], 'base' => ['ref' => 'main', 'sha' => 'b1']],
                ['number' => 2, 'html_url' => 'u2', 'title' => 't', 'body' => 'b', 'draft' => true, 'user' => ['login' => 'a'], 'head' => ['ref' => 'h', 'sha' => 's2'], 'base' => ['ref' => 'main', 'sha' => 'b2']],
            ])
            ->push([]),
    ]);

    $prs = app(GitHubAppService::class)->listOpenPullRequests(12345, 'acme/api');

    expect($prs)->toHaveCount(2);
});

it('pins approval and change requests to the reviewed commit', function (string $event) {
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response(['token' => 'tok', 'expires_at' => now()->addHour()->toIso8601String()]),
        'api.github.com/repos/acme/api/pulls/42/reviews' => Http::response(['id' => 1]),
    ]);

    app(GitHubAppService::class)->createPullRequestReview(12345, 'acme/api', 42, 'Review', $event, [], 'reviewed-sha');

    Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/pulls/42/reviews')
        && $request['event'] === $event && $request['commit_id'] === 'reviewed-sha');
})->with(['APPROVE', 'REQUEST_CHANGES', 'COMMENT']);

it('collects approval evidence without accepting missing or truncated review threads', function (string $case) {
    $threads = ['nodes' => [], 'pageInfo' => ['hasNextPage' => false]];
    if ($case === 'truncated') {
        $threads['pageInfo']['hasNextPage'] = true;
    }
    if ($case === 'unresolved') {
        $threads['nodes'] = [['isResolved' => false]];
    }
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response(['token' => 'tok', 'expires_at' => now()->addHour()->toIso8601String()]),
        'api.github.com/repos/acme/api/commits/sha/check-runs*' => Http::response(['total_count' => 0, 'check_runs' => []]),
        'api.github.com/repos/acme/api/commits/sha/status*' => Http::response(['total_count' => 0, 'statuses' => []]),
        'api.github.com/graphql' => Http::response($case === 'missing' ? [] : [
            'data' => ['repository' => ['pullRequest' => ['reviewThreads' => $threads]]],
        ]),
    ]);

    $evidence = app(GitHubAppService::class)->approvalEvidence(12345, 'acme/api', 42, 'sha', 'main');
    expect($evidence['threads_clear'])->toBe($case === 'complete')->and($evidence)->not->toHaveKey('dismiss_stale_reviews');
})->with(['complete', 'truncated', 'unresolved', 'missing']);

it('lists the inline comments of a submitted review', function () {
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response(['token' => 'x', 'expires_at' => now()->addHour()->toIso8601String()]),
        'api.github.com/repos/acme/api/pulls/42/reviews/77777/comments*' => Http::sequence()
            ->push([
                ['id' => 111, 'path' => 'app/Foo.php', 'line' => 12, 'body' => 'Fix me.'],
                ['id' => 112, 'path' => 'app/Bar.php', 'line' => 3, 'body' => 'Also me.'],
            ])
            ->push([]),
    ]);

    $comments = app(GitHubAppService::class)->listReviewComments(12345, 'acme/api', 42, 77777);

    expect($comments)->toHaveCount(2)
        ->and($comments[0]['id'])->toBe(111)
        ->and($comments[1]['path'])->toBe('app/Bar.php');
});

it('lists reactions on a review comment', function () {
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response(['token' => 'x', 'expires_at' => now()->addHour()->toIso8601String()]),
        'api.github.com/repos/acme/api/pulls/comments/999/reactions' => Http::response([
            ['id' => 1, 'user' => ['login' => 'maria', 'id' => 10], 'content' => '+1', 'created_at' => '2026-04-17T00:00:00Z'],
            ['id' => 2, 'user' => ['login' => 'bob', 'id' => 11], 'content' => '-1', 'created_at' => '2026-04-17T00:00:00Z'],
        ]),
    ]);

    $reactions = app(GitHubAppService::class)->listCommentReactions(12345, 'acme/api', 999);

    expect($reactions)->toHaveCount(2)
        ->and($reactions[0]['content'])->toBe('+1');
});

it('dismisses a review with a message', function () {
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response(['token' => 'x', 'expires_at' => now()->addHour()->toIso8601String()]),
        'api.github.com/repos/acme/api/pulls/42/reviews/77/dismissals' => Http::response(['id' => 77, 'state' => 'DISMISSED']),
    ]);

    app(GitHubAppService::class)
        ->dismissPullRequestReview(12345, 'acme/api', 42, 77, 'Superseded.');

    Http::assertSent(function ($request): bool {
        if (! str_contains($request->url(), '/reviews/77/dismissals')) {
            return false;
        }

        return str_contains((string) $request->body(), 'Superseded');
    });
});

it('treats a comment review as already dismissed and still fails on other rejections', function () {
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response(['token' => 'x', 'expires_at' => now()->addHour()->toIso8601String()]),
        'api.github.com/repos/acme/api/pulls/42/reviews/77/dismissals' => Http::response(['message' => 'Validation Failed', 'errors' => ['Can not dismiss a commented pull request review']], 422),
        'api.github.com/repos/acme/api/pulls/42/reviews/78/dismissals' => Http::response(['message' => 'Validation Failed', 'errors' => ['Something else']], 422),
    ]);

    $service = app(GitHubAppService::class);
    $service->dismissPullRequestReviewOrFail(12345, 'acme/api', 42, 77, 'Superseded.');

    expect(fn () => $service->dismissPullRequestReviewOrFail(12345, 'acme/api', 42, 78, 'Superseded.'))
        ->toThrow(RequestException::class);
});

it('lists review threads with isResolved and comment database ids', function () {
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response([
            'token' => 'tok-abc',
            'expires_at' => now()->addHour()->toIso8601String(),
        ]),
        'api.github.com/graphql' => Http::response([
            'data' => [
                'repository' => [
                    'pullRequest' => [
                        'reviewThreads' => [
                            'nodes' => [
                                [
                                    'id' => 'PRRT_1',
                                    'isResolved' => true,
                                    'comments' => ['nodes' => [['databaseId' => 1001]]],
                                ],
                                [
                                    'id' => 'PRRT_2',
                                    'isResolved' => false,
                                    'comments' => ['nodes' => [
                                        ['databaseId' => 2001],
                                        ['databaseId' => 2002],
                                    ]],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ]),
    ]);

    $threads = app(GitHubAppService::class)->listReviewThreads(12345, 'acme/api', 42);

    expect($threads)->toHaveCount(2)
        ->and($threads[0])->toBe([
            'thread_id' => 'PRRT_1',
            'is_resolved' => true,
            'comment_database_ids' => [1001],
        ])
        ->and($threads[1]['is_resolved'])->toBeFalse()
        ->and($threads[1]['comment_database_ids'])->toBe([2001, 2002]);

    Http::assertSent(function ($request): bool {
        if (! str_ends_with($request->url(), '/graphql')) {
            return false;
        }
        $body = json_decode((string) $request->body(), true);

        return is_string($body['query'] ?? null)
            && str_contains($body['query'], 'reviewThreads')
            && $body['variables'] === ['owner' => 'acme', 'name' => 'api', 'number' => 42];
    });
});

it('throws when GraphQL responds with errors', function () {
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response([
            'token' => 'tok', 'expires_at' => now()->addHour()->toIso8601String(),
        ]),
        'api.github.com/graphql' => Http::response([
            'errors' => [['message' => 'Resource not accessible by integration']],
        ]),
    ]);

    app(GitHubAppService::class)->listReviewThreads(12345, 'acme/api', 42);
})->throws(RuntimeException::class, 'GraphQL');

it('posts a reply to an existing review comment', function () {
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response([
            'token' => 'tok', 'expires_at' => now()->addHour()->toIso8601String(),
        ]),
        'api.github.com/repos/acme/api/pulls/42/comments/9999/replies' => Http::response([
            'id' => 88888,
            'body' => 'Fixed in c0ffee1.',
        ]),
    ]);

    $reply = app(GitHubAppService::class)->replyToReviewComment(12345, 'acme/api', 42, 9999, 'Fixed in c0ffee1.');

    expect($reply['id'])->toBe(88888);

    Http::assertSent(function ($request): bool {
        if (! str_ends_with($request->url(), '/comments/9999/replies')) {
            return false;
        }
        $body = json_decode((string) $request->body(), true);

        return $body === ['body' => 'Fixed in c0ffee1.'];
    });
});

it('throws on reply API failure', function () {
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response([
            'token' => 'tok', 'expires_at' => now()->addHour()->toIso8601String(),
        ]),
        'api.github.com/repos/acme/api/pulls/42/comments/9999/replies' => Http::response(
            ['message' => 'Not Found'],
            404,
        ),
    ]);

    app(GitHubAppService::class)->replyToReviewComment(12345, 'acme/api', 42, 9999, 'body');
})->throws(RuntimeException::class, 'GitHub rejected review-comment reply');

it('marks a review compare truncated only past the commits of the page or 300 files', function (int $aheadBy, int $commits, int $files, bool $isTruncated) {
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response(['token' => 'tok-abc', 'expires_at' => now()->addHour()->toIso8601String()]),
        'api.github.com/repos/acme/api/compare/*' => Http::response([
            'ahead_by' => $aheadBy,
            'commits' => array_fill(0, $commits, ['sha' => 'abc']),
            'files' => array_fill(0, $files, ['filename' => 'a.php']),
        ]),
    ]);

    expect(app(GitHubAppService::class)->compareForReview(12345, 'acme/api', 'base', 'head')['isTruncated'])->toBe($isTruncated);
})->with([
    '150 commits, one page of 100' => [150, 100, 5, true],
    '120 files' => [10, 10, 120, false],
    '300 files' => [10, 10, 300, true],
    'everything' => [10, 10, 5, false],
]);

it('resolves the open threads that hold the given comments, once, and never throws', function () {
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response(['token' => 'tok-abc', 'expires_at' => now()->addHour()->toIso8601String()]),
        'api.github.com/graphql' => function ($request) {
            if (str_contains($request['query'], 'resolveReviewThread')) {
                return Http::response(['data' => ['resolveReviewThread' => ['thread' => ['id' => $request['variables']['threadId']]]]]);
            }

            return Http::response(['data' => ['repository' => ['pullRequest' => ['reviewThreads' => ['nodes' => [
                ['id' => 'T1', 'isResolved' => false, 'comments' => ['nodes' => [['databaseId' => 900], ['databaseId' => 950]]]],
                ['id' => 'T2', 'isResolved' => true, 'comments' => ['nodes' => [['databaseId' => 901]]]],
                ['id' => 'T3', 'isResolved' => false, 'comments' => ['nodes' => [['databaseId' => 902]]]],
            ]]]]]]);
        },
    ]);

    app(GitHubAppService::class)->resolveReviewThreadsOf(12345, 'acme/api', 42, [900, 901]);

    $resolved = Http::recorded(fn ($request) => str_contains((string) ($request['query'] ?? ''), 'resolveReviewThread'))->map(fn ($pair) => $pair[0]['variables']['threadId'])->values()->all();
    expect($resolved)->toBe(['T1']);

    Http::fake(['api.github.com/graphql' => Http::response(['message' => 'down'], 502)]);
    app(GitHubAppService::class)->resolveReviewThreadsOf(12345, 'acme/api', 42, [900]);
});
