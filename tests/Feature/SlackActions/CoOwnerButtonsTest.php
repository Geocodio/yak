<?php

use App\Channels\Slack\CoOwnerBlocks;
use App\Enums\CoOwnerRequestStatus;
use App\Enums\TaskStatus;
use App\Jobs\ApplyCoOwnerDecisionJob;
use App\Jobs\SendCoOwnerMessagesJob;
use App\Jobs\SendNotificationJob;
use App\Jobs\Webhooks\ProcessWebhookJob;
use App\Models\CoOwnerRequest;
use App\Models\Repository;
use App\Models\User;
use App\Models\YakTask;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

const SLACK_ACTIONS_CLICK_URL = 'https://hooks.slack.test/actions/T1/1/abc';

beforeEach(function (): void {
    $this->secret = enableSlackForInteractive();
    configureFakeGitHubApp();
    config()->set('yak.pr_title_writer.enabled', false);
    $this->repository = Repository::factory()->create(['slug' => 'o-r', 'github_full_name' => 'o/r', 'default_branch' => 'main']);
    $this->requester = User::factory()->create(['name' => 'Rita Requester', 'slack_user_id' => 'URITA']);
    $this->approver = User::factory()->withGitHub()->create(['name' => 'Alex Morgan', 'slack_user_id' => 'UAPPROVER']);
    $this->task = YakTask::factory()->awaitingCoOwner()->create([
        'repo' => 'o-r', 'branch_name' => 'yak/x', 'source' => 'slack', 'description' => 'Fix auth', 'started_by_user_id' => $this->requester->id,
    ]);
    $this->request = CoOwnerRequest::factory()->create(['task_id' => $this->task->id, 'repository_id' => $this->repository->id]);
    $this->github = ['role' => 'write', 'permission' => 200, 'pull' => 201];
    Http::fake(gitHubTokenFake() + [
        SLACK_ACTIONS_CLICK_URL => Http::response('ok'),
        'slack.com/api/users.info*' => Http::response(['ok' => false, 'error' => 'users_not_found']),
        'slack.com/api/*' => Http::response(['ok' => true, 'ts' => '1.2', 'channel' => 'C1']),
        'api.github.com/user/*' => Http::response(['login' => 'amorgan']),
        'api.github.com/repos/o/r/collaborators/*/permission' => fn () => Http::response(['role_name' => test()->github['role']], test()->github['permission']),
        'api.github.com/repos/o/r/pulls?*' => Http::response([]),
        'api.github.com/repos/o/r/pulls' => fn () => test()->github['pull'] === 201
            ? Http::response(['number' => 7, 'html_url' => 'https://github.com/o/r/pull/7'], 201)
            : Http::response(['message' => 'Validation Failed'], test()->github['pull']),
        'api.github.com/repos/o/r/issues/*/labels' => Http::response([]),
        'api.github.com/repos/o/r/pulls/*/requested_reviewers' => Http::response([]),
        'api.github.com/repos/o/r/git/refs/*' => Http::response([], 204),
        // The follow-up calls of an opened PR answer as GitHub does for a bad token.
        'api.github.com/*' => Http::response(['message' => 'Bad credentials'], 401),
    ]);
});

function slackActionsDecide(string $actionId, string $slackUserId): void
{
    $body = 'payload=' . urlencode((string) json_encode([
        'type' => 'block_actions',
        'user' => ['id' => $slackUserId],
        'response_url' => SLACK_ACTIONS_CLICK_URL,
        'actions' => [['action_id' => $actionId, 'value' => (string) test()->request->id]],
    ]));

    test()->call('POST', '/webhooks/slack/interactive', content: $body, server: signSlackInteractivePayload($body, test()->secret))
        ->assertOk()->assertExactJson(['ok' => true]);
}

/**
 * The messages that only the person who clicked can see.
 *
 * @return list<string>
 */
function slackActionsTold(): array
{
    return Http::recorded(fn (Request $sent): bool => $sent->url() === SLACK_ACTIONS_CLICK_URL && $sent['response_type'] === 'ephemeral')
        ->map(fn (array $pair): string => $pair[0]['text'])->values()->all();
}

it('queues the decision and answers at once, and queues nothing for a link button', function (): void {
    Queue::fake()->except(ProcessWebhookJob::class);

    slackActionsDecide('yak_link_open_task', 'UAPPROVER');
    Queue::assertNothingPushed();

    slackActionsDecide(CoOwnerBlocks::APPROVE_ACTION_ID, 'UAPPROVER');

    Queue::assertPushed(ApplyCoOwnerDecisionJob::class, fn (ApplyCoOwnerDecisionJob $job): bool => $job->requestId === $this->request->id
        && $job->slackUserId === 'UAPPROVER'
        && $job->action === CoOwnerBlocks::APPROVE_ACTION_ID
        && $job->responseUrl === SLACK_ACTIONS_CLICK_URL);
    expect($this->request->fresh()->status)->toBe(CoOwnerRequestStatus::Pending);
});

it('approves from Slack once, and tells a second click that it was resolved', function (): void {
    Bus::fake([SendCoOwnerMessagesJob::class, SendNotificationJob::class])->except(ProcessWebhookJob::class);

    slackActionsDecide(CoOwnerBlocks::APPROVE_ACTION_ID, 'UAPPROVER');

    expect($this->request->fresh()->status)->toBe(CoOwnerRequestStatus::Approved)
        ->and($this->task->fresh()->pr_url)->toBe('https://github.com/o/r/pull/7')
        ->and(slackActionsTold())->toBe([]);
    Bus::assertDispatched(SendCoOwnerMessagesJob::class, fn (SendCoOwnerMessagesJob $job): bool => $job->event === 'resolved');

    slackActionsDecide(CoOwnerBlocks::REJECT_ACTION_ID, 'UAPPROVER');

    expect(slackActionsTold())->toBe(['Only visible to you: this request was already resolved, no changes were made.'])
        ->and($this->request->fresh()->status)->toBe(CoOwnerRequestStatus::Approved);
});

it('rejects from Slack', function (): void {
    Bus::fake([SendCoOwnerMessagesJob::class, SendNotificationJob::class])->except(ProcessWebhookJob::class);

    slackActionsDecide(CoOwnerBlocks::REJECT_ACTION_ID, 'UAPPROVER');

    expect($this->request->fresh()->status)->toBe(CoOwnerRequestStatus::Rejected)
        ->and($this->task->fresh()->status)->toBe(TaskStatus::Cancelled);
});

it('asks somebody without a linked GitHub account to connect it, and changes nothing', function (string $slackUserId): void {
    User::factory()->create(['slack_user_id' => 'UNOLINK']);

    slackActionsDecide(CoOwnerBlocks::APPROVE_ACTION_ID, $slackUserId);

    expect(slackActionsTold())->toBe(['Connect GitHub to approve. Yak checks you have write access to o/r.'])
        ->and($this->request->fresh()->status)->toBe(CoOwnerRequestStatus::Pending);
    Http::assertSent(function (Request $sent): bool {
        $button = $sent['blocks'][1]['elements'][0] ?? null;

        return $button !== null && $button['text']['text'] === 'Connect GitHub' && str_starts_with($button['action_id'], 'yak_link_')
            && str_contains($button['url'], 'return=' . urlencode('/threads/' . $this->task->thread()->first()->public_id));
    });
})->with(['a Yak user' => 'UNOLINK', 'an unknown Slack user' => 'UGHOST']);

it('says why an approval did not go through, and changes nothing', function (array $github, string $expected): void {
    Bus::fake([SendCoOwnerMessagesJob::class, SendNotificationJob::class])->except(ProcessWebhookJob::class);
    $this->github = [...$this->github, ...$github];

    slackActionsDecide(CoOwnerBlocks::APPROVE_ACTION_ID, 'UAPPROVER');

    expect(slackActionsTold())->toHaveCount(1)
        ->and(slackActionsTold()[0])->toStartWith(str_replace('LOGIN', $this->approver->github_login, $expected))
        ->and($this->request->fresh()->status)->toBe(CoOwnerRequestStatus::Pending);
})->with([
    'no write access' => [['role' => 'read'], 'Your GitHub account LOGIN has no write access to o/r. Only people with write access can approve or reject.'],
    'the access check fails' => [['permission' => 500], 'Yak could not check your access on GitHub.'],
    'GitHub refuses the PR' => [['pull' => 422], 'Approval did not go through. GitHub answered 422 "Validation Failed" when Yak tried to open the PR from yak/x. Nothing changed. If you no longer have write access to o/r, ask a repository admin. Otherwise press Approve again.'],
]);

it('lets only the requester withdraw', function (): void {
    Bus::fake([SendCoOwnerMessagesJob::class, SendNotificationJob::class])->except(ProcessWebhookJob::class);

    slackActionsDecide(CoOwnerBlocks::WITHDRAW_ACTION_ID, 'UAPPROVER');

    expect(slackActionsTold())->toBe(['Only Rita, who asked for this change, can withdraw it.'])
        ->and($this->request->fresh()->status)->toBe(CoOwnerRequestStatus::Pending);

    slackActionsDecide(CoOwnerBlocks::WITHDRAW_ACTION_ID, 'URITA');

    expect($this->request->fresh()->status)->toBe(CoOwnerRequestStatus::Withdrawn)
        ->and($this->task->fresh()->status)->toBe(TaskStatus::Cancelled);
});

it('lets a requester without a Yak account withdraw by their Slack identity, and nobody else', function (): void {
    Bus::fake([SendCoOwnerMessagesJob::class, SendNotificationJob::class])->except(ProcessWebhookJob::class);
    $this->task->update(['started_by_user_id' => null, 'slack_user_id' => 'UGHOSTREQ']);

    slackActionsDecide(CoOwnerBlocks::WITHDRAW_ACTION_ID, 'UAPPROVER');

    expect(slackActionsTold())->toBe(['Only the person who asked for this change can withdraw it.'])
        ->and($this->request->fresh()->status)->toBe(CoOwnerRequestStatus::Pending);

    slackActionsDecide(CoOwnerBlocks::WITHDRAW_ACTION_ID, 'UGHOSTREQ');

    expect($this->request->fresh()->status)->toBe(CoOwnerRequestStatus::Withdrawn)
        ->and($this->request->fresh()->decided_by_user_id)->toBeNull()
        ->and($this->task->fresh()->status)->toBe(TaskStatus::Cancelled);
});
