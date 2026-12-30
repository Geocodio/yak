<?php

use App\Channels\GitHub\AppService;
use App\Enums\TaskStatus;
use App\Jobs\Threads\AdvanceReviewLoopJob;
use App\Jobs\Threads\StartReviewOfHeadJob;
use App\Jobs\Threads\UpdateReviewCheckJob;
use App\Models\Repository;
use App\Models\YakTask;
use App\Services\ReviewApprovalPolicy;
use App\Services\ReviewCoverage;
use App\Services\Threads\Reviews\ReviewLoop;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../../Support/ReviewLoopCaseHelpers.php';

beforeEach(function (): void {
    Queue::fake();
    ['thread' => $this->thread, 'jane' => $this->jane, 'review' => $this->review] = loopCaseScenario();
});

/**
 * app/Money.php of seven lines with the given ones replaced, so changes to different lines merge without a conflict.
 *
 * @param  array<int, string>  $changed
 */
function loopCaseMoney(array $changed = []): string
{
    return implode("\n", array_replace(['one', 'two', 'three', 'four', 'five', 'six', 'seven'], $changed)) . "\n";
}

/**
 * GitHub after one merge of main into the branch. Every answer reads the test's `merge` facts, so one fake serves many merges.
 */
function loopCaseMergeFake(object $test): void
{
    useGitHubAppKey();
    $compare = function (string $side) use ($test): array {
        $content = $test->merge[$side];
        $files = $content === null ? [] : [['filename' => 'app/Money.php', 'status' => 'modified', 'sha' => sha1($content)]];

        if ($content !== null && isset($test->merge['from'][$side])) {
            $files = [['filename' => 'app/Money.php', 'previous_filename' => $test->merge['from'][$side], 'status' => 'renamed', 'sha' => 'same']];
        }

        return ['status' => 'diverged', 'merge_base_commit' => ['sha' => 'base0'], 'files' => [...$files, ...($side === 'merge' ? $test->merge['extra'] ?? [] : [])]];
    };
    $sha = LOOP_CASE_SHA;
    Http::fake([
        ...gitHubTokenFake(),
        'api.github.com/repos/acme/app/pulls/214' => fn () => Http::response(['state' => 'open', 'html_url' => LOOP_CASE_URL, 'number' => 214, 'title' => 'Export', 'user' => ['login' => 'dependabot[bot]', 'type' => 'Bot', 'id' => 1], 'head' => ['sha' => 'merge1', 'ref' => 'yak/export', 'repo' => ['full_name' => 'acme/app']], 'base' => ['sha' => 'base1', 'ref' => 'main', 'repo' => ['full_name' => 'acme/app']]]),
        'api.github.com/repos/acme/app/git/commits/merge1' => fn () => Http::response(['parents' => array_slice([['sha' => $sha], ['sha' => 'main2']], 0, $test->merge['parents'] ?? 2)]),
        'api.github.com/repos/acme/app/compare/main2...main' => fn () => Http::response(['status' => $test->merge['mainStatus'] ?? 'ahead']),
        "api.github.com/repos/acme/app/compare/{$sha}...main2" => fn () => Http::response($compare('main')),
        "api.github.com/repos/acme/app/compare/main2...{$sha}" => fn () => Http::response($compare('branch')),
        "api.github.com/repos/acme/app/compare/{$sha}...merge1" => fn () => Http::response($compare('merge')),
        'api.github.com/repos/acme/app/contents/app/Money.php?ref=base0' => fn () => Http::response(loopCaseMoney()),
        "api.github.com/repos/acme/app/contents/app/Money.php?ref={$sha}" => fn () => Http::response($test->merge['branch'] ?? loopCaseMoney()),
        'api.github.com/repos/acme/app/contents/app/Money.php?ref=main2' => fn () => Http::response($test->merge['main']),
        'api.github.com/repos/acme/app/contents/app/Money.php?ref=merge1' => fn () => Http::response($test->merge['merge']),
        'api.github.com/repos/acme/app/check-runs' => fn () => Http::response(['id' => 77]),
    ]);
    loopCaseRow()->update(['pull_request_head_sha' => 'merge1', 'pull_request_head_moved_at' => now()]);
}

/** @return array{0: bool, 1: ?string} whether the head counts as reviewed, and the merge the review now stands for */
function loopCaseCovered(object $test, array $merge, ?Closure $before = null): array
{
    return loopCaseProbe(function () use ($test, $merge, $before): array {
        Cache::flush();
        $test->merge = $merge;
        $before?->__invoke();
        $isCovered = app(ReviewCoverage::class)->coversHead(Repository::query()->where('slug', 'acme/app')->firstOrFail(), app(AppService::class)->getPullRequestOrFail(42, 'acme/app', 214));

        return [$isCovered, $test->review->fresh()->merged_head_sha];
    });
}

it('counts only a clean merge of main as reviewed, and only after a review that answered for the pull request', function (): void {
    $clean = ['branch' => null, 'main' => loopCaseMoney([6 => 'main']), 'merge' => loopCaseMoney([6 => 'main'])];
    loopCaseMergeFake($this);
    $covered = [true, 'merge1'];
    $not = [false, null];
    $both = ['branch' => loopCaseMoney([0 => 'branch']), 'main' => loopCaseMoney([6 => 'main'])];

    expect(loopCaseCovered($this, $clean))->toBe($covered)
        ->and(loopCaseCovered($this, [...$both, 'merge' => loopCaseMoney([0 => 'branch', 6 => 'main'])]))->toBe($covered)
        ->and(loopCaseCovered($this, [...$clean, 'from' => ['main' => 'app/Currency.php', 'merge' => 'app/Currency.php']]))->toBe($covered);

    foreach ([
        'a resolved conflict' => ['branch' => loopCaseMoney([3 => 'branch']), 'main' => loopCaseMoney([3 => 'main']), 'merge' => loopCaseMoney([3 => 'main'])],
        'a change the merge added' => [...$clean, 'merge' => loopCaseMoney([1 => 'sneaked', 6 => 'main'])],
        'a line moved while merging' => [...$both, 'merge' => loopCaseMoney([0 => 'branch', 4 => 'main', 6 => 'seven'])],
        'the branch side dropped' => [...$both, 'merge' => loopCaseMoney([6 => 'main'])],
        'an ordinary commit' => [...$clean, 'parents' => 1],
        'a file main did not change' => [...$clean, 'extra' => [['filename' => 'app/Sneaked.php', 'status' => 'added', 'sha' => 'sneaked']]],
        'a branch that is not main' => [...$clean, 'mainStatus' => 'diverged'],
        'a rename from another file' => [...$clean, 'from' => ['main' => 'app/Currency.php', 'merge' => 'app/Secrets.php']],
    ] as $name => $merge) {
        expect(loopCaseCovered($this, $merge))->toBe($not, $name);
    }

    expect(loopCaseCovered($this, $clean, fn () => addressFinding($this->review, 'consider')))->toBe($covered)
        ->and(loopCaseCovered($this, $clean, fn () => addressFinding($this->review, 'must_fix')))->toBe($not)
        ->and(loopCaseCovered($this, $clean, fn () => $this->review->fresh()->update(['risk_assessment' => ['event' => 'COMMENT', 'reasons' => [ReviewApprovalPolicy::CHANGED_SINCE_REVIEW]]])))->toBe($not)
        ->and(loopCaseCovered($this, $clean, fn () => $this->review->fresh()->update(['risk_assessment' => ['event' => 'COMMENT', 'reasons' => [ReviewApprovalPolicy::FORMER_CHANGED_SINCE_REVIEW]]])))->toBe($not)
        ->and(loopCaseCovered($this, $clean, fn () => loopCaseReviewTask(TaskStatus::Failed)))->toBe($not);
});

it('reviews nothing after a clean merge of main and keeps the check on the new head', function (): void {
    $this->merge = ['branch' => null, 'main' => loopCaseMoney([6 => 'main']), 'merge' => loopCaseMoney([6 => 'main'])];
    addressFinding($this->review, 'consider');
    loopCaseMergeFake($this);
    loopCaseRow()->update(['ci_status' => 'passing']);

    expect(app(ReviewLoop::class)->advance(LOOP_CASE_URL))->toBeNull()
        ->and($this->review->refresh()->merged_head_sha)->toBe('merge1')
        ->and(YakTask::query()->where('mode', 'review')->where('status', TaskStatus::Pending)->count())->toBe(0);
    Queue::assertPushed(UpdateReviewCheckJob::class);

    app()->call([new UpdateReviewCheckJob(LOOP_CASE_URL), 'handle']);

    Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/check-runs') && $request['head_sha'] === 'merge1' && $request['conclusion'] === 'success');
});

it('reads a commit again only when a person asks: Review again, or Continue after it failed', function (): void {
    loopCaseGitHub();
    $reviews = fn (): int => YakTask::query()->where('mode', 'review')->where('status', TaskStatus::Pending)->count();
    $repository = Repository::query()->where('slug', 'acme/app')->firstOrFail();
    $pullRequest = app(AppService::class)->getPullRequestOrFail(42, 'acme/app', 214);

    expect(app(ReviewLoop::class)->startReview($repository, $pullRequest))->toBeNull()
        ->and(loopCaseProbe(function () use ($reviews): int {
            app()->call([new StartReviewOfHeadJob(LOOP_CASE_URL), 'handle']);

            return $reviews();
        }))->toBe(1);
    Queue::assertPushed(AdvanceReviewLoopJob::class);

    loopCaseReviewTask(TaskStatus::Failed);
    $this->travel(1)->minutes();
    app(ReviewLoop::class)->personActed(LOOP_CASE_URL, advances: false);

    expect(app(ReviewLoop::class)->advance(LOOP_CASE_URL))->toBe('review')
        ->and($reviews())->toBe(1);
});

it('writes one check run for a head, updates it, and writes none for a head nobody reviewed', function (): void {
    useGitHubAppKey();
    $this->patched = 200;
    Http::fake([...gitHubTokenFake(),
        'api.github.com/repos/acme/app/check-runs' => fn () => Http::response(['id' => 77]),
        'api.github.com/repos/acme/app/check-runs/*' => fn () => Http::response([], $this->patched),
    ]);
    $job = fn () => app()->call([new UpdateReviewCheckJob(LOOP_CASE_URL), 'handle']);
    $queued = fn (): int => Queue::pushed(UpdateReviewCheckJob::class)->count();
    $changed = function () use ($queued): int {
        Cache::lock('laravel_unique_job:' . UpdateReviewCheckJob::class . ':' . LOOP_CASE_URL)->forceRelease();
        UpdateReviewCheckJob::dispatchWhenChanged(loopCaseRow());

        return $queued();
    };
    $sent = fn (string $method, string $path, array $body) => Http::assertSent(fn ($request): bool => $request->method() === $method && str_ends_with($request->url(), $path) && array_intersect_key($request->data(), $body) == $body);
    loopCaseRow()->update(['ci_status' => 'passing']);
    $this->review->update(['deep_review' => ['status' => 'failed']]);

    expect($changed())->toBe(1);
    $job();
    $sent('POST', '/check-runs', ['name' => 'Yak check', 'head_sha' => LOOP_CASE_SHA, 'conclusion' => 'neutral']);
    expect($changed())->toBe(1);

    // Only the conclusion changes.
    $this->review->update(['deep_review' => null]);
    expect($changed())->toBe(2);
    $job();
    $sent('PATCH', '/check-runs/77', ['conclusion' => 'success']);

    addressFinding($this->review, 'must_fix');
    $job();
    $sent('PATCH', '/check-runs/77', ['name' => 'Yak check', 'status' => 'in_progress']);

    $this->patched = 422;
    loopCaseRow()->update(['review_stopped_for' => 'rounds', 'review_rounds' => 8]);
    $job();
    Http::assertSentCount(6);

    // A head nobody reviewed has no check, also when the loop stopped, and no head none at all.
    loopCaseRow()->update(['pull_request_head_sha' => str_repeat('b', 40)]);
    expect($changed())->toBe(2);
    $job();
    loopCaseRow()->update(['pull_request_head_sha' => null]);
    expect($changed())->toBe(2);
    Http::assertSentCount(6);
});

it('takes over the check run the deep review of this head made', function (): void {
    useGitHubAppKey();
    Http::fake([...gitHubTokenFake(), 'api.github.com/repos/acme/app/check-runs/88' => Http::response([])]);
    loopCaseReviewTask(TaskStatus::Success, ['context' => json_encode(['head_sha' => LOOP_CASE_SHA, 'review_check_run_id' => 88])]);
    loopCaseReviewTask(TaskStatus::Success, ['context' => json_encode(['head_sha' => 'other', 'review_check_run_id' => 99])]);

    app()->call([new UpdateReviewCheckJob(LOOP_CASE_URL), 'handle']);

    Http::assertSent(fn ($request): bool => $request->method() === 'PATCH' && str_ends_with($request->url(), '/check-runs/88'));
});
