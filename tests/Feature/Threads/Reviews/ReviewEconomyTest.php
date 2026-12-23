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
