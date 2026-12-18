<?php

use App\Ai\Agents\YakRequestIntent;
use App\Channels\GitHub\AppService;
use App\Enums\TurnState;
use App\Jobs\FlushFollowUpBatchJob;
use App\Jobs\RunFollowUpJob;
use App\Models\FollowUpPendingComment;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\ClarificationMessage;
use App\Services\FollowUpTaskFactory;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    config()->set('yak.channels.github.installation_id', 4242);
    YakRequestIntent::fake(['change']);
});

test('flushes buffered comments into one follow-up and clears the buffer', function () {
    Queue::fake();

    $root = YakTask::factory()->success()->create([
        'repo' => 'acme/web',
        'pr_url' => 'https://github.com/acme/web/pull/9',
        'pr_number' => 9,
        'branch_name' => 'yak/CSV-1',
        'session_id' => 'sess',
    ]);

    foreach (['handle empty state', 'rename the column', 'add a test'] as $i => $body) {
        FollowUpPendingComment::create([
            'yak_task_id' => $root->id,
            'pr_url' => $root->pr_url,
            'body' => $body,
            'file' => $i === 1 ? 'app/Report.php' : null,
            'line' => $i === 1 ? 42 : null,
            'diff_hunk' => $i === 1 ? '@@ -1 +1 @@' : null,
            'github_comment_id' => $i === 1 ? 777 : ($i === 0 ? 778 : null),
        ]);
    }

    (new FlushFollowUpBatchJob($root->pr_url))->handle(
        app(FollowUpTaskFactory::class),
        app(AppService::class),
    );

    // one chained follow-up created, carrying all three instructions
    $child = YakTask::where('parent_task_id', $root->id)->first();
    expect($child)->not->toBeNull()
        ->and($child->description)->toContain('handle empty state')
        ->and($child->description)->toContain('rename the column')
        ->and($child->description)->toContain('add a test')
        ->and($child->description)->toContain('app/Report.php')
        ->and($child->description)->toContain('- [c:777] app/Report.php:42 — rename the column')
        ->and($child->description)->not->toContain('[c:777] handle empty state');

    // buffer cleared
    expect(FollowUpPendingComment::where('pr_url', $root->pr_url)->count())->toBe(0);
    Queue::assertPushed(RunFollowUpJob::class);
});

test('empty buffer is a no-op', function () {
    Queue::fake();

    (new FlushFollowUpBatchJob('https://github.com/acme/web/pull/404'))->handle(
        app(FollowUpTaskFactory::class),
        app(AppService::class),
    );

    expect(YakTask::count())->toBe(0);
    Queue::assertNothingPushed();
});

test('merged PR posts a decline comment and creates no follow-up', function () {
    Queue::fake();
    $github = $this->mock(AppService::class);
    $github->shouldReceive('commentOnPullRequest')->once()
        ->withArgs(fn ($inst, $slug, $num, $body) => $num === 9)
        ->andReturn(true);

    $root = YakTask::factory()->merged()->create([
        'repo' => 'acme/web',
        'pr_url' => 'https://github.com/acme/web/pull/9',
        'pr_number' => 9,
        'branch_name' => 'yak/CSV-1',
    ]);
    FollowUpPendingComment::create(['yak_task_id' => $root->id, 'pr_url' => $root->pr_url, 'body' => 'too late']);

    (new FlushFollowUpBatchJob($root->pr_url))->handle(
        app(FollowUpTaskFactory::class),
        $github,
    );

    expect(YakTask::where('parent_task_id', $root->id)->count())->toBe(0)
        ->and(FollowUpPendingComment::where('pr_url', $root->pr_url)->count())->toBe(0); // buffer still cleared
    Queue::assertNothingPushed();
});

test('follow-up task takes its author from the buffered comments', function () {
    Queue::fake();

    $root = YakTask::factory()->success()->create([
        'repo' => 'acme/web',
        'pr_url' => 'https://github.com/acme/web/pull/14',
        'pr_number' => 14,
        'branch_name' => 'yak/AU-2',
    ]);

    FollowUpPendingComment::create([
        'yak_task_id' => $root->id,
        'pr_url' => $root->pr_url,
        'body' => 'tweak this',
        'author' => 'alex',
    ]);

    (new FlushFollowUpBatchJob($root->pr_url))->handle(
        app(FollowUpTaskFactory::class),
        app(AppService::class),
    );

    expect(YakTask::where('parent_task_id', $root->id)->first()->author_name)->toBe('alex');
});

test('a buffered comment while the head task waits on questions posts the form link and creates nothing', function () {
    Queue::fake();
    Repository::factory()->create(['slug' => 'acme/web', 'github_full_name' => 'acme/web']);

    $root = YakTask::factory()->success()->create([
        'repo' => 'acme/web',
        'pr_url' => 'https://github.com/acme/web/pull/9',
        'pr_number' => 9,
        'branch_name' => 'yak/CSV-1',
        'session_id' => 'sess',
    ]);
    $head = YakTask::factory()->withClarificationQuestions()->create([
        'repo' => 'acme/web',
        'parent_task_id' => $root->id,
        'pr_url' => $root->pr_url,
        'pr_number' => 9,
    ]);
    FollowUpPendingComment::create(['yak_task_id' => $root->id, 'pr_url' => $root->pr_url, 'body' => 'yak also rename it']);

    $github = $this->mock(AppService::class);
    $github->shouldReceive('commentOnPullRequest')->once()
        ->withArgs(fn ($installationId, $slug, $number, $body) => $number === 9 && $body === ClarificationMessage::pointToForm($head))
        ->andReturn(true);

    (new FlushFollowUpBatchJob($root->pr_url))->handle(app(FollowUpTaskFactory::class), $github);

    expect(YakTask::count())->toBe(2)
        ->and(FollowUpPendingComment::where('pr_url', $root->pr_url)->count())->toBe(0);
    Queue::assertNothingPushed();
});

test('a batch from one linked GitHub person records their Yak user on the follow-up', function () {
    Queue::fake();
    $jonas = User::factory()->create(['name' => 'Jonas Lund', 'github_login' => 'jonas-lund']);
    $root = YakTask::factory()->success()->create(['repo' => 'acme/web', 'pr_url' => 'https://github.com/acme/web/pull/9', 'pr_number' => 9, 'branch_name' => 'yak/CSV-1', 'session_id' => 'sess']);

    foreach (['handle empty state', 'add a test'] as $body) {
        FollowUpPendingComment::create(['yak_task_id' => $root->id, 'pr_url' => $root->pr_url, 'body' => $body, 'author' => 'jonas-lund']);
    }

    (new FlushFollowUpBatchJob($root->pr_url))->handle(app(FollowUpTaskFactory::class), app(AppService::class));

    expect(YakTask::where('parent_task_id', $root->id)->sole()->only(['author_user_id', 'author_name']))->toBe(['author_user_id' => $jonas->id, 'author_name' => 'jonas-lund']);
});

test('queues the batch behind a turn still running on the thread instead of starting a follow-up', function () {
    Queue::fake();
    $thread = Thread::factory()->create();
    $root = YakTask::factory()->success()->create([
        'repo' => 'acme/web',
        'pr_url' => 'https://github.com/acme/web/pull/9',
        'pr_number' => 9,
        'branch_name' => 'yak/CSV-1',
        'session_id' => 'sess',
        'thread_id' => $thread->id,
    ]);
    TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $root->id, 'turn_state' => TurnState::Running]);
    FollowUpPendingComment::create(['yak_task_id' => $root->id, 'pr_url' => $root->pr_url, 'body' => 'handle empty state']);

    (new FlushFollowUpBatchJob($root->pr_url))->handle(app(FollowUpTaskFactory::class), app(AppService::class));

    expect(YakTask::where('parent_task_id', $root->id)->count())->toBe(0)
        ->and(PendingSteeringMessage::query()->sole()->text)->toContain('handle empty state')
        ->and(FollowUpPendingComment::count())->toBe(0);
    Queue::assertNotPushed(RunFollowUpJob::class);
});
