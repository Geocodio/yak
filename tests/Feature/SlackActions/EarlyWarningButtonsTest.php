<?php

use App\Channels\Slack\CoOwnerBlocks;
use App\Jobs\ApplyEarlyWarningChoiceJob;
use App\Jobs\Webhooks\ProcessWebhookJob;
use App\Models\CoOwnerRequest;
use App\Models\Repository;
use App\Models\User;
use App\Models\YakTask;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

const SLACK_ACTIONS_WARNING_URL = 'https://hooks.slack.test/actions/T1/2/def';

beforeEach(function (): void {
    $this->secret = enableSlackForInteractive();
    configureFakeGitHubApp();
    $this->repository = Repository::factory()->create(['slug' => 'o-r', 'github_full_name' => 'o/r', 'default_branch' => 'main']);
    $this->requester = User::factory()->create(['name' => 'Rita Requester', 'slack_user_id' => 'URITA']);
    $this->coOwner = User::factory()->withGitHub(11, 'picked')->create(['name' => 'Casey Owner', 'slack_user_id' => 'UCASEY']);
    $this->task = YakTask::factory()->running()->create([
        'repo' => 'o-r',
        'source' => 'slack',
        'started_by_user_id' => $this->requester->id,
        'early_warning' => ['areas' => [['name' => 'Billing', 'risk' => 'critical']], 'state' => 'shown', 'slackChannel' => 'C1', 'slackTs' => '1.2', 'taggedAt' => null],
    ]);
    $this->github = ['role' => 'write', 'permission' => 200];
    Http::fake(gitHubTokenFake() + [
        SLACK_ACTIONS_WARNING_URL => Http::response('ok'),
        'api.github.com/user/*' => Http::response(['login' => 'picked']),
        'api.github.com/repos/o/r/collaborators/*/permission' => fn () => Http::response(['role_name' => test()->github['role']], test()->github['permission']),
        'slack.com/api/chat.update' => Http::response(['ok' => true]),
        'slack.com/api/users.info*' => Http::response(['ok' => true, 'user' => ['real_name' => 'Stranger Danger', 'profile' => []]]),
    ]);
});

/** Picks a co-owner when somebody is selected, else presses the decline button. */
function slackActionsWarningClick(string $slackUserId, ?string $selected = null): void
{
    $taskId = test()->task->id;
    $body = 'payload=' . urlencode((string) json_encode([
        'type' => 'block_actions',
        'user' => ['id' => $slackUserId],
        'response_url' => SLACK_ACTIONS_WARNING_URL,
        'channel' => ['id' => 'C1'],
        'container' => ['message_ts' => '1.2'],
        'actions' => [$selected === null
            ? ['action_id' => CoOwnerBlocks::DECLINE_ACTION_PREFIX . $taskId, 'value' => (string) $taskId]
            : ['action_id' => CoOwnerBlocks::TAG_ACTION_PREFIX . $taskId, 'type' => 'users_select', 'selected_user' => $selected]],
    ]));

    test()->call('POST', '/webhooks/slack/interactive', content: $body, server: signSlackInteractivePayload($body, test()->secret))
        ->assertOk()->assertExactJson(['ok' => true]);
}

it('queues a pick and a decline with the message they came from', function (): void {
    Queue::fake()->except(ProcessWebhookJob::class);

    slackActionsWarningClick('URITA', 'UCASEY');
    slackActionsWarningClick('URITA');

    Queue::assertPushed(ApplyEarlyWarningChoiceJob::class, fn (ApplyEarlyWarningChoiceJob $job): bool => $job->taskId === $this->task->id
        && $job->slackUserId === 'URITA'
        && $job->action === CoOwnerBlocks::TAG_ACTION_PREFIX
        && $job->selectedSlackUserId === 'UCASEY'
        && $job->responseUrl === SLACK_ACTIONS_WARNING_URL
        && $job->channel === 'C1'
        && $job->messageTs === '1.2');
    Queue::assertPushed(ApplyEarlyWarningChoiceJob::class, fn (ApplyEarlyWarningChoiceJob $job): bool => $job->action === CoOwnerBlocks::DECLINE_ACTION_PREFIX && $job->selectedSlackUserId === null);
});

it('stores a pick, updates the message in place and lets a second pick replace it', function (): void {
    $other = User::factory()->withGitHub(12, 'other')->create(['slack_user_id' => 'UOLIVE']);

    slackActionsWarningClick('URITA', 'UCASEY');

    expect($this->task->fresh()->tagged_co_owner_user_id)->toBe($this->coOwner->id)
        ->and($this->task->fresh()->early_warning['state'])->toBe('tagged');
    Http::assertSent(fn (Request $sent): bool => str_contains($sent->url(), 'chat.update') && $sent['channel'] === 'C1' && $sent['ts'] === '1.2'
        && str_contains((string) json_encode($sent['blocks']), '@Casey Owner will be asked if the change is held.')
        && ! str_contains((string) json_encode($sent['blocks']), 'users_select'));

    slackActionsWarningClick('URITA', 'UOLIVE');

    expect($this->task->fresh()->tagged_co_owner_user_id)->toBe($other->id);
});

it('records a decline and updates the message', function (): void {
    slackActionsWarningClick('URITA');

    expect($this->task->fresh()->early_warning['state'])->toBe('declined');
    Http::assertSent(fn (Request $sent): bool => str_contains($sent->url(), 'chat.update')
        && str_contains((string) json_encode($sent['blocks']), 'ask a co-owner if the change is held')
        && ! str_contains((string) json_encode($sent['blocks']), 'users_select'));
});

it('refuses a choice, tells only the clicker and saves nothing', function (string $clicker, ?string $selected, string $expected, ?Closure $arrange = null): void {
    User::factory()->create(['name' => 'Nosy Parker', 'slack_user_id' => 'UNOSY']);
    User::factory()->create(['name' => 'Lena Unlinked', 'slack_user_id' => 'ULENA']);
    $arrange?->call($this);

    slackActionsWarningClick($clicker, $selected);

    Http::assertSent(fn (Request $sent): bool => $sent->url() === SLACK_ACTIONS_WARNING_URL && $sent['response_type'] === 'ephemeral' && $sent['text'] === $expected);
    Http::assertNotSent(fn (Request $sent): bool => str_contains($sent->url(), 'chat.update'));
    expect($this->task->fresh()->tagged_co_owner_user_id)->toBeNull()
        ->and($this->task->fresh()->early_warning['state'])->toBe('shown');

    if ($clicker !== 'URITA') {
        // Somebody who may not choose learns nothing about the person they picked.
        Http::assertNotSent(fn (Request $sent): bool => str_contains($sent->url(), 'users.info') && $sent['user'] === 'USTRANGER');
    }
})->with([
    'a pick by somebody else' => ['UNOSY', 'USTRANGER', 'Only Rita can pick the co-owner for this request.'],
    'a decline by somebody else' => ['UNOSY', null, 'Only Rita can pick the co-owner for this request.'],
    'a pick who is not a Yak user' => ['URITA', 'USTRANGER', 'Stranger Danger has not linked GitHub in Yak, so Yak cannot check their access. Pick someone else, or ask them to connect GitHub on their profile.'],
    'a pick without GitHub' => ['URITA', 'ULENA', 'Lena Unlinked has not linked GitHub in Yak, so Yak cannot check their access. Pick someone else, or ask them to connect GitHub on their profile.'],
    'a pick without write access' => ['URITA', 'UCASEY', 'Casey Owner has no write access to o/r. Only people with write access can co-own a change.', function (): void {
        $this->github['role'] = 'read';
    }],
    'a failed access check' => ['URITA', 'UCASEY', "Yak could not check Casey Owner's access on GitHub. Try again in a minute.", function (): void {
        $this->github['permission'] = 500;
    }],
    'a task that is held already' => ['URITA', 'UCASEY', 'This request already moved on, so the pick was not saved.', function (): void {
        $this->task->update(['status' => 'awaiting_co_owner']);
    }],
    'a finished task' => ['URITA', 'UCASEY', 'This request already moved on, so the pick was not saved.', function (): void {
        $this->task->update(['status' => 'success']);
    }],
    'a decline after the co-owner request exists' => ['URITA', null, 'This request already moved on, so the pick was not saved.', function (): void {
        CoOwnerRequest::factory()->create(['task_id' => $this->task->id, 'repository_id' => $this->repository->id]);
    }],
]);
