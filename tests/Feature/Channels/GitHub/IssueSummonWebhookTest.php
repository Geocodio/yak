<?php

use App\Jobs\HandleIssueSummonJob;
use App\Jobs\HandlePullRequestSummonJob;
use App\Jobs\Webhooks\ProcessWebhookJob;
use App\Models\GitHubInstallationToken;
use App\Models\Repository;
use App\Providers\ChannelServiceProvider;
use App\Services\Automations\AutomationEvents;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    linkGitHubPerson();
    config()->set('yak.channels.github', ['app_id' => '123', 'private_key' => 'key', 'webhook_secret' => 'secret', 'app_bot_login' => 'yak-bot[bot]', 'installation_id' => 99]);
    config()->set('yak.followup.github_prefixes', '/yak,@yak-bot[bot],yak:');
    GitHubInstallationToken::create(['installation_id' => 99, 'token' => 'test-token', 'expires_at' => now()->addHour()]);
    Repository::factory()->create(['slug' => 'acme/web', 'github_full_name' => 'acme/web', 'is_active' => true]);
    (new ChannelServiceProvider(app()))->boot();
    Queue::fake();
    Http::fake(['api.github.com/*' => Http::response([], 404)]);
});

/**
 * @param  array<string, mixed>  $overrides
 */
function postIssueSummonEvent(string $event, string $action, array $overrides = []): TestResponse
{
    $payload = array_replace_recursive([
        'action' => $action,
        'issue' => [
            'id' => 7001, 'number' => 12, 'title' => 'CSV export stops', 'body' => 'It ends in the middle.',
            'html_url' => 'https://github.com/acme/web/issues/12', 'user' => ['login' => 'jane', 'id' => TEST_GITHUB_PERSON_ID],
        ],
        ...($event === 'issue_comment' ? ['comment' => ['id' => 42, 'body' => '/yak please fix this', 'html_url' => 'https://github.com/acme/web/issues/12#issuecomment-42', 'user' => ['login' => 'jane', 'id' => TEST_GITHUB_PERSON_ID]]] : []),
        'repository' => ['id' => 501, 'full_name' => 'acme/web'],
        'installation' => ['id' => 99],
    ], $overrides);

    return test()->postJson('/webhooks/github', $payload, [
        'X-GitHub-Event' => $event,
        'X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', (string) json_encode($payload), 'secret'),
    ]);
}

it('sends a /yak comment on an issue to the issue job', function () {
    postIssueSummonEvent('issue_comment', 'created')->assertOk()->assertJsonPath('summon', true);

    Queue::assertPushed(HandleIssueSummonJob::class, fn (HandleIssueSummonJob $job): bool => $job->instructions === 'please fix this'
        && $job->commentId === 42
        && $job->githubRepoId === 501
        && $job->issue === ['number' => 12, 'title' => 'CSV export stops', 'body' => 'It ends in the middle.', 'url' => 'https://github.com/acme/web/issues/12']
        && $job->person === ['id' => TEST_GITHUB_PERSON_ID, 'login' => 'jane']
        && $job->summonUrl === 'https://github.com/acme/web/issues/12#issuecomment-42');
    Queue::assertNotPushed(HandlePullRequestSummonJob::class);
});

it('sends a new issue that starts with /yak to the issue job', function () {
    postIssueSummonEvent('issues', 'opened', ['issue' => ['body' => '/yak add a hint to the login form']])->assertOk();

    Queue::assertPushed(HandleIssueSummonJob::class, fn (HandleIssueSummonJob $job): bool => $job->instructions === 'add a hint to the login form' && $job->commentId === null);
});

it('leaves everything else on an issue alone', function (string $event, string $action, array $overrides) {
    postIssueSummonEvent($event, $action, $overrides)->assertOk();

    Queue::assertNotPushed(HandleIssueSummonJob::class);
})->with([
    'a comment without the prefix' => ['issue_comment', 'created', ['comment' => ['body' => 'I see this too']]],
    'the prefix alone' => ['issue_comment', 'created', ['comment' => ['body' => '/yak']]],
    'an edited comment' => ['issue_comment', 'edited', []],
    'an edited issue' => ['issues', 'edited', ['issue' => ['body' => '/yak fix this']]],
    'an issue without the prefix' => ['issues', 'opened', []],
    'a bot' => ['issue_comment', 'created', ['comment' => ['user' => ['login' => 'helper[bot]', 'id' => 5, 'type' => 'Bot']]]],
]);

it('does not start an automation on a new issue that asks Yak itself', function (string $body, int $times) {
    $events = $this->mock(AutomationEvents::class);
    $events->shouldReceive('record')->times($times);

    postIssueSummonEvent('issues', 'opened', ['issue' => ['body' => $body]])->assertOk();
})->with([
    'for Yak' => ['/yak fix this', 0],
    'for people' => ['It ends in the middle.', 1],
]);

it('asks GitHub nothing in the request, and lets the job decide about a person nobody knows', function () {
    postIssueSummonEvent('issue_comment', 'created', ['comment' => ['user' => ['login' => 'stranger', 'id' => 5]]])->assertOk()->assertJsonPath('summon', true);

    Http::assertNothingSent();
    Queue::assertPushed(HandleIssueSummonJob::class, 1);
});

it('still starts an automation when the person may not start Yak, once GitHub said so in a job', function () {
    $events = $this->mock(AutomationEvents::class);
    $events->shouldReceive('record')->once();

    postIssueSummonEvent('issues', 'opened', ['issue' => ['body' => '/yak fix this', 'user' => ['login' => 'stranger', 'id' => 5]]])->assertOk();

    Http::assertNothingSent();
    Queue::pushed(ProcessWebhookJob::class, fn (ProcessWebhookJob $job): bool => $job->method === 'runAutomationEvent')->sole()->handle();
});
