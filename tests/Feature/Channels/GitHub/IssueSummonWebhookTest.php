<?php

use App\Jobs\HandleIssueSummonJob;
use App\Jobs\HandlePullRequestSummonJob;
use App\Jobs\Webhooks\ProcessWebhookJob;
use App\Models\Repository;
use App\Services\Automations\AutomationEvents;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

require_once __DIR__ . '/../../../Support/CommentWebhookHelpers.php';

beforeEach(function (): void {
    useCommentWebhooks();
    Repository::factory()->create(['slug' => 'acme/web', 'github_full_name' => 'acme/web']);
    Queue::fake();
});

/** @param  array<string, mixed>  $overrides */
function postIssueSummonEvent(string $event, string $action, array $overrides = []): TestResponse
{
    $jane = commentAuthor('jane');

    return postCommentDelivery($event, array_replace_recursive([
        'action' => $action,
        'issue' => ['number' => 12, 'title' => 'CSV export stops', 'body' => 'It ends in the middle.', 'html_url' => 'https://github.com/acme/web/issues/12', 'user' => $jane],
        ...($event === 'issue_comment' ? ['comment' => ['id' => 42, 'body' => '/yak please fix this', 'html_url' => 'https://github.com/acme/web/issues/12#issuecomment-42', 'user' => $jane]] : []),
        'repository' => ['id' => 501, 'full_name' => 'acme/web'],
    ], $overrides));
}

it('sends a /yak comment on an issue to the issue job and leaves GitHub to the job', function () {
    // Nobody knows this person yet: the job asks GitHub about them, not the request.
    postIssueSummonEvent('issue_comment', 'created')->assertOk()->assertJsonPath('summon', true);

    Queue::assertPushed(HandleIssueSummonJob::class, fn (HandleIssueSummonJob $job): bool => $job->instructions === 'please fix this'
        && $job->commentId === 42
        && $job->repoFullName === 'acme/web'
        && $job->githubRepoId === 501
        && $job->issue === ['number' => 12, 'title' => 'CSV export stops', 'body' => 'It ends in the middle.', 'url' => 'https://github.com/acme/web/issues/12']
        && $job->person === ['id' => TEST_GITHUB_PERSON_ID, 'login' => 'jane']
        && $job->summonUrl === 'https://github.com/acme/web/issues/12#issuecomment-42');
    Queue::assertNotPushed(HandlePullRequestSummonJob::class);
    Http::assertNothingSent();
});

it('sends a new issue that starts with /yak to the issue job', function () {
    postIssueSummonEvent('issues', 'opened', ['issue' => ['body' => '/yak add a hint to the login form']])->assertOk();

    Queue::assertPushed(HandleIssueSummonJob::class, fn (HandleIssueSummonJob $job): bool => $job->instructions === 'add a hint to the login form'
        && $job->commentId === null
        && $job->summonUrl === 'https://github.com/acme/web/issues/12');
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
    'a bot' => ['issue_comment', 'created', ['comment' => ['user' => ['login' => 'helper[bot]', 'type' => 'Bot']]]],
]);

it('does not start an automation on a new issue that asks Yak itself', function (string $body, int $times) {
    linkGitHubPerson();
    $this->mock(AutomationEvents::class)->shouldReceive('record')->times($times);

    postIssueSummonEvent('issues', 'opened', ['issue' => ['body' => $body]])->assertOk();
})->with([
    'for Yak' => ['/yak fix this', 0],
    'for people' => ['It ends in the middle.', 1],
]);

it('still starts an automation when the person may not start Yak, once GitHub said so in a job', function () {
    $this->mock(AutomationEvents::class)->shouldReceive('record')->once();
    Http::fake(['api.github.com/repos/acme/web/collaborators/stranger/permission' => Http::response([], 404)]);

    postIssueSummonEvent('issues', 'opened', ['issue' => ['body' => '/yak fix this', 'user' => ['login' => 'stranger', 'id' => 5]]])->assertOk();

    Http::assertNothingSent();
    Queue::pushed(ProcessWebhookJob::class, fn (ProcessWebhookJob $job): bool => $job->method === 'runAutomationEvent')->sole()->handle();
});
