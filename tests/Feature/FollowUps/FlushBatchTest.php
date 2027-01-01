<?php

use App\Ai\Agents\YakRequestIntent;
use App\Channels\GitHub\AppService;
use App\Enums\TaskStatus;
use App\Enums\TurnState;
use App\Jobs\FlushFollowUpBatchJob;
use App\Jobs\RunFollowUpJob;
use App\Models\FollowUpPendingComment;
use App\Models\GitHubInstallationToken;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\ClarificationMessage;
use App\Services\FollowUpTaskFactory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    config()->set('yak.channels.github.installation_id', 4242);
    YakRequestIntent::fake(['change']);
    Repository::factory()->create(['slug' => 'acme/web', 'github_full_name' => 'acme/web']);
});

function followupsBatchRoot(array $attributes = [], string $state = 'success'): YakTask
{
    return YakTask::factory()->{$state}()->create(['repo' => 'acme/web', 'pr_url' => 'https://github.com/acme/web/pull/9', 'pr_number' => 9, 'branch_name' => 'yak/CSV-1', ...$attributes]);
}

function followupsBuffer(YakTask $root, string $body, array $attributes = []): FollowUpPendingComment
{
    return FollowUpPendingComment::create(['yak_task_id' => $root->id, 'pr_url' => $root->pr_url, 'body' => $body, ...$attributes]);
}

function followupsFlush(string $url = 'https://github.com/acme/web/pull/9'): void
{
    (new FlushFollowUpBatchJob($url))->handle(app(FollowUpTaskFactory::class), app(AppService::class));
}

function followupsFakeComment(): void
{
    GitHubInstallationToken::factory()->create(['installation_id' => 4242, 'token' => 't', 'expires_at' => now()->addHour()]);
    Http::fake(['api.github.com/repos/acme/web/issues/9/comments' => Http::response(['id' => 1], 201)]);
}

it('flushes the buffered comments into one follow-up and empties the buffer', function () {
    $root = followupsBatchRoot();
    $row = followupsBuffer($root, 'handle empty state', ['github_comment_id' => 778]);
    followupsBuffer($root, 'rename the column', ['github_comment_id' => 777, 'file' => 'app/Report.php', 'line' => 42, 'diff_hunk' => '@@ -1 +1 @@']);
    followupsBuffer($root, 'add a test');
    expect($row->task->id)->toBe($root->id);

    followupsFlush();

    expect(YakTask::where('parent_task_id', $root->id)->sole()->description)
        ->toContain('handle empty state', 'add a test', '- [c:777] app/Report.php:42 — rename the column', '@@ -1 +1 @@')
        ->not->toContain('[c:778]')
        ->and(FollowUpPendingComment::count())->toBe(0);
    Queue::assertPushed(RunFollowUpJob::class);
});

it('does nothing with an empty buffer', function () {
    followupsFlush('https://github.com/acme/web/pull/404');

    expect(YakTask::count())->toBe(0);
    Queue::assertNothingPushed();
});

it('records the one author and their linked Yak user on the follow-up', function () {
    $jonas = User::factory()->create(['github_login' => 'jonas-lund']);
    $root = followupsBatchRoot();
    followupsBuffer($root, 'handle empty state', ['author' => 'jonas-lund']);
    followupsBuffer($root, 'add a test', ['author' => 'jonas-lund']);

    followupsFlush();

    expect(YakTask::where('parent_task_id', $root->id)->sole()->only(['author_user_id', 'author_name']))->toBe(['author_user_id' => $jonas->id, 'author_name' => 'jonas-lund']);
});

it('changes code for someone else only when their text asks for a change', function (string $author, string $intent, bool $isAnswerOnly, array $attributes = []) {
    YakRequestIntent::fake([$intent]);
    $owner = User::factory()->create(['github_login' => 'owner']);
    $root = followupsBatchRoot(['thread_id' => Thread::factory()->create(['owner_user_id' => $owner->id])->id, ...$attributes]);
    followupsBuffer($root, 'why a queue here?', ['author' => $author]);

    followupsFlush();

    expect(YakTask::where('parent_task_id', $root->id)->sole()->answer_only)->toBe($isAnswerOnly);
})->with([
    'a stranger with a question while a code run works' => ['stranger', 'question', true, ['status' => TaskStatus::Running]],
    'a stranger asking for a change' => ['stranger', 'change', false],
    'the thread owner' => ['owner', 'question', false],
]);

it('declines on a merged pull request and drops the comments', function () {
    followupsFakeComment();
    $root = followupsBatchRoot(state: 'merged');
    followupsBuffer($root, 'too late');

    followupsFlush();

    Http::assertSent(fn ($request) => str_contains($request['body'], 'already merged or closed'));
    expect(YakTask::count())->toBe(1)
        ->and(FollowUpPendingComment::count())->toBe(0);
    Queue::assertNothingPushed();
});

it('points to the question form while the newest task waits on answers', function () {
    followupsFakeComment();
    $root = followupsBatchRoot();
    $head = YakTask::factory()->withClarificationQuestions()->create(['repo' => 'acme/web', 'parent_task_id' => $root->id, 'pr_url' => $root->pr_url, 'pr_number' => 9]);
    followupsBuffer($root, 'also rename it');

    followupsFlush();

    Http::assertSent(fn ($request) => $request['body'] === ClarificationMessage::pointToForm($head, onGitHub: true));
    expect(YakTask::count())->toBe(2)
        ->and(FollowUpPendingComment::count())->toBe(0);
    Queue::assertNothingPushed();
});

it('queues the batch behind a turn that is still running on the thread', function () {
    $thread = Thread::factory()->create();
    $root = followupsBatchRoot(['thread_id' => $thread->id]);
    TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $root->id, 'turn_state' => TurnState::Running]);
    followupsBuffer($root, 'handle empty state');

    followupsFlush();

    expect(YakTask::where('parent_task_id', $root->id)->count())->toBe(0)
        ->and(PendingSteeringMessage::query()->sole()->text)->toContain('handle empty state')
        ->and(FollowUpPendingComment::count())->toBe(0);
    Queue::assertNotPushed(RunFollowUpJob::class);
});
