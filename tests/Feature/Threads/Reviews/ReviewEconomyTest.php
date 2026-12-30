<?php

use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Http\Resources\ReviewStatusData;
use App\Jobs\Threads\StartReviewOfHeadJob;
use App\Jobs\Threads\UpdateReviewCheckJob;
use App\Models\ClaudeAccount;
use App\Models\PrReview;
use App\Models\PrTeammateReview;
use App\Models\Repository;
use App\Models\ReviewAddressItem;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use App\Services\ReviewApprovalPolicy;
use App\Services\ReviewCoverage;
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

/**
 * GitHub after one merge of main into the branch.
 *
 * @param  array<string, string>  $files  the content of app/Money.php at the merge base, on the branch, on main and in the merge
 * @param  bool  $isBranchChange  whether the branch changed the file itself too
 */
function fakeMergedHead(object $test, array $files, bool $isBranchChange, int $parents = 2): void
{
    $compare = fn (?string $content): array => ['status' => 'diverged', 'merge_base_commit' => ['sha' => 'base0'], 'files' => $content === null ? [] : [['filename' => 'app/Money.php', 'status' => 'modified', 'sha' => sha1($content)]]];
    $test->head = 'merge1';
    ($test->row)()->update(['pull_request_head_sha' => 'merge1', 'pull_request_head_moved_at' => now()]);

    Http::fake([
        ...gitHubTokenFake(),
        'api.github.com/repos/acme/app/pulls/214' => fn () => Http::response(($test->pullRequest)()),
        'api.github.com/repos/acme/app/git/commits/merge1' => Http::response(['parents' => array_slice([['sha' => $test->reviewed], ['sha' => 'main2']], 0, $parents)]),
        'api.github.com/repos/acme/app/compare/main2...main' => Http::response(['status' => 'ahead']),
        "api.github.com/repos/acme/app/compare/{$test->reviewed}...main2" => Http::response($compare($files['main'])),
        "api.github.com/repos/acme/app/compare/main2...{$test->reviewed}" => Http::response($compare($isBranchChange ? $files['branch'] : null)),
        "api.github.com/repos/acme/app/compare/{$test->reviewed}...merge1" => Http::response($compare($files['merge'])),
        'api.github.com/repos/acme/app/contents/app/Money.php?ref=base0' => Http::response($files['base']),
        "api.github.com/repos/acme/app/contents/app/Money.php?ref={$test->reviewed}" => Http::response($files['branch']),
        'api.github.com/repos/acme/app/contents/app/Money.php?ref=main2' => Http::response($files['main']),
        'api.github.com/repos/acme/app/contents/app/Money.php?ref=merge1' => Http::response($files['merge']),
    ]);
}

/** Five lines, with the given ones replaced, so changes to different lines merge without a conflict. */
function moneyFile(array $changed = []): string
{
    return implode("\n", array_replace(['one', 'two', 'three', 'four', 'five', 'six', 'seven'], $changed)) . "\n";
}

it('leaves a pull request with only nits finished: no fix turn and nothing to fix', function (): void {
    addressFinding($this->review, 'consider');
    ($this->row)()->update(['review_rounds' => 1]);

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

it('keeps fixing new findings after many rounds, whatever their severity', function (string $severity): void {
    addressFinding($this->review, $severity);
    ($this->row)()->update(['review_rounds' => ReviewLoop::MAX_ROUNDS - 1]);
    Http::fake([...gitHubTokenFake(), 'api.github.com/repos/acme/app/pulls/214' => fn () => Http::response(($this->pullRequest)())]);

    expect(($this->loop)()->advance($this->url))->toBe('fix')
        ->and(($this->row)()->review_stopped_for)->toBeNull();
})->with(['must_fix', 'should_fix']);

it('reviews nothing when the commits since a clean review only merge main', function (bool $isBranchChange): void {
    $branch = $isBranchChange ? moneyFile([0 => 'branch']) : moneyFile();
    fakeMergedHead($this, [
        'base' => moneyFile(), 'branch' => $branch, 'main' => moneyFile([6 => 'main']),
        'merge' => moneyFile($isBranchChange ? [0 => 'branch', 6 => 'main'] : [6 => 'main']),
    ], $isBranchChange);

    expect(($this->loop)()->advance($this->url))->toBeNull()
        ->and(reviewTasks())->toBe(0)
        ->and($this->review->refresh()->merged_head_sha)->toBe('merge1')
        ->and(ReviewStatusData::for(($this->row)())['key'])->toBe('ready');
})->with(['only main changed the file' => false, 'both changed other lines of it' => true]);

it('reviews the merge when it is more than a clean merge of main', function (array $branch, array $main, array $merge, bool $isBranchChange, int $parents): void {
    fakeMergedHead($this, ['base' => moneyFile(), 'branch' => moneyFile($branch), 'main' => moneyFile($main), 'merge' => moneyFile($merge)], $isBranchChange, $parents);
    $this->travel(ReviewLoop::QUIET_MINUTES + 1)->minutes();

    expect(($this->loop)()->advance($this->url))->toBe('review')
        ->and($this->review->refresh()->merged_head_sha)->toBeNull();
})->with([
    'a resolved conflict' => [[3 => 'branch'], [3 => 'main'], [3 => 'main'], true, 2],
    'a change the merge added' => [[], [6 => 'main'], [1 => 'sneaked', 6 => 'main'], false, 2],
    'a line moved while merging' => [[0 => 'branch'], [6 => 'main'], [0 => 'branch', 4 => 'main', 6 => 'seven'], true, 2],
    'the branch side dropped' => [[0 => 'branch'], [6 => 'main'], [6 => 'main'], true, 2],
    'an ordinary commit' => [[], [6 => 'main'], [6 => 'main'], false, 1],
]);

it('reviews a merge that renames from another file than main did', function (): void {
    $compare = fn (?string $source): array => ['status' => 'diverged', 'merge_base_commit' => ['sha' => 'base0'], 'files' => $source === null ? [] : [['filename' => 'app/Money.php', 'previous_filename' => $source, 'status' => 'renamed', 'sha' => 'same']]];
    $this->head = 'merge1';
    ($this->row)()->update(['pull_request_head_sha' => 'merge1', 'pull_request_head_moved_at' => now()]);
    Http::fake([
        ...gitHubTokenFake(),
        'api.github.com/repos/acme/app/pulls/214' => fn () => Http::response(($this->pullRequest)()),
        'api.github.com/repos/acme/app/git/commits/merge1' => Http::response(['parents' => [['sha' => $this->reviewed], ['sha' => 'main2']]]),
        'api.github.com/repos/acme/app/compare/main2...main' => Http::response(['status' => 'ahead']),
        "api.github.com/repos/acme/app/compare/{$this->reviewed}...main2" => Http::response($compare('app/Currency.php')),
        "api.github.com/repos/acme/app/compare/main2...{$this->reviewed}" => Http::response($compare(null)),
        "api.github.com/repos/acme/app/compare/{$this->reviewed}...merge1" => Http::response($compare('app/Secrets.php')),
    ]);
    $this->travel(ReviewLoop::QUIET_MINUTES + 1)->minutes();

    expect(($this->loop)()->advance($this->url))->toBe('review');
});

it('never reads a commit twice by itself, and does when a person asks', function (): void {
    Http::fake([...gitHubTokenFake()]);
    $repository = Repository::query()->where('slug', 'acme/app')->firstOrFail();

    expect(($this->loop)()->startReview($repository, ($this->pullRequest)()))->toBeNull()
        ->and(($this->loop)()->startReview($repository, ($this->pullRequest)(), isAskedByPerson: true))->not->toBeNull();
});

/** A merge that git makes by itself: main changed the file, the branch did not. */
function fakeCleanMerge(object $test): void
{
    fakeMergedHead($test, ['base' => moneyFile(), 'branch' => moneyFile(), 'main' => moneyFile([6 => 'main']), 'merge' => moneyFile([6 => 'main'])], false);
}

function coversHead(object $test): bool
{
    return app(ReviewCoverage::class)->coversHead(Repository::query()->where('slug', 'acme/app')->firstOrFail(), ($test->pullRequest)());
}

it('reviews a merge that brings in code nobody reviewed', function (array $github): void {
    // The first answer that fits a URL wins, so these stand in for the ones of the clean merge.
    Http::fake($github);
    fakeCleanMerge($this);

    expect(coversHead($this))->toBeFalse()
        ->and($this->review->refresh()->merged_head_sha)->toBeNull();
})->with([
    'a file main did not change' => [fn (): array => ['api.github.com/repos/acme/app/compare/a41c9e2000000000000000000000000000000000...merge1' => Http::response(['status' => 'ahead', 'files' => [
        ['filename' => 'app/Money.php', 'status' => 'modified', 'sha' => sha1(moneyFile([6 => 'main']))], ['filename' => 'app/Sneaked.php', 'status' => 'added', 'sha' => 'sneaked'],
    ]])]],
    'a branch that is not main' => [fn (): array => ['api.github.com/repos/acme/app/compare/main2...main' => Http::response(['status' => 'diverged'])]],
]);

it('lets a clean merge go without review only after a review that answered for the pull request', function (Closure $before, bool $isCovered): void {
    $before($this->review);
    fakeCleanMerge($this);

    expect(coversHead($this))->toBe($isCovered);
})->with([
    'clean' => [fn (PrReview $review) => null, true],
    'an open nit' => [fn (PrReview $review) => addressFinding($review, 'consider'), true],
    'an open must-fix' => [fn (PrReview $review) => addressFinding($review, 'must_fix'), false],
    'an approval that waits for a review of the new head' => [fn (PrReview $review) => $review->update(['risk_assessment' => ['event' => 'COMMENT', 'reasons' => [ReviewApprovalPolicy::CHANGED_SINCE_REVIEW]]]), false],
    'an approval that waits for a review of the new head, held under the former sentence' => [fn (PrReview $review) => $review->update(['risk_assessment' => ['event' => 'COMMENT', 'reasons' => [ReviewApprovalPolicy::FORMER_CHANGED_SINCE_REVIEW]]]), false],
    'a later review that failed' => [fn (PrReview $review) => YakTask::factory()->create(['mode' => TaskMode::Review, 'repo' => 'acme/app', 'pr_url' => $review->pr_url, 'status' => TaskStatus::Failed]), false],
]);

it('keeps the Yak review check on a merge that needs no review', function (): void {
    addressFinding($this->review, 'consider');
    ($this->row)()->update(['ci_status' => 'passing']);
    Http::fake(['api.github.com/repos/acme/app/check-runs' => Http::response(['id' => 77])]);
    fakeCleanMerge($this);

    ($this->loop)()->advance($this->url);
    Queue::assertPushed(UpdateReviewCheckJob::class);
    app()->call([new UpdateReviewCheckJob($this->url), 'handle']);

    Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/check-runs') && $request['head_sha'] === 'merge1' && $request['conclusion'] === 'success');
});

it('reads the commit again on Continue after a repeated review of it failed', function (): void {
    YakTask::factory()->create(['mode' => TaskMode::Review, 'repo' => 'acme/app', 'pr_url' => $this->url, 'external_id' => $this->url, 'status' => TaskStatus::Failed]);
    Http::fake([...gitHubTokenFake(), 'api.github.com/repos/acme/app/pulls/214' => fn () => Http::response(($this->pullRequest)())]);
    $this->travel(1)->minutes();
    ($this->loop)()->personActed($this->url, advances: false);

    expect(($this->loop)()->advance($this->url))->toBe('review')
        ->and(reviewTasks())->toBe(1);
});

it('reads a reviewed commit again when a person presses Review again', function (): void {
    Http::fake([...gitHubTokenFake(), 'api.github.com/repos/acme/app/pulls/214' => fn () => Http::response(($this->pullRequest)())]);

    app()->call([new StartReviewOfHeadJob($this->url), 'handle']);

    expect(reviewTasks())->toBe(1);
});
