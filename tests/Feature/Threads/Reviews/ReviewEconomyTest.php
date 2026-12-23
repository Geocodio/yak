<?php

use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Http\Resources\ReviewStatusData;
use App\Models\ClaudeAccount;
use App\Models\PrTeammateReview;
use App\Models\Repository;
use App\Models\ReviewAddressItem;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use App\Services\Threads\Reviews\ReviewLoop;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../../Support/ReviewAddressHelpers.php';
require_once __DIR__ . '/../../../Support/ThreadTurnsHelpers.php';

beforeEach(function (): void {
    Queue::fake();
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'turn', 'interrupt')->byDefault();
    ['thread' => $this->thread, 'jane' => $this->jane, 'review' => $this->review] = addressScenario();
    $this->thread->update(['claude_account_id' => ClaudeAccount::factory()->create()->id, 'model' => 'sonnet', 'branch' => 'yak/export']);
    $this->url = 'https://github.com/acme/app/pull/214';
    $this->row = fn (): ThreadRepository => ThreadRepository::query()->where('pull_request_url', $this->url)->firstOrFail();
    $this->loop = fn (): ReviewLoop => app(ReviewLoop::class);
    $this->reviewed = 'a41c9e2000000000000000000000000000000000';
    $this->head = $this->reviewed;
    $this->keys = fn (): array => array_column(($this->loop)()->itemsToFix(($this->row)()), 'key');
    $this->pullRequest = fn (): array => ['state' => 'open', 'html_url' => $this->url, 'number' => 214, 'title' => 'Export', 'user' => ['login' => 'dependabot[bot]', 'type' => 'Bot', 'id' => 1], 'head' => ['sha' => $this->head, 'ref' => 'yak/export', 'repo' => ['full_name' => 'acme/app']], 'base' => ['sha' => 'base1', 'ref' => 'main', 'repo' => ['full_name' => 'acme/app']]];
    useGitHubAppKey();
});

function reviewTasks(): int
{
    return YakTask::query()->withoutGlobalScopes()->where('mode', TaskMode::Review)->where('status', TaskStatus::Pending)->count();
}

/** GitHub after one merge of main into the branch: what the merge brought in, and what main changed. */
function fakeMergedHead(object $test, string $brought, string $changed, int $parents = 2): void
{
    $file = fn (string $patch): array => ['files' => [['filename' => 'app/Money.php', 'status' => 'modified', 'patch' => $patch]]];
    $test->head = 'merge1';
    ($test->row)()->update(['pull_request_head_sha' => 'merge1', 'pull_request_head_moved_at' => now()]);

    Http::fake([
        ...gitHubTokenFake(),
        'api.github.com/repos/acme/app/pulls/214' => fn () => Http::response(($test->pullRequest)()),
        'api.github.com/repos/acme/app/git/commits/merge1' => Http::response(['parents' => array_slice([['sha' => $test->reviewed], ['sha' => 'main2']], 0, $parents)]),
        'api.github.com/repos/acme/app/compare/main2...main' => Http::response(['status' => 'ahead']),
        "api.github.com/repos/acme/app/compare/{$test->reviewed}...merge1" => Http::response($file($brought)),
        "api.github.com/repos/acme/app/compare/{$test->reviewed}...main2" => Http::response($file($changed)),
    ]);
}

it('leaves a pull request with only nits finished: no fix turn and nothing to fix', function (): void {
    addressFinding($this->review, 'consider');

    expect(($this->loop)()->advance($this->url))->toBeNull()
        ->and(($this->keys)())->toBe([])
        ->and(ReviewStatusData::for(($this->row)())['key'])->toBe('ready')
        ->and(($this->row)()->review_rounds)->toBeNull();
});

it('takes nits along only beside a must-fix or a should-fix', function (string $severity): void {
    $nit = addressFinding($this->review, 'consider');
    $other = addressFinding($this->review, $severity);

    expect(($this->keys)())->toBe(["finding:{$nit->id}", "finding:{$other->id}"]);
})->with(['must_fix', 'should_fix']);

it('does not take nits along with a teammate alone', function (): void {
    addressFinding($this->review, 'consider');
    $teammate = PrTeammateReview::factory()->create(['pr_url' => $this->url, 'author_login' => 'jane', 'author_github_id' => 1, 'state' => 'changes_requested', 'body' => 'Please stream it.', 'author_permitted' => true]);

    expect(($this->keys)())->toBe(["review:{$teammate->id}"]);
});

it('fixes a nit that a person pressed Fix it on', function (): void {
    $nit = addressFinding($this->review, 'consider');
    ReviewAddressItem::factory()->create(['thread_id' => $this->thread->id, 'repo' => 'acme/app', 'pr_number' => 214, 'pr_url' => $this->url, 'item_key' => "finding:{$nit->id}", 'severity' => 'consider', 'request' => 'fix', 'requested_by_user_id' => $this->jane->id, 'task_run_id' => null, 'status' => 'queued']);
    Http::fake([...gitHubTokenFake(), 'api.github.com/repos/acme/app/pulls/214' => fn () => Http::response(($this->pullRequest)())]);

    expect(($this->loop)()->advance($this->url))->toBe('fix');
});

it('starts a third round for a must-fix only, and lists open should-fix findings for a person', function (string $severity, ?string $started, ?string $stopped): void {
    addressFinding($this->review, $severity);
    ($this->row)()->update(['review_rounds' => 2]);
    Http::fake([...gitHubTokenFake(), 'api.github.com/repos/acme/app/pulls/214' => fn () => Http::response(($this->pullRequest)())]);

    expect(($this->loop)()->advance($this->url))->toBe($started)
        ->and(($this->row)()->review_stopped_for)->toBe($stopped);
})->with([
    'must-fix' => ['must_fix', 'fix', null],
    'should-fix' => ['should_fix', null, 'rounds'],
]);

it('reviews nothing when the commits since a clean review only merge main', function (): void {
    fakeMergedHead($this, "@@ -1,3 +1,3 @@\n a\n-b\n+c", "@@ -7,3 +9,3 @@\n a\n-b\n+c");

    expect(($this->loop)()->advance($this->url))->toBeNull()
        ->and(reviewTasks())->toBe(0)
        ->and($this->review->refresh()->merged_head_sha)->toBe('merge1')
        ->and(ReviewStatusData::for(($this->row)())['key'])->toBe('ready');
});

it('reviews the merge when it is more than a clean merge of main', function (string $brought, int $parents): void {
    fakeMergedHead($this, $brought, "@@ -1 +1 @@\n-b\n+c", $parents);
    $this->travel(ReviewLoop::QUIET_MINUTES + 1)->minutes();

    expect(($this->loop)()->advance($this->url))->toBe('review')
        ->and($this->review->refresh()->merged_head_sha)->toBeNull();
})->with([
    'a resolved conflict' => ["@@ -1 +1 @@\n-mine\n+c", 2],
    'an ordinary commit' => ["@@ -1 +1 @@\n-b\n+c", 1],
]);

it('never reads a commit twice by itself, and does when a person asks', function (): void {
    Http::fake([...gitHubTokenFake()]);
    $repository = Repository::query()->where('slug', 'acme/app')->firstOrFail();

    expect(($this->loop)()->startReview($repository, ($this->pullRequest)()))->toBeNull()
        ->and(($this->loop)()->startReview($repository, ($this->pullRequest)(), isAskedByPerson: true))->not->toBeNull();
});
