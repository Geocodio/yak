<?php

use App\Channels\GitHub\NotificationDriver;
use App\DataTransferObjects\ClarificationQuestion;
use App\DataTransferObjects\TaskStop;
use App\Enums\GitHubVisibility;
use App\Enums\NotificationType;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Jobs\SendNotificationJob;
use App\Models\GitHubInstallationToken;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadLinearIssue;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use App\Services\ClarificationMessage;
use App\Services\Linear\LinearIssueSync;
use App\Services\Linear\ThreadLinearIssues;
use App\Services\PullRequestDescription\DescriptionSections;
use App\Services\PullRequestFinisher;
use App\Services\Tasks\StopMessage;
use App\Support\ChannelCard;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

const ISSUE_ANSWER_URL = 'https://github.com/acme/web/issues/12';

beforeEach(function () {
    config()->set('yak.channels.github.installation_id', 99);
    GitHubInstallationToken::create(['installation_id' => 99, 'token' => 't', 'expires_at' => now()->addHour()]);
    $this->repository = Repository::factory()->create(['slug' => 'acme/web', 'github_full_name' => 'acme/web', 'github_visibility' => GitHubVisibility::Private]);
});

/** GitHub takes every comment on an issue or a pull request. */
function fakeIssueComments(): void
{
    Http::fake(['api.github.com/repos/*/comments' => Http::response(['id' => 1], 201)]);
}

/**
 * @param  array<string, mixed>  $attributes
 */
function issueAnswerTask(array $attributes = []): YakTask
{
    return YakTask::factory()->create([
        'source' => 'github', 'repo' => 'acme/web', 'mode' => TaskMode::Fix, 'status' => TaskStatus::Success,
        'external_id' => 'acme/web#12', 'external_url' => ISSUE_ANSWER_URL,
        'channel_card' => ChannelCard::gitHubIssue(12, 'CSV export stops', ISSUE_ANSWER_URL),
        ...$attributes,
    ]);
}

/** @return list<array{int, string}> the number and the text of every comment Yak posted */
function issueAnswerComments(): array
{
    return Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/comments'))
        ->map(fn (array $pair): array => [(int) basename(dirname($pair[0]->url())), $pair[0]['body']])->values()->all();
}

const ISSUE_ANSWER_PULL_REQUEST = ['pr_url' => 'https://github.com/acme/web/pull/30', 'pr_number' => 30];

it('posts what changed and the pull request on the issue', function () {
    fakeIssueComments();
    $task = issueAnswerTask([...ISSUE_ANSWER_PULL_REQUEST, 'result_summary' => "## Summary\n\nThe export works again. It leaves archived rows out.\n\n```\nexport()\n```\n\n## Merge danger\n\n**Door:** two-way.\n\n## Verified\n\n- **After:** green"]);

    app(NotificationDriver::class)->send($task, NotificationType::Result, 'PR created: https://github.com/acme/web/pull/30 ✅');

    [[$number, $body]] = issueAnswerComments();
    expect($number)->toBe(12)
        ->and($body)->toStartWith("The export works again. It leaves archived rows out.\n\nPull request: #30. Merging it closes this issue.\n\nComment `/yak` here to ask for a change.\n\n[Open in Yak](")
        ->not->toContain('Merge danger');
});

it('posts the whole answer to a question', function () {
    fakeIssueComments();
    app(NotificationDriver::class)->send(issueAnswerTask(['mode' => TaskMode::Research, 'result_summary' => "The API rounds each line.\n\nThe website rounds the sum."]), NotificationType::Result, 'Short version 🐃');

    expect(issueAnswerComments()[0][1])->toStartWith("The API rounds each line.\n\nThe website rounds the sum.\n\n[Open in Yak](");
});

it('keeps the link to a research report under the answer, but not on a public issue', function (GitHubVisibility $visibility, bool $hasLink) {
    fakeIssueComments();
    $this->repository->update(['github_visibility' => $visibility]);

    app(NotificationDriver::class)->send(issueAnswerTask(['mode' => TaskMode::Research, 'result_summary' => 'The API rounds each line.']), NotificationType::Result, "Short 🐃\n\n📑 **[View research report](https://yak.example.com/report)**");

    expect(str_contains(issueAnswerComments()[0][1], "The API rounds each line.\n\n📑 **[View research report](https://yak.example.com/report)**"))->toBe($hasLink)
        ->and(str_contains(issueAnswerComments()[0][1], '📑'))->toBe($hasLink);
})->with(['private' => [GitHubVisibility::Private, true], 'public' => [GitHubVisibility::Public, false]]);

it('posts a question and a stop reason on the issue', function (NotificationType $type, TaskStatus $status) {
    fakeIssueComments();
    app(NotificationDriver::class)->send(issueAnswerTask(['status' => $status]), $type, 'What Yak says');

    expect(issueAnswerComments()[0][0])->toBe(12)->and(issueAnswerComments()[0][1])->toStartWith('What Yak says');
})->with([
    'a question' => [NotificationType::Clarification, TaskStatus::AwaitingClarification],
    'a stop' => [NotificationType::Error, TaskStatus::Failed],
]);

it('tries again when GitHub is down, and reports a refusal', function (int $status, bool $isTriedAgain) {
    Exceptions::fake();
    Http::fake(['api.github.com/repos/acme/web/issues/12/comments' => Http::response([], $status)]);
    $send = fn () => app(NotificationDriver::class)->send(issueAnswerTask(['result_summary' => 'Done.']), NotificationType::Result, 'x');

    if ($isTriedAgain) {
        expect($send)->toThrow(RequestException::class);
    } else {
        $send();
        Exceptions::assertReported(RequestException::class);
    }
})->with(['down' => [502, true], 'a locked issue' => [403, false]]);

it('tells a linked Linear ticket once, on whichever try reaches it', function (int $firstTry) {
    config()->set('yak.channels.github', ['app_id' => '1', 'private_key' => 'key', 'webhook_secret' => 'secret', 'installation_id' => 99, ...array_filter((array) config('yak.channels.github'))]);
    $task = issueAnswerTask(['result_summary' => 'Done.']);
    $this->mock(ThreadLinearIssues::class)->shouldReceive('forTask')->andReturn(new Collection([new ThreadLinearIssue]));
    $this->mock(LinearIssueSync::class)->shouldReceive('notify')->once();
    Http::fake(['api.github.com/repos/acme/web/issues/12/comments' => Http::sequence()->push([], 502)->push(['id' => 1], 201)]);
    $job = (new SendNotificationJob($task, NotificationType::Result, 'x', personalize: false))->withFakeQueueInteractions();
    $job->job->attempts = $firstTry;
    $send = fn () => app()->call([$job, 'handle']);

    expect($send)->toThrow(RequestException::class);
    $job->job->attempts++;
    $send();

    expect(issueAnswerComments())->toHaveCount(2);
})->with(['the first' => 1, 'a later one, after the first died early' => 2]);

it('names the pull request that a follow-up on held work opened', function () {
    fakeIssueComments();
    $held = issueAnswerTask();
    $followUp = issueAnswerTask([...ISSUE_ANSWER_PULL_REQUEST, 'parent_task_id' => $held->id, 'external_id' => 'acme/web#12-followup-9', 'result_summary' => 'Null works too.']);

    app(NotificationDriver::class)->send($followUp, NotificationType::Result, 'PR created');

    expect(issueAnswerComments()[0][1])->toContain('Pull request: #30.');
});

it('says on the issue what a follow-up from the issue pushed', function (bool $pushedNothing, ?string $summary, string $expected) {
    fakeIssueComments();
    $root = issueAnswerTask(ISSUE_ANSWER_PULL_REQUEST);
    $followUp = issueAnswerTask([...ISSUE_ANSWER_PULL_REQUEST, 'parent_task_id' => $root->id, 'external_id' => 'acme/web#12-followup-9', 'result_summary' => $summary, 'pushed_nothing' => $pushedNothing]);

    app(NotificationDriver::class)->send($followUp, NotificationType::Result, 'PR created');

    expect(issueAnswerComments()[0])->toMatchArray([0 => 12])->and(issueAnswerComments()[0][1])->toStartWith($expected);
})->with([
    'a push' => [false, 'Empty files work too.', "Empty files work too.\n\nI pushed this to #30.\n\nComment"],
    'an answer' => [true, 'Empty files work too.', "Empty files work too.\n\nComment"],
    'nothing to say' => [true, null, "Nothing needed to change.\n\nComment"],
]);

it('keeps progress away from the issue', function (NotificationType $type) {
    fakeIssueComments();
    app(NotificationDriver::class)->send(issueAnswerTask(ISSUE_ANSWER_PULL_REQUEST), $type, 'Working on it');

    expect(issueAnswerComments())->toBe([]);
})->with([NotificationType::Acknowledgment, NotificationType::Progress, NotificationType::Retry]);

it('writes on the pull request about what the issue did not ask for', function (?array $card, NotificationType $type) {
    fakeIssueComments();
    $task = issueAnswerTask([...ISSUE_ANSWER_PULL_REQUEST, ...($card === null ? ['channel_card' => null] : [])]);

    app(NotificationDriver::class)->send($task, $type, 'What Yak says');

    expect(issueAnswerComments())->toHaveCount(1)->and(issueAnswerComments()[0][0])->toBe(30);
})->with([
    'a follow-up asked on the pull request' => [null, NotificationType::Result],
    'a walkthrough that failed after the work' => [['from the issue'], NotificationType::Error],
]);

it('links nothing of this Yak in a public repository', function () {
    fakeIssueComments();
    $this->repository->update(['github_visibility' => GitHubVisibility::Public]);

    app(NotificationDriver::class)->send(issueAnswerTask(['mode' => TaskMode::Research, 'result_summary' => 'See [the thread](' . url('/threads/abc') . ').']), NotificationType::Result, 'x');

    expect(issueAnswerComments()[0][1])->toBe('See the thread.');
});

it('sends the result of issue work once its pull request is open, and stays quiet for work from a pull request', function (?array $card, int $times) {
    Queue::fake();

    app(PullRequestFinisher::class)->finish(issueAnswerTask([...ISSUE_ANSWER_PULL_REQUEST, 'status' => TaskStatus::AwaitingCi, 'channel_card' => $card]));

    Queue::assertPushed(SendNotificationJob::class, $times);
})->with([
    'from the issue' => [ChannelCard::gitHubIssue(12, 'CSV export stops', ISSUE_ANSWER_URL), 1],
    'from the pull request' => [null, 0],
]);

it('asks every question on the issue itself', function () {
    $question = fn (string $id, string $text): ClarificationQuestion => new ClarificationQuestion($id, 'Rows', $text, [['label' => 'Leave them out', 'description' => 'As on the page.', 'preview' => ''], ['label' => 'Include them', 'description' => '', 'preview' => '']]);
    $task = issueAnswerTask(['status' => TaskStatus::AwaitingClarification]);
    $task->recordClarificationRound([$question('a', 'Include archived rows?')], '');

    expect(ClarificationMessage::asked($task))->toBe("**Include archived rows?**\n\n1. **Leave them out**: As on the page.\n2. **Include them**\n\nComment `/yak 1` to pick an option, or `/yak` and your own answer.");

    $task->recordClarificationRound([$question('a', 'Include archived rows?'), $question('b', 'Include old names?')], '');

    expect(ClarificationMessage::asked($task))->toContain('**Include archived rows?**', '**Include old names?**')->toEndWith('Comment `/yak` and your answers.');
});

it('says how to go on after a stop', function () {
    $message = StopMessage::forSourceChannel(issueAnswerTask(['status' => TaskStatus::Failed]), TaskStop::yakSideProblem('boom'));

    expect($message)->toContain('Comment `/yak` here and Yak will try again.');
});

it('closes the issue with the pull request of its own repository only', function (GitHubVisibility $visibility) {
    $this->repository->update(['github_visibility' => $visibility]);
    $task = issueAnswerTask([...ISSUE_ANSWER_PULL_REQUEST, 'author_name' => 'jane']);

    expect(DescriptionSections::header($task))->toContain('Fixes #12.');

    $thread = Thread::query()->withoutGlobalScopes()->findOrFail($task->thread_id ?? Thread::factory()->create()->id);
    $extra = ThreadRepository::factory()->make(['thread_id' => $thread->id, 'repo' => 'acme/web']);
    expect(DescriptionSections::header($task, null, $extra))->not->toContain('Fixes');
})->with(['private' => [GitHubVisibility::Private], 'public' => [GitHubVisibility::Public]]);

it('closes nothing for work that did not start on an issue', function () {
    expect(DescriptionSections::header(issueAnswerTask(['external_url' => 'https://github.com/acme/web/pull/30', 'channel_card' => null])))->not->toContain('Fixes');
});

it('answers on the original issue after the work moved to another repository, and closes no issue there', function () {
    fakeIssueComments();
    Repository::factory()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api', 'github_visibility' => GitHubVisibility::Private]);
    $task = issueAnswerTask(['repo' => 'acme/api', 'pr_url' => 'https://github.com/acme/api/pull/30', 'pr_number' => 30, 'author_name' => 'jane', 'result_summary' => 'The export works again.']);

    app(NotificationDriver::class)->send($task, NotificationType::Result, 'PR created');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.github.com/repos/acme/web/issues/12/comments'
        && str_starts_with($request['body'], "The export works again.\n\nPull request: acme/api#30.\n\nComment"));
    expect(DescriptionSections::header($task))->not->toContain('Fixes');
});

it('says nothing on a public issue about work that moved to another repository', function () {
    fakeIssueComments();
    $this->repository->update(['github_visibility' => GitHubVisibility::Public]);
    Repository::factory()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api', 'github_visibility' => GitHubVisibility::Private]);

    app(NotificationDriver::class)->send(issueAnswerTask(['repo' => 'acme/api', 'result_summary' => 'Fixed in acme/api.']), NotificationType::Result, 'x');

    expect(issueAnswerComments())->toBe([]);
});
