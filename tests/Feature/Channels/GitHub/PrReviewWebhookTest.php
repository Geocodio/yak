<?php

use App\Actions\EnqueuePrReview;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Jobs\RunYakReviewJob;
use App\Jobs\Webhooks\ProcessWebhookJob;
use App\Jobs\WithdrawApprovalsOnPushJob;
use App\Models\PrReview;
use App\Models\PrReviewSkip;
use App\Models\Repository;
use App\Models\YakTask;
use App\Providers\ChannelServiceProvider;
use Illuminate\Support\Facades\Bus;

beforeEach(function () {
    linkGitHubPerson();

    config()->set('yak.channels.github', [
        'app_id' => '123',
        'private_key' => 'key',
        'webhook_secret' => 'secret',
        'app_bot_login' => 'yak-bot[bot]',
    ]);

    (new ChannelServiceProvider(app()))->boot();
});

function signGhPayload(string $payload): string
{
    return 'sha256=' . hash_hmac('sha256', $payload, 'secret');
}

it('handles pull_request events at the legacy /webhooks/ci/github URL', function () {
    Bus::fake()->except([ProcessWebhookJob::class, WithdrawApprovalsOnPushJob::class]);

    Repository::factory()->create([
        'slug' => 'acme/api',
        'is_active' => true,
        'pr_review_enabled' => true,
        'git_url' => 'https://github.com/acme/api.git',
    ]);

    $payload = [
        'action' => 'opened',
        'pull_request' => [
            'html_url' => 'https://github.com/acme/api/pull/99',
            'number' => 99, 'title' => '', 'body' => '',
            'draft' => false, 'user' => ['login' => 'alex', 'id' => TEST_GITHUB_PERSON_ID],
            'head' => ['ref' => 'x', 'sha' => 'a', 'repo' => ['full_name' => 'acme/api']], 'base' => ['ref' => 'main', 'sha' => 'b'],
        ],
        'repository' => ['full_name' => 'acme/api'],
    ];
    $body = json_encode($payload);

    $this->postJson('/webhooks/ci/github', $payload, [
        'X-GitHub-Event' => 'pull_request',
        'X-Hub-Signature-256' => signGhPayload($body),
    ])->assertOk();

    expect(YakTask::where('mode', TaskMode::Review)->count())->toBe(1);
});

it('enqueues a full review task for pull_request.opened on a non-draft PR', function () {
    Bus::fake()->except([ProcessWebhookJob::class, WithdrawApprovalsOnPushJob::class]);

    Repository::factory()->create([
        'slug' => 'acme/api',
        'is_active' => true,
        'pr_review_enabled' => true,
        'git_url' => 'https://github.com/acme/api.git',
    ]);

    $payload = [
        'action' => 'opened',
        'pull_request' => [
            'html_url' => 'https://github.com/acme/api/pull/1',
            'number' => 1,
            'title' => 'T',
            'body' => 'B',
            'draft' => false,
            'user' => ['login' => 'alex', 'id' => TEST_GITHUB_PERSON_ID],
            'head' => ['ref' => 'feat/x', 'sha' => 'aaa', 'repo' => ['full_name' => 'acme/api']],
            'base' => ['ref' => 'main', 'sha' => 'bbb'],
        ],
        'repository' => ['full_name' => 'acme/api'],
    ];
    $body = json_encode($payload);

    $response = $this->postJson('/webhooks/github', $payload, [
        'X-GitHub-Event' => 'pull_request',
        'X-Hub-Signature-256' => signGhPayload($body),
    ]);

    $response->assertOk();

    expect(YakTask::where('mode', TaskMode::Review)->count())->toBe(1);
});

it('skips draft PRs', function () {
    Bus::fake()->except([ProcessWebhookJob::class, WithdrawApprovalsOnPushJob::class]);

    Repository::factory()->create(['slug' => 'acme/api', 'is_active' => true, 'pr_review_enabled' => true]);

    $payload = [
        'action' => 'opened',
        'pull_request' => [
            'html_url' => 'https://github.com/acme/api/pull/2',
            'draft' => true,
            'user' => ['login' => 'alex', 'id' => TEST_GITHUB_PERSON_ID],
            'head' => ['ref' => 'x', 'sha' => 'a', 'repo' => ['full_name' => 'acme/api']], 'base' => ['ref' => 'main', 'sha' => 'b'],
            'number' => 2, 'title' => '', 'body' => '',
        ],
        'repository' => ['full_name' => 'acme/api'],
    ];
    $body = json_encode($payload);

    $this->postJson('/webhooks/github', $payload, [
        'X-GitHub-Event' => 'pull_request',
        'X-Hub-Signature-256' => signGhPayload($body),
    ])->assertOk();

    expect(YakTask::count())->toBe(0);
});

it('reviews Yak-authored PRs by default', function () {
    Bus::fake()->except([ProcessWebhookJob::class, WithdrawApprovalsOnPushJob::class]);

    Repository::factory()->create(['slug' => 'acme/api', 'is_active' => true, 'pr_review_enabled' => true]);

    $payload = [
        'action' => 'opened',
        'pull_request' => [
            'html_url' => 'https://github.com/acme/api/pull/3',
            'draft' => false,
            'user' => ['login' => 'yak-bot[bot]'],
            'head' => ['ref' => 'x', 'sha' => 'a', 'repo' => ['full_name' => 'acme/api']], 'base' => ['ref' => 'main', 'sha' => 'b'],
            'number' => 3, 'title' => '', 'body' => '',
        ],
        'repository' => ['full_name' => 'acme/api'],
    ];
    $body = json_encode($payload);

    $this->postJson('/webhooks/github', $payload, [
        'X-GitHub-Event' => 'pull_request',
        'X-Hub-Signature-256' => signGhPayload($body),
    ])->assertOk();

    expect(YakTask::where('mode', TaskMode::Review)->count())->toBe(1);
});

it('skips Yak-authored PRs when self review is disabled', function () {
    Bus::fake()->except([ProcessWebhookJob::class, WithdrawApprovalsOnPushJob::class]);
    config()->set('yak.pr_review.self_review_enabled', false);

    Repository::factory()->create(['slug' => 'acme/api', 'is_active' => true, 'pr_review_enabled' => true]);

    $payload = [
        'action' => 'opened',
        'pull_request' => [
            'html_url' => 'https://github.com/acme/api/pull/3',
            'draft' => false,
            'user' => ['login' => 'yak-bot[bot]'],
            'head' => ['ref' => 'x', 'sha' => 'a', 'repo' => ['full_name' => 'acme/api']], 'base' => ['ref' => 'main', 'sha' => 'b'],
            'number' => 3, 'title' => '', 'body' => '',
        ],
        'repository' => ['full_name' => 'acme/api'],
    ];
    $body = json_encode($payload);

    $this->postJson('/webhooks/github', $payload, [
        'X-GitHub-Event' => 'pull_request',
        'X-Hub-Signature-256' => signGhPayload($body),
    ])->assertOk();

    expect(YakTask::count())->toBe(0);
});

it('skips when the repo has pr_review_enabled = false', function () {
    Bus::fake()->except([ProcessWebhookJob::class, WithdrawApprovalsOnPushJob::class]);

    Repository::factory()->create(['slug' => 'acme/api', 'is_active' => true, 'pr_review_enabled' => false]);

    $payload = [
        'action' => 'opened',
        'pull_request' => [
            'html_url' => 'https://github.com/acme/api/pull/4',
            'draft' => false, 'user' => ['login' => 'alex', 'id' => TEST_GITHUB_PERSON_ID],
            'head' => ['ref' => 'x', 'sha' => 'a', 'repo' => ['full_name' => 'acme/api']], 'base' => ['ref' => 'main', 'sha' => 'b'],
            'number' => 4, 'title' => '', 'body' => '',
        ],
        'repository' => ['full_name' => 'acme/api'],
    ];
    $body = json_encode($payload);

    $this->postJson('/webhooks/github', $payload, [
        'X-GitHub-Event' => 'pull_request',
        'X-Hub-Signature-256' => signGhPayload($body),
    ])->assertOk();

    expect(YakTask::count())->toBe(0);
});

it('triggers on ready_for_review', function () {
    Bus::fake()->except([ProcessWebhookJob::class, WithdrawApprovalsOnPushJob::class]);
    Repository::factory()->create(['slug' => 'acme/api', 'is_active' => true, 'pr_review_enabled' => true]);

    $payload = [
        'action' => 'ready_for_review',
        'pull_request' => [
            'html_url' => 'https://github.com/acme/api/pull/10',
            'draft' => false, 'user' => ['login' => 'm', 'id' => TEST_GITHUB_PERSON_ID],
            'head' => ['ref' => 'x', 'sha' => 'a', 'repo' => ['full_name' => 'acme/api']], 'base' => ['ref' => 'main', 'sha' => 'b'],
            'number' => 10, 'title' => '', 'body' => '',
        ],
        'repository' => ['full_name' => 'acme/api'],
    ];
    $body = json_encode($payload);

    $this->postJson('/webhooks/github', $payload, [
        'X-GitHub-Event' => 'pull_request',
        'X-Hub-Signature-256' => signGhPayload($body),
    ])->assertOk();

    $task = YakTask::where('mode', TaskMode::Review)->first();
    expect(json_decode($task->context, true)['review_scope'])->toBe('full');
});

it('triggers full review on reopened', function () {
    Bus::fake()->except([ProcessWebhookJob::class, WithdrawApprovalsOnPushJob::class]);
    Repository::factory()->create(['slug' => 'acme/api', 'is_active' => true, 'pr_review_enabled' => true]);

    $payload = [
        'action' => 'reopened',
        'pull_request' => [
            'html_url' => 'https://github.com/acme/api/pull/11',
            'draft' => false, 'user' => ['login' => 'm', 'id' => TEST_GITHUB_PERSON_ID],
            'head' => ['ref' => 'x', 'sha' => 'a', 'repo' => ['full_name' => 'acme/api']], 'base' => ['ref' => 'main', 'sha' => 'b'],
            'number' => 11, 'title' => '', 'body' => '',
        ],
        'repository' => ['full_name' => 'acme/api'],
    ];
    $body = json_encode($payload);

    $this->postJson('/webhooks/github', $payload, [
        'X-GitHub-Event' => 'pull_request',
        'X-Hub-Signature-256' => signGhPayload($body),
    ])->assertOk();

    $task = YakTask::where('mode', TaskMode::Review)->first();
    expect(json_decode($task->context, true)['review_scope'])->toBe('full');
});

it('does not trigger a review on synchronize (new commits)', function () {
    Bus::fake()->except([ProcessWebhookJob::class, WithdrawApprovalsOnPushJob::class]);
    $repo = Repository::factory()->create(['slug' => 'acme/api', 'is_active' => true, 'pr_review_enabled' => true]);

    // Even if a prior review exists, a push to the PR must not auto-trigger
    // another review — the author opts in via "Re-request review".
    $priorTask = YakTask::factory()->create([
        'mode' => TaskMode::Review,
        'repo' => $repo->slug,
        'external_id' => 'https://github.com/acme/api/pull/20',
        'pr_url' => 'https://github.com/acme/api/pull/20',
    ]);
    PrReview::factory()->create([
        'yak_task_id' => $priorTask->id,
        'pr_url' => 'https://github.com/acme/api/pull/20',
        'commit_sha_reviewed' => 'old-sha',
    ]);

    $payload = [
        'action' => 'synchronize',
        'pull_request' => [
            'html_url' => 'https://github.com/acme/api/pull/20',
            'draft' => false, 'user' => ['login' => 'm', 'id' => TEST_GITHUB_PERSON_ID],
            'head' => ['ref' => 'x', 'sha' => 'new-sha', 'repo' => ['full_name' => 'acme/api']], 'base' => ['ref' => 'main', 'sha' => 'b'],
            'number' => 20, 'title' => '', 'body' => '',
        ],
        'repository' => ['full_name' => 'acme/api'],
    ];
    $body = json_encode($payload);

    $this->postJson('/webhooks/github', $payload, [
        'X-GitHub-Event' => 'pull_request',
        'X-Hub-Signature-256' => signGhPayload($body),
    ])->assertOk();

    expect(YakTask::where('mode', TaskMode::Review)->count())->toBe(1); // only the pre-existing one
});

it('triggers an incremental review when yak is re-requested as reviewer', function () {
    Bus::fake()->except([ProcessWebhookJob::class, WithdrawApprovalsOnPushJob::class]);
    $repo = Repository::factory()->create(['slug' => 'acme/api', 'is_active' => true, 'pr_review_enabled' => true]);

    $priorTask = YakTask::factory()->create([
        'mode' => TaskMode::Review,
        'repo' => $repo->slug,
        'external_id' => 'https://github.com/acme/api/pull/22',
        'pr_url' => 'https://github.com/acme/api/pull/22',
    ]);
    PrReview::factory()->create([
        'yak_task_id' => $priorTask->id,
        'pr_url' => 'https://github.com/acme/api/pull/22',
        'commit_sha_reviewed' => 'old-sha',
    ]);

    $payload = [
        'action' => 'review_requested',
        'requested_reviewer' => ['login' => 'yak-bot[bot]'],
        'pull_request' => [
            'html_url' => 'https://github.com/acme/api/pull/22',
            'draft' => false, 'user' => ['login' => 'm', 'id' => TEST_GITHUB_PERSON_ID],
            'head' => ['ref' => 'x', 'sha' => 'new-sha', 'repo' => ['full_name' => 'acme/api']], 'base' => ['ref' => 'main', 'sha' => 'b'],
            'number' => 22, 'title' => '', 'body' => '',
        ],
        'repository' => ['full_name' => 'acme/api'],
    ];
    $body = json_encode($payload);

    $this->postJson('/webhooks/github', $payload, [
        'X-GitHub-Event' => 'pull_request',
        'X-Hub-Signature-256' => signGhPayload($body),
    ])->assertOk();

    $task = YakTask::where('mode', TaskMode::Review)->where('id', '!=', $priorTask->id)->first();
    $ctx = json_decode($task->context, true);
    expect($ctx['review_scope'])->toBe('incremental')
        ->and($ctx['incremental_base_sha'])->toBe('old-sha');
});

it('falls back to full when yak is re-requested with no prior review', function () {
    Bus::fake()->except([ProcessWebhookJob::class, WithdrawApprovalsOnPushJob::class]);
    Repository::factory()->create(['slug' => 'acme/api', 'is_active' => true, 'pr_review_enabled' => true]);

    $payload = [
        'action' => 'review_requested',
        'requested_reviewer' => ['login' => 'yak-bot[bot]'],
        'pull_request' => [
            'html_url' => 'https://github.com/acme/api/pull/23',
            'draft' => false, 'user' => ['login' => 'm', 'id' => TEST_GITHUB_PERSON_ID],
            'head' => ['ref' => 'x', 'sha' => 'new-sha', 'repo' => ['full_name' => 'acme/api']], 'base' => ['ref' => 'main', 'sha' => 'b'],
            'number' => 23, 'title' => '', 'body' => '',
        ],
        'repository' => ['full_name' => 'acme/api'],
    ];
    $body = json_encode($payload);

    $this->postJson('/webhooks/github', $payload, [
        'X-GitHub-Event' => 'pull_request',
        'X-Hub-Signature-256' => signGhPayload($body),
    ])->assertOk();

    $task = YakTask::where('mode', TaskMode::Review)->first();
    $ctx = json_decode($task->context, true);
    expect($ctx['review_scope'])->toBe('full')
        ->and($ctx['incremental_base_sha'])->toBeNull();
});

it('ignores review_requested when the requested reviewer is not yak', function () {
    Bus::fake()->except([ProcessWebhookJob::class, WithdrawApprovalsOnPushJob::class]);
    Repository::factory()->create(['slug' => 'acme/api', 'is_active' => true, 'pr_review_enabled' => true]);

    $payload = [
        'action' => 'review_requested',
        'requested_reviewer' => ['login' => 'some-human'],
        'pull_request' => [
            'html_url' => 'https://github.com/acme/api/pull/24',
            'draft' => false, 'user' => ['login' => 'm', 'id' => TEST_GITHUB_PERSON_ID],
            'head' => ['ref' => 'x', 'sha' => 'a', 'repo' => ['full_name' => 'acme/api']], 'base' => ['ref' => 'main', 'sha' => 'b'],
            'number' => 24, 'title' => '', 'body' => '',
        ],
        'repository' => ['full_name' => 'acme/api'],
    ];
    $body = json_encode($payload);

    $this->postJson('/webhooks/github', $payload, [
        'X-GitHub-Event' => 'pull_request',
        'X-Hub-Signature-256' => signGhPayload($body),
    ])->assertOk();

    expect(YakTask::count())->toBe(0);
});

it('dedups same PR + head SHA', function () {
    Bus::fake()->except([ProcessWebhookJob::class, WithdrawApprovalsOnPushJob::class]);

    $repo = Repository::factory()->create(['slug' => 'acme/api', 'is_active' => true, 'pr_review_enabled' => true]);

    YakTask::factory()->create([
        'mode' => TaskMode::Review,
        'repo' => $repo->slug,
        'external_id' => 'https://github.com/acme/api/pull/5',
        'pr_url' => 'https://github.com/acme/api/pull/5',
        'status' => 'pending',
        'context' => json_encode(['head_sha' => 'same-sha']),
    ]);

    $payload = [
        'action' => 'opened',
        'pull_request' => [
            'html_url' => 'https://github.com/acme/api/pull/5',
            'draft' => false, 'user' => ['login' => 'alex', 'id' => TEST_GITHUB_PERSON_ID],
            'head' => ['ref' => 'x', 'sha' => 'same-sha', 'repo' => ['full_name' => 'acme/api']],
            'base' => ['ref' => 'main', 'sha' => 'b'],
            'number' => 5, 'title' => '', 'body' => '',
        ],
        'repository' => ['full_name' => 'acme/api'],
    ];
    $body = json_encode($payload);

    $this->postJson('/webhooks/github', $payload, [
        'X-GitHub-Event' => 'pull_request',
        'X-Hub-Signature-256' => signGhPayload($body),
    ])->assertOk();

    expect(YakTask::where('mode', TaskMode::Review)->count())->toBe(1);
});

it('holds a review for a PR opened while the repository is being set up, then runs it once setup completes', function () {
    Bus::fake()->except([ProcessWebhookJob::class, WithdrawApprovalsOnPushJob::class]);

    $repository = Repository::factory()->pendingSetup()->create([
        'slug' => 'acme/api',
        'is_active' => true,
        'pr_review_enabled' => true,
        'git_url' => 'https://github.com/acme/api.git',
    ]);

    $payload = [
        'action' => 'opened',
        'pull_request' => [
            'html_url' => 'https://github.com/acme/api/pull/7',
            'number' => 7, 'title' => '', 'body' => '',
            'draft' => false, 'user' => ['login' => 'alex', 'id' => TEST_GITHUB_PERSON_ID],
            'head' => ['ref' => 'x', 'sha' => 'a', 'repo' => ['full_name' => 'acme/api']], 'base' => ['ref' => 'main', 'sha' => 'b'],
        ],
        'repository' => ['full_name' => 'acme/api'],
    ];

    $this->postJson('/webhooks/github', $payload, [
        'X-GitHub-Event' => 'pull_request',
        'X-Hub-Signature-256' => signGhPayload(json_encode($payload)),
    ])->assertOk();

    expect(YakTask::where('mode', TaskMode::Review)->sole()->status)->toBe(TaskStatus::Pending);
    Bus::assertNotDispatched(RunYakReviewJob::class);

    $repository->update(['setup_status' => 'ready', 'sandbox_snapshot' => 'yak-tpl-acme-api/ready']);
    app(EnqueuePrReview::class)->releaseHeld($repository);

    Bus::assertDispatched(RunYakReviewJob::class, 1);
});

it('reviews only the new commits at every approval level', function () {
    Bus::fake()->except([ProcessWebhookJob::class, WithdrawApprovalsOnPushJob::class]);
    $repo = Repository::factory()->create(['slug' => 'acme/api', 'is_active' => true, 'pr_review_enabled' => true]);
    $repo->setApproval(2, 'shadow', null);

    $task = app(EnqueuePrReview::class)($repo, [
        'html_url' => 'https://github.com/acme/api/pull/23', 'number' => 23,
        'head' => ['ref' => 'x', 'sha' => 'new-sha', 'repo' => ['full_name' => 'acme/api']], 'base' => ['ref' => 'main', 'sha' => 'b'],
        'user' => ['login' => 'm', 'id' => TEST_GITHUB_PERSON_ID],
    ], 'incremental', 'old-sha');

    $ctx = json_decode($task->context, true);
    expect($ctx['review_scope'])->toBe('incremental')->and($ctx['incremental_base_sha'])->toBe('old-sha')
        ->and($ctx['author'])->toBe('m')->and($ctx['base_ref'])->toBe('main');
});

it('stores a review task for a pull request with a very long multibyte description', function () {
    Bus::fake()->except([ProcessWebhookJob::class, WithdrawApprovalsOnPushJob::class]);
    $repo = Repository::factory()->create(['slug' => 'acme/api', 'is_active' => true, 'pr_review_enabled' => true]);
    $body = str_repeat('🚀 更新 ünïcödé ', 20000);

    $task = app(EnqueuePrReview::class)($repo, [
        'html_url' => 'https://github.com/acme/api/pull/42', 'number' => 42,
        'title' => 'chore(deps): bump the composer group',
        'body' => $body,
        'head' => ['ref' => 'x', 'sha' => 'sha', 'repo' => ['full_name' => 'acme/api']], 'base' => ['ref' => 'main', 'sha' => 'b'],
        'user' => ['login' => 'm', 'id' => TEST_GITHUB_PERSON_ID],
    ], 'full');

    expect(strlen($task->fresh()->context))->toBeGreaterThan(65535)
        ->and(json_decode($task->fresh()->context, true)['body'])->toBe($body);
});

/**
 * @param  array<string, mixed>  $overrides
 */
function postOpenedPullRequest(int $number, array $overrides = []): void
{
    $payload = [
        'action' => 'opened',
        'pull_request' => array_replace_recursive([
            'html_url' => "https://github.com/acme/api/pull/{$number}",
            'draft' => false,
            'user' => ['login' => 'alex', 'id' => TEST_GITHUB_PERSON_ID],
            'head' => ['ref' => 'x', 'sha' => 'head-' . $number, 'repo' => ['full_name' => 'acme/api']], 'base' => ['ref' => 'main', 'sha' => 'b'],
            'number' => $number, 'title' => '', 'body' => '',
        ], $overrides),
        'repository' => ['full_name' => 'acme/api'],
    ];

    test()->postJson('/webhooks/github', $payload, [
        'X-GitHub-Event' => 'pull_request',
        'X-Hub-Signature-256' => signGhPayload(json_encode($payload)),
    ])->assertOk();
}

it('records why a Yak-authored pull request was not reviewed when self review is off', function () {
    Bus::fake()->except([ProcessWebhookJob::class, WithdrawApprovalsOnPushJob::class]);
    config()->set('yak.pr_review.self_review_enabled', false);
    Repository::factory()->create(['slug' => 'acme/api', 'is_active' => true, 'pr_review_enabled' => true]);

    postOpenedPullRequest(3, ['user' => ['login' => 'yak-bot[bot]']]);

    $skip = PrReviewSkip::sole();
    expect($skip->pr_url)->toBe('https://github.com/acme/api/pull/3')
        ->and($skip->repo)->toBe('acme/api')
        ->and($skip->pr_number)->toBe(3)
        ->and($skip->head_sha)->toBe('head-3')
        ->and($skip->code)->toBe('yak_authored_self_review_off')
        ->and($skip->reason)->toBe('Yak-authored, checking its own is off')
        ->and(YakTask::count())->toBe(0);
});

it('records a skipped draft and clears the record once the pull request is reviewed', function () {
    Bus::fake()->except([ProcessWebhookJob::class, WithdrawApprovalsOnPushJob::class]);
    Repository::factory()->create(['slug' => 'acme/api', 'is_active' => true, 'pr_review_enabled' => true]);

    postOpenedPullRequest(8, ['draft' => true]);

    expect(PrReviewSkip::sole()->code)->toBe('draft');

    postOpenedPullRequest(8, ['draft' => false]);

    expect(PrReviewSkip::count())->toBe(0)
        ->and(YakTask::where('mode', TaskMode::Review)->count())->toBe(1);
});

it('keeps one skip record per pull request and records the latest reason', function () {
    Bus::fake()->except([ProcessWebhookJob::class, WithdrawApprovalsOnPushJob::class]);
    Repository::factory()->create(['slug' => 'acme/api', 'is_active' => true, 'pr_review_enabled' => true]);

    postOpenedPullRequest(8, ['draft' => true]);
    postOpenedPullRequest(8, ['head' => ['repo' => ['full_name' => 'someone/api']]]);

    expect(PrReviewSkip::sole()->code)->toBe('fork');
});
