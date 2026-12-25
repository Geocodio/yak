<?php

use App\Jobs\FlushFollowUpBatchJob;
use App\Jobs\HandlePullRequestSummonJob;
use App\Jobs\ProcessCIResultJob;
use App\Jobs\TriageReviewJob;
use App\Jobs\Webhooks\ProcessWebhookJob;
use App\Models\FollowUpPendingComment;
use App\Models\GitHubInstallationToken;
use App\Models\Repository;
use App\Models\YakTask;
use App\Providers\ChannelServiceProvider;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

const ALLOW_LIST_PR_URL = 'https://github.com/acme/web/pull/9';

beforeEach(function () {
    config()->set('yak.channels.github', [
        'app_id' => '123',
        'private_key' => 'key',
        'webhook_secret' => 'secret',
        'app_bot_login' => 'yak-bot[bot]',
        'installation_id' => 99,
    ]);
    config()->set('yak.followup.github_prefixes', '/yak');
    config()->set('yak.followup.github_review_triage_enabled', true);
    GitHubInstallationToken::create(['installation_id' => 99, 'token' => 'test-token', 'expires_at' => now()->addHour()]);
    (new ChannelServiceProvider(app()))->boot();
    Cache::flush();
    Bus::fake()->except(ProcessWebhookJob::class);

    Repository::factory()->create(['slug' => 'acme/web', 'github_full_name' => 'acme/web', 'is_active' => true, 'ci_system' => 'github_actions']);
});

function allowListPerson(string $kind): array
{
    return match ($kind) {
        'reader' => ['id' => 4004, 'permission' => Http::response(['role_name' => 'read', 'user' => ['id' => 4004]], 200)],
        'writer' => ['id' => 4004, 'permission' => Http::response(['role_name' => 'write', 'user' => ['id' => 4004]], 200)],
        'linked' => ['id' => TEST_GITHUB_PERSON_ID, 'permission' => Http::response(['role_name' => 'read'], 200)],
        'outage' => ['id' => 4004, 'permission' => Http::response([], 500)],
        'reused login' => ['id' => 4004, 'permission' => Http::response(['role_name' => 'write', 'user' => ['id' => 7007]], 200)],
    };
}

function sendAllowListEvent(string $shape, string $kind): TestResponse
{
    $person = allowListPerson($kind);
    Http::fake([
        'api.github.com/repos/acme/web/collaborators/*/permission' => $person['permission'],
        'api.github.com/*' => Http::response([], 201),
    ]);

    $user = ['login' => 'sam', 'id' => $person['id'], 'type' => 'User'];
    $repository = ['full_name' => 'acme/web'];

    [$event, $payload] = match ($shape) {
        'comment on a Yak pull request' => ['issue_comment', [
            'action' => 'created',
            'issue' => ['number' => 9, 'pull_request' => ['html_url' => ALLOW_LIST_PR_URL]],
            'comment' => ['id' => 42, 'body' => '/yak add tests', 'user' => $user],
        ]],
        'review with a prefix on a Yak pull request' => ['pull_request_review', [
            'action' => 'submitted',
            'review' => ['id' => 500, 'state' => 'commented', 'body' => '/yak rename it', 'user' => $user],
            'pull_request' => ['number' => 9, 'html_url' => ALLOW_LIST_PR_URL],
        ]],
        'review without a prefix on a Yak pull request' => ['pull_request_review', [
            'action' => 'submitted',
            'review' => ['id' => 501, 'state' => 'commented', 'body' => 'Please rename it.', 'user' => $user],
            'pull_request' => ['number' => 9, 'html_url' => ALLOW_LIST_PR_URL],
        ]],
        'summon by comment' => ['issue_comment', [
            'action' => 'created',
            'issue' => ['number' => 12, 'pull_request' => ['html_url' => 'https://github.com/acme/web/pull/12']],
            'comment' => ['id' => 43, 'body' => '/yak look at this', 'user' => $user],
        ]],
        'summon by review' => ['pull_request_review', [
            'action' => 'submitted',
            'review' => ['id' => 502, 'state' => 'commented', 'body' => 'A few thoughts.', 'user' => $user],
            'pull_request' => ['number' => 12, 'html_url' => 'https://github.com/acme/web/pull/12'],
        ]],
    };

    $payload += ['repository' => $repository, 'sender' => $user];

    return test()->postJson('/webhooks/github', $payload, [
        'X-GitHub-Event' => $event,
        'X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', json_encode($payload), 'secret'),
    ]);
}

function startedByAllowListEvent(string $shape): bool
{
    return match ($shape) {
        'comment on a Yak pull request' => FollowUpPendingComment::count() > 0,
        'review with a prefix on a Yak pull request', 'review without a prefix on a Yak pull request' => Bus::dispatched(TriageReviewJob::class)->isNotEmpty(),
        default => Bus::dispatched(HandlePullRequestSummonJob::class)->isNotEmpty(),
    };
}

$shapes = [
    'comment on a Yak pull request',
    'review with a prefix on a Yak pull request',
    'review without a prefix on a Yak pull request',
    'summon by comment',
    'summon by review',
];

it('starts nothing and answers nothing for people without access', function (string $shape, string $kind) {
    YakTask::factory()->success()->create(['pr_url' => ALLOW_LIST_PR_URL, 'repo' => 'acme/web', 'branch_name' => 'yak/x']);

    sendAllowListEvent($shape, $kind)->assertOk();

    expect(startedByAllowListEvent($shape))->toBeFalse();
    Bus::assertNotDispatched(FlushFollowUpBatchJob::class);
    Http::assertNotSent(fn ($request): bool => $request->method() === 'POST');
})->with(fn () => collect($shapes)->crossJoin(['reader', 'outage', 'reused login'])->all());

it('starts the work for a writer and for a linked Yak user', function (string $shape, string $kind) {
    linkGitHubPerson();
    YakTask::factory()->success()->create(['pr_url' => ALLOW_LIST_PR_URL, 'repo' => 'acme/web', 'branch_name' => 'yak/x']);

    sendAllowListEvent($shape, $kind)->assertOk();

    expect(startedByAllowListEvent($shape))->toBeTrue();
})->with(fn () => collect($shapes)->crossJoin(['writer', 'linked'])->all());

it('matches a linked Yak user without calling the permission endpoint', function () {
    linkGitHubPerson();

    sendAllowListEvent('summon by comment', 'linked')->assertOk();

    Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/collaborators/'));
});

it('ignores a check result for a commit of a fork that reuses a Yak branch name', function () {
    YakTask::factory()->awaitingCi()->create(['repo' => 'acme/web', 'branch_name' => 'yak/x']);
    Http::fake(['api.github.com/repos/acme/web/branches/*' => Http::response(['commit' => ['sha' => 'real-head']]), 'api.github.com/repos/acme/web/commits/*/check-suites*' => Http::response(['check_suites' => []]), 'api.github.com/repos/acme/web/actions/runs*' => Http::response(['workflow_runs' => []])]);

    $payload = [
        'action' => 'completed',
        'check_suite' => ['head_branch' => 'yak/x', 'head_sha' => 'fork-commit', 'conclusion' => 'success', 'pull_requests' => []],
        'repository' => ['full_name' => 'acme/web'],
    ];

    test()->postJson('/webhooks/github', $payload, [
        'X-GitHub-Event' => 'check_suite',
        'X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', json_encode($payload), 'secret'),
    ])->assertOk()->assertWebhookJsonPath('skipped', 'commit is not the head of the branch on the repository');

    Bus::assertNotDispatched(ProcessCIResultJob::class);
});

it('counts a check result for the head of the branch on the repository', function () {
    $task = YakTask::factory()->awaitingCi()->create(['repo' => 'acme/web', 'branch_name' => 'yak/x']);
    Http::fake(['api.github.com/repos/acme/web/branches/*' => Http::response(['commit' => ['sha' => 'real-head']]), 'api.github.com/repos/acme/web/commits/*/check-suites*' => Http::response(['check_suites' => []]), 'api.github.com/repos/acme/web/actions/runs*' => Http::response(['workflow_runs' => []])]);

    $payload = [
        'action' => 'completed',
        'check_suite' => ['head_branch' => 'yak/x', 'head_sha' => 'real-head', 'conclusion' => 'success', 'pull_requests' => []],
        'repository' => ['full_name' => 'acme/web'],
    ];

    test()->postJson('/webhooks/github', $payload, [
        'X-GitHub-Event' => 'check_suite',
        'X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', json_encode($payload), 'secret'),
    ])->assertOk()->assertWebhookJsonPath('dispatched', true);

    Bus::assertDispatched(ProcessCIResultJob::class, fn ($job): bool => $job->task->is($task));
});
