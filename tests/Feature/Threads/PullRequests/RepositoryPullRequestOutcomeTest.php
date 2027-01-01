<?php

use App\Actions\RecordPullRequestOutcome;
use App\Enums\ThreadStatus;
use App\Jobs\CreatePullRequestJob;
use App\Jobs\ProcessCIResultJob;
use App\Jobs\Threads\CloseEndedThreadJob;
use App\Jobs\Webhooks\ProcessWebhookJob;
use App\Models\GitHubInstallationToken;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use App\Services\Threads\PullRequests\ThreadPullRequestSync;
use App\Services\Threads\ThreadSandbox;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;

beforeEach(fn () => Queue::fake()->except([ProcessWebhookJob::class, CloseEndedThreadJob::class]));

const OUTCOME_API_URL = 'https://github.com/acme/api/pull/7';
const OUTCOME_WEB_URL = 'https://github.com/acme/web/pull/7';

/** A thread with an open pull request in acme/api, which its task knows, and one in acme/web. */
function threadWithTwoPullRequests(): Thread
{
    $thread = Thread::factory()->create();
    ThreadRepository::factory()->for($thread)->state(['repo' => 'acme/api'])->withPullRequest(7)->create([]);
    ThreadRepository::factory()->for($thread)->changes()->state(['repo' => 'acme/web'])->withPullRequest(7)->create([]);
    YakTask::factory()->create(['thread_id' => $thread->id, 'pr_url' => OUTCOME_API_URL, 'pr_number' => 7]);

    return $thread;
}

function recordOutcomeOf(string $url, bool $merged = true): bool
{
    return app(RecordPullRequestOutcome::class)->record($url, merged: $merged);
}

it('keeps the thread open while one pull request is open, and closes it once when the last one ends', function () {
    $thread = threadWithTwoPullRequests();
    ThreadRepository::factory()->for($thread)->context()->create(['repo' => 'acme/docs']);
    ThreadRepository::factory()->for($thread)->changes()->create(['repo' => 'acme/never-pushed', 'last_pushed_sha' => null]);
    $this->mock(ThreadSandbox::class)->shouldReceive('destroy')->once();

    expect(recordOutcomeOf(OUTCOME_WEB_URL))->toBeTrue()
        ->and($thread->refresh()->status)->toBe(ThreadStatus::Open)
        ->and(ThreadRepository::where('pull_request_url', OUTCOME_WEB_URL)->value('pull_request_state'))->toBe('merged')
        ->and(ThreadRepository::where('pull_request_url', OUTCOME_API_URL)->value('pull_request_state'))->toBe('open');

    recordOutcomeOf(OUTCOME_API_URL);
    recordOutcomeOf(OUTCOME_API_URL);

    expect($thread->refresh())->status->toBe(ThreadStatus::Closed)->close_reason->toBe('pr_merged')
        ->and(YakTask::where('pr_url', OUTCOME_API_URL)->sole()->pr_merged_at)->toEqual(now()->startOfSecond());
});

it('closes for a merge among closed pull requests, never for closed ones alone', function (bool $apiMerged, ThreadStatus $status, ?string $reason) {
    $thread = threadWithTwoPullRequests();

    recordOutcomeOf(OUTCOME_WEB_URL, merged: false);
    recordOutcomeOf(OUTCOME_API_URL, merged: $apiMerged);

    expect($thread->refresh())->status->toBe($status)->close_reason->toBe($reason);
})->with(['one merged' => [true, ThreadStatus::Closed, 'pr_merged'], 'both closed' => [false, ThreadStatus::Open, null]]);

it('waits for the pull request of a changes repository that pushed commits', function () {
    $thread = threadWithTwoPullRequests();
    $pending = ThreadRepository::factory()->for($thread)->changes()->create(['repo' => 'acme/lib', 'last_pushed_sha' => 'abc123']);
    $this->mock(ThreadSandbox::class)->shouldReceive('destroy')->once();

    recordOutcomeOf(OUTCOME_WEB_URL);
    recordOutcomeOf(OUTCOME_API_URL);
    expect($thread->refresh()->status)->toBe(ThreadStatus::Open);

    $pending->update(['pull_request_url' => 'https://github.com/acme/lib/pull/7', 'pull_request_number' => 7, 'pull_request_state' => 'open']);
    recordOutcomeOf('https://github.com/acme/lib/pull/7');

    expect($thread->refresh())->status->toBe(ThreadStatus::Closed)->close_reason->toBe('pr_merged');
});

it('closes a thread without repository rows on a merge only', function (bool $merged, ?string $reason) {
    $thread = Thread::factory()->create();
    YakTask::factory()->create(['thread_id' => $thread->id, 'pr_url' => OUTCOME_API_URL, 'pr_number' => 7]);

    recordOutcomeOf(OUTCOME_API_URL, merged: $merged);

    expect($thread->refresh()->close_reason)->toBe($reason);
})->with(['merged' => [true, 'pr_merged'], 'closed' => [false, null]]);

it('knows a pull request that only a row has, and no unknown one', function () {
    ThreadRepository::factory()->state(['repo' => 'acme/web'])->withPullRequest(7)->create([]);

    expect(recordOutcomeOf(OUTCOME_WEB_URL))->toBeTrue()->and(recordOutcomeOf(OUTCOME_API_URL))->toBeFalse();
});

it('fills the primary row when a thread task opens its pull request', function () {
    config()->set('yak.channels.github.installation_id', 99999);
    GitHubInstallationToken::factory()->create(['installation_id' => 99999, 'token' => 'ghs_test', 'expires_at' => now()->addHour()]);
    Repository::factory()->create(['slug' => 'org/my-repo', 'default_branch' => 'main']);
    Http::fake([
        'api.github.com/repos/*/pulls?*' => Http::response([]),
        'api.github.com/repos/*/pulls' => Http::response(['number' => 42, 'html_url' => 'https://github.com/org/my-repo/pull/42', 'title' => 'Widget']),
        'api.github.com/repos/*/issues/*/labels' => Http::response(['ok' => true]),
        'api.github.com/repos/*/compare/*' => Http::response(['files' => [['filename' => 'app/Widget.php']]]),
    ]);
    Process::fake(['*' => Process::result('src/A.php')]);
    $thread = Thread::factory()->create();
    $row = ThreadRepository::factory()->for($thread)->create(['repo' => 'org/my-repo']);
    $task = YakTask::factory()->awaitingCi()->create(['repo' => 'org/my-repo', 'branch_name' => 'yak/X-1', 'thread_id' => $thread->id, 'description' => 'Widget']);

    app()->call([new CreatePullRequestJob($task), 'handle']);

    expect($row->refresh())->pull_request_number->toBe(42)->pull_request_url->toBe('https://github.com/org/my-repo/pull/42')
        ->pull_request_state->toBe('open')->pull_request_title->toBe('Widget');
});

it('sets the CI state of the primary row from the result of its task', function () {
    config()->set('yak.max_attempts', 2);
    Repository::factory()->create(['slug' => 'org/my-repo', 'default_branch' => 'main']);
    $thread = Thread::factory()->create();
    $row = ThreadRepository::factory()->for($thread)->create(['repo' => 'org/my-repo']);
    $task = YakTask::factory()->awaitingCi()->create(['repo' => 'org/my-repo', 'branch_name' => 'yak/X-2', 'thread_id' => $thread->id]);

    (new ProcessCIResultJob($task, false, 'Tests failed'))->handle();

    expect($row->refresh()->ci_status)->toBe('failing');
});

it('keeps the author GitHub named until another is named or the pull request leaves the row', function () {
    $thread = Thread::factory()->create();
    $row = ThreadRepository::factory()->for($thread)->create(['repo' => 'acme/api']);
    $sync = app(ThreadPullRequestSync::class);
    $pull = ['number' => 5, 'html_url' => 'https://github.com/acme/api/pull/5'];

    $sync->recordOpened($row, 5, $pull['html_url'], 'Title', ['user' => ['login' => 'janecooper']]);
    expect($row->refresh()->pull_request_author_login)->toBe('janecooper');
    $sync->recordLinked($row, [...$pull, 'user' => ['login' => 'yak-app[bot]']]);
    $sync->recordLinked($row, $pull);
    expect($row->refresh()->pull_request_author_login)->toBe('yak-app[bot]');

    $row->forceFill(['pull_request_state' => 'merged', 'pull_request_head_sha' => 'aaa'])->save();
    $row->recordPush($thread, 'bbb');
    expect($row->refresh()->pull_request_author_login)->toBeNull();
});
