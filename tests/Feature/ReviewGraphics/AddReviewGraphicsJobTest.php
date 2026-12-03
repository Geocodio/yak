<?php

use App\Channels\GitHub\AppService as GitHubAppService;
use App\DataTransferObjects\PullRequestRiskReport;
use App\Jobs\AddReviewGraphicsJob;
use App\Jobs\FinishFirstReviewStatusJob;
use App\Models\PrReview;
use App\Models\PrReviewComment;
use App\Models\Repository;
use App\Models\YakTask;
use App\Services\DeepReview\FirstReviewStatus;
use App\Services\PullRequestDescription\ImageRenderer;
use App\Services\PullRequestDescription\RiskReporter;
use App\Services\ReviewGraphics\FindingsTable;
use App\Services\ReviewGraphics\ReviewBodyComposer;
use App\Services\ReviewGraphics\ReviewItem;
use App\Support\ReviewWording;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;

const GRAPHICS_JOB_PULL_URL = 'https://github.com/acme/web/pull/7';
const GRAPHICS_JOB_VERDICT = '**1 problem blocks this merge.** 1 more should be fixed. The details are inline below, and each proven one shows how it was checked.';
const GRAPHICS_JOB_RUNNING = '**First pass done. A deeper review is still running** because the change is large. It checks its findings by running code, so it can take ten minutes or more.';

/** Writes a small PNG for every render and records it, or throws for the compositions it is told to fail. */
class ReviewGraphicsJobRenderer extends ImageRenderer
{
    /** @var list<string> */
    public array $compositions = [];

    /** @var list<string> */
    public array $failing = [];

    public function __construct()
    {
        parent::__construct(base_path('video'));
    }

    public function render(string $composition, array $props, array $stagedFiles = []): string
    {
        if (in_array($composition, $this->failing, true)) {
            throw new RuntimeException('the render timed out');
        }

        $this->compositions[] = $composition;
        $path = tempnam(sys_get_temp_dir(), 'review-graphics');
        file_put_contents($path, "\x89PNG\r\n\x1a\nbytes");

        return $path;
    }
}

/**
 * A plain repository, a review task and a stored first review with two located findings, the first with an
 * inline comment. GitHub answers with an open pull request and records each review edit.
 *
 * @param  array<string, mixed>  $state  overrides of the stored `graphics.first`
 * @param  array<string, mixed>|null  $deepReview
 * @return array{review: PrReview, renderer: ReviewGraphicsJobRenderer, edits: ArrayObject<int, array<int, mixed>>, github: MockInterface}
 */
function graphicsJobSetup(array $state = [], ?array $deepReview = null, string $style = 'plain', string $pullRequestState = 'open', bool $editWorks = true): array
{
    config()->set('yak.channels.github.installation_id', 12345);
    Storage::fake('artifacts');
    Repository::factory()->create(['slug' => 'acme/web', 'github_full_name' => 'acme/web', 'pr_review_comment_style' => $style]);
    $task = YakTask::factory()->create(['repo' => 'acme/web', 'pr_url' => GRAPHICS_JOB_PULL_URL]);

    $parts = ['before' => '', 'verdict' => GRAPHICS_JOB_VERDICT, 'table' => '', 'after' => 'The rest of the review.'];
    $items = [
        ['file' => 'app/Foo.php', 'line' => 12, 'kind' => 'blocks', 'comment_id' => 7101],
        ['file' => 'app/Foo.php', 'line' => 13, 'kind' => 'should_fix', 'comment_id' => null],
    ];
    $first = array_replace([
        'github_review_id' => 7001, 'is_final' => true, 'status_line' => '', 'parts' => $parts,
        'counts' => ['blocking' => 1, 'should_fix' => 1, 'questions' => 0, 'nits' => 0],
        'has_inline_comments' => true, 'items' => $items,
        'details' => ['proof' => null, 'earlier' => null, 'checked_by' => null],
        'commit' => 'a1b2c3d4e5f6', 'yak_opened' => true, 'applied' => null,
    ], $state);
    if (($first['is_final'] ?? false) === true && $first['parts']['table'] === '') {
        $first['parts']['table'] = FindingsTable::text(array_map(ReviewItem::fromArray(...), $first['items']), GRAPHICS_JOB_PULL_URL);
    }

    $review = PrReview::factory()->create([
        'yak_task_id' => $task->id, 'repo' => 'acme/web', 'pr_number' => 7, 'pr_url' => GRAPHICS_JOB_PULL_URL,
        'github_review_id' => 7001, 'deep_review' => $deepReview, 'graphics' => ['first' => $first],
    ]);

    $renderer = new ReviewGraphicsJobRenderer;
    app()->instance(ImageRenderer::class, $renderer);

    $edits = new ArrayObject;
    $github = mock(GitHubAppService::class);
    $github->shouldReceive('getPullRequestOrFail')->andReturn(['state' => $pullRequestState])->byDefault();
    $github->shouldReceive('listPullRequestFilesOrFail')->andReturn(array_map(
        fn (int $number): array => ['filename' => "app/File{$number}.php", 'additions' => 4, 'deletions' => 1],
        range(1, 9),
    ))->byDefault();
    $github->shouldReceive('updatePullRequestReview')->andReturnUsing(function (...$arguments) use ($edits, $editWorks): bool {
        $edits[] = $arguments;

        return $editWorks;
    })->byDefault();
    app()->instance(GitHubAppService::class, $github);

    return ['review' => $review, 'renderer' => $renderer, 'edits' => $edits, 'github' => $github];
}

function graphicsJobRun(PrReview $review, string $which = 'first', int $attempt = 1): AddReviewGraphicsJob
{
    $job = (new AddReviewGraphicsJob($review->id, $which))->withFakeQueueInteractions();
    $job->job->attempts = $attempt;
    app()->call([$job, 'handle']);

    return $job;
}

function graphicsJobProfiledRisk(): void
{
    $reporter = mock(RiskReporter::class);
    $reporter->shouldReceive('report')->andReturn(PullRequestRiskReport::profiled('high', 9, [['level' => 'high', 'files' => 2, 'lines' => 10], ['level' => 'none', 'files' => 7, 'lines' => 35]], [
        ['name' => 'Billing', 'level' => 'high', 'additions' => 8, 'deletions' => 2, 'files' => ['app/File1.php', 'app/File2.php']],
    ]));
    app()->instance(RiskReporter::class, $reporter);
}

it('adds the card and the pills to a final first review in one edit', function () {
    $setup = graphicsJobSetup();

    graphicsJobRun($setup['review'])->assertNotReleased();

    $review = $setup['review']->fresh();
    $applied = $review->graphics['first']['applied'];

    expect($setup['edits'])->toHaveCount(1)
        ->and($setup['edits'][0])->toBe([12345, 'acme/web', 7, 7001, ReviewBodyComposer::compose($review, 'first')])
        ->and($setup['edits'][0][4])->toStartWith('<picture>')
        ->toContain('alt="1 problem blocks this merge. 1 blocks merge, 1 should fix. Commit a1b2c3d."')
        ->toContain("\n\n1 more thing should be fixed.")
        ->toContain('<a href="' . GRAPHICS_JOB_PULL_URL . '#discussion_r7101"><img src="')
        ->toContain('<a href="https://github.com/acme/web/blob/a1b2c3d4e5f6/app/Foo.php#L13">')
        ->toEndWith('The rest of the review.')
        ->not->toContain('**1 problem blocks this merge.**')
        ->and($applied['card'])->not->toBeNull()
        ->and($applied['pills'])->toBeTrue()
        ->and($applied['maps'])->toBe([])
        ->and($setup['renderer']->compositions)->toBe(['PrVerdictCard', 'PrVerdictCard', 'PrLinePill', 'PrLinePill']);
});

it('keeps everything the posted text review had', function () {
    $setup = graphicsJobSetup();
    $posted = ReviewBodyComposer::compose($setup['review'], 'first');

    graphicsJobRun($setup['review']);

    $edited = $setup['edits'][0][4];

    expect($posted)->toBe(GRAPHICS_JOB_VERDICT . "\n\n" . $setup['review']->graphics['first']['parts']['table'] . "\n\nThe rest of the review.")
        ->and($edited)->toEndWith("\n\nThe rest of the review.")
        ->and(substr_count($edited, '<a href='))->toBe(2);
});

it('makes no GitHub call when the review should be left alone', function (Closure $arrange) {
    $setup = graphicsJobSetup();
    $setup['github']->shouldNotReceive('updatePullRequestReview');
    $missingId = $arrange($setup);
    $reviewId = is_int($missingId) ? $missingId : $setup['review']->id;

    app()->call([new AddReviewGraphicsJob($reviewId, 'first'), 'handle']);

    expect($setup['edits'])->toHaveCount(0);
})->with([
    'the row is gone' => [fn (array $setup): int => $setup['review']->id + 1000],
    'it stored no graphics' => [fn (array $setup) => $setup['review']->update(['graphics' => null])],
    'the style is labels' => [fn (array $setup) => Repository::where('slug', 'acme/web')->update(['pr_review_comment_style' => 'labels'])],
    'it was dismissed' => [fn (array $setup) => $setup['review']->update(['dismissed_at' => now()])],
    'a newer review replaced it' => [fn (array $setup) => PrReview::factory()->create(['repo' => 'acme/web', 'pr_number' => 7])],
    'the pull request closed' => [fn (array $setup) => $setup['github']->shouldReceive('getPullRequestOrFail')->andReturn(['state' => 'closed'])],
]);

it('still adds the pills when the card cannot be drawn', function () {
    $setup = graphicsJobSetup();
    $setup['renderer']->failing = ['PrVerdictCard'];

    graphicsJobRun($setup['review']);

    expect($setup['edits'])->toHaveCount(1)
        ->and($setup['edits'][0][4])->toStartWith(GRAPHICS_JOB_VERDICT . "\n\n| File | Findings |")
        ->toContain('#discussion_r7101"><img')
        ->and($setup['review']->fresh()->graphics['first']['applied']['card'])->toBeNull();
});

it('keeps the text table with links to the inline comments when a pill cannot be drawn', function () {
    $setup = graphicsJobSetup();
    $setup['renderer']->failing = ['PrLinePill'];

    graphicsJobRun($setup['review'], attempt: 6)->assertNotReleased();

    expect($setup['edits'][0][4])->toContain('[L12](' . GRAPHICS_JOB_PULL_URL . '#discussion_r7101) blocks merge')
        ->not->toContain('<sub>Red blocks the merge');
});

it('puts the card in at once and lets only the pills wait', function () {
    $setup = graphicsJobSetup();
    $setup['renderer']->failing = ['PrLinePill'];

    graphicsJobRun($setup['review'])->assertReleased(30);

    expect($setup['edits'])->toHaveCount(1)
        ->and($setup['edits'][0][4])->toStartWith('<picture>')
        ->toContain('[L12](' . GRAPHICS_JOB_PULL_URL . '#discussion_r7101) blocks merge')
        ->not->toContain('<sub>Red blocks the merge');

    graphicsJobRun($setup['review'], attempt: 2)->assertReleased(60);

    expect($setup['edits'])->toHaveCount(1);

    $setup['renderer']->failing = [];
    graphicsJobRun($setup['review'], attempt: 3)->assertNotReleased();

    expect($setup['edits'])->toHaveCount(2)
        ->and($setup['edits'][1][4])->toStartWith('<picture>')
        ->toContain('<sub>Red blocks the merge')
        ->and($setup['review']->fresh()->graphics['first']['applied']['pills'])->toBeTrue();

    graphicsJobRun($setup['review'], attempt: 4)->assertNotReleased();

    expect($setup['edits'])->toHaveCount(2);
});

it('keeps the text table for good and never waits when a pill label cannot be served', function () {
    $setup = graphicsJobSetup(['items' => [
        ['file' => 'app/Foo.php', 'line' => 12, 'kind' => 'blocks', 'comment_id' => 7101],
        ['file' => 'app/Foo.php', 'line' => 1000000, 'kind' => 'should_fix', 'comment_id' => null],
    ]]);

    graphicsJobRun($setup['review'])->assertNotReleased();

    expect($setup['edits'])->toHaveCount(1)
        ->and($setup['edits'][0][4])->toStartWith('<picture>')
        ->toContain('[L1000000](')
        ->and($setup['renderer']->compositions)->not->toContain('PrLinePill');
});

it('makes no GitHub call when nothing could be drawn and no link changed', function () {
    $setup = graphicsJobSetup(['items' => [
        ['file' => 'app/Foo.php', 'line' => 12, 'kind' => 'blocks', 'comment_id' => null],
        ['file' => 'app/Foo.php', 'line' => 13, 'kind' => 'should_fix', 'comment_id' => null],
    ], 'has_inline_comments' => false]);
    $setup['renderer']->failing = ['PrVerdictCard', 'PrLinePill'];

    graphicsJobRun($setup['review'], attempt: 6)->assertNotReleased();

    expect($setup['edits'])->toHaveCount(0)
        ->and($setup['review']->fresh()->graphics['first']['applied'])->toBeNull();
});

it('waits once for the inline comment ids, then keeps the links it has', function () {
    $setup = graphicsJobSetup(['items' => [
        ['file' => 'app/Foo.php', 'line' => 12, 'kind' => 'blocks', 'comment_id' => null],
        ['file' => 'app/Foo.php', 'line' => 13, 'kind' => 'should_fix', 'comment_id' => null],
    ]]);

    graphicsJobRun($setup['review'])->assertReleased(20);

    expect($setup['edits'])->toHaveCount(0);

    graphicsJobRun($setup['review'], attempt: 2)->assertNotReleased();

    expect($setup['edits'])->toHaveCount(1)
        ->and($setup['edits'][0][4])->toContain('<a href="https://github.com/acme/web/blob/a1b2c3d4e5f6/app/Foo.php#L12"><img')
        ->not->toContain('discussion_r');
});

it('keeps its one wait for the comment ids when a busy lock released it first', function () {
    $setup = graphicsJobSetup(['items' => [
        ['file' => 'app/Foo.php', 'line' => 12, 'kind' => 'blocks', 'comment_id' => null],
        ['file' => 'app/Foo.php', 'line' => 13, 'kind' => 'should_fix', 'comment_id' => null],
    ]]);
    $cache = app('cache');
    graphicsJobBusyLock();

    graphicsJobRun($setup['review'])->assertReleased(30);

    Cache::swap($cache);

    graphicsJobRun($setup['review'], attempt: 2)->assertReleased(20);
    graphicsJobRun($setup['review'], attempt: 3)->assertNotReleased();

    expect($setup['edits'])->toHaveCount(1);
});

it('reads the inline comment ids again from the stored comments', function () {
    $setup = graphicsJobSetup(['items' => [
        ['file' => 'app/Foo.php', 'line' => 12, 'kind' => 'blocks', 'comment_id' => null],
        ['file' => 'app/Foo.php', 'line' => 13, 'kind' => 'should_fix', 'comment_id' => null],
    ]]);
    PrReviewComment::factory()->create(['pr_review_id' => $setup['review']->id, 'github_comment_id' => 8123, 'file_path' => 'app/Foo.php', 'line_number' => 13, 'severity' => 'should_fix']);

    graphicsJobRun($setup['review'])->assertNotReleased();

    expect(array_column($setup['review']->fresh()->graphics['first']['items'], 'comment_id'))->toBe([null, 8123])
        ->and($setup['edits'][0][4])->toContain('<a href="' . GRAPHICS_JOB_PULL_URL . '#discussion_r8123">');
});

it('gives two findings on the same line the comments of their own kind', function () {
    $setup = graphicsJobSetup(['items' => [
        ['file' => 'app/Foo.php', 'line' => 12, 'kind' => 'blocks', 'comment_id' => null],
        ['file' => 'app/Foo.php', 'line' => 12, 'kind' => 'nit', 'comment_id' => null],
        ['file' => 'app/Foo.php', 'line' => 12, 'kind' => 'question', 'comment_id' => null],
    ]]);
    PrReviewComment::factory()->create(['pr_review_id' => $setup['review']->id, 'github_comment_id' => 8001, 'file_path' => 'app/Foo.php', 'line_number' => 12, 'severity' => 'consider']);
    PrReviewComment::factory()->create(['pr_review_id' => $setup['review']->id, 'github_comment_id' => 8002, 'file_path' => 'app/Foo.php', 'line_number' => 12, 'severity' => 'must_fix']);
    PrReviewComment::factory()->create(['pr_review_id' => $setup['review']->id, 'github_comment_id' => 8003, 'file_path' => 'app/Foo.php', 'line_number' => 12, 'severity' => 'must_fix', 'proof_status' => 'unproven']);
    PrReviewComment::factory()->create(['pr_review_id' => $setup['review']->id, 'github_comment_id' => 8004, 'file_path' => 'app/Foo.php', 'line_number' => 12, 'severity' => 'must_fix']);

    graphicsJobRun($setup['review']);

    expect(array_column($setup['review']->fresh()->graphics['first']['items'], 'comment_id'))->toBe([8002, 8001, 8003]);
});

it('stores applied only after GitHub took the new body', function () {
    $setup = graphicsJobSetup();
    $appliedDuringEdit = 'unset';
    $setup['github']->shouldReceive('updatePullRequestReview')->andReturnUsing(function () use ($setup, &$appliedDuringEdit): bool {
        $appliedDuringEdit = PrReview::find($setup['review']->id)->graphics['first']['applied'];

        return true;
    });

    graphicsJobRun($setup['review']);

    expect($appliedDuringEdit)->toBeNull()
        ->and($setup['review']->fresh()->graphics['first']['applied']['pills'])->toBeTrue();
});

it('tries again later when the pull request cannot be read, and the last attempt ends quietly', function () {
    $setup = graphicsJobSetup();
    $setup['github']->shouldReceive('getPullRequestOrFail')->andThrow(new RuntimeException('GitHub answered 502'));

    graphicsJobRun($setup['review'])->assertReleased(30);
    graphicsJobRun($setup['review'], attempt: 6)->assertNotReleased();

    expect($setup['edits'])->toHaveCount(0)
        ->and($setup['review']->fresh()->graphics['first']['applied'])->toBeNull();
});

it('ends without a retry when the pull request is gone', function () {
    $setup = graphicsJobSetup();
    $setup['github']->shouldReceive('getPullRequestOrFail')->andReturnNull();

    graphicsJobRun($setup['review'])->assertNotReleased();

    expect($setup['edits'])->toHaveCount(0);
});

it('makes no second edit when it runs again after a success', function () {
    $setup = graphicsJobSetup();

    graphicsJobRun($setup['review']);
    graphicsJobRun($setup['review']);

    expect($setup['edits'])->toHaveCount(1)
        ->and($setup['renderer']->compositions)->toHaveCount(4);
});

it('tries again later when GitHub refuses the edit, and the last attempt ends quietly', function () {
    $setup = graphicsJobSetup(editWorks: false);

    graphicsJobRun($setup['review'])->assertReleased(30);

    expect($setup['edits'])->toHaveCount(1)
        ->and($setup['review']->fresh()->graphics['first']['applied'])->toBeNull();

    graphicsJobRun($setup['review'], attempt: 6)->assertNotReleased();

    expect($setup['edits'])->toHaveCount(2)
        ->and($setup['review']->fresh()->graphics['first']['applied'])->toBeNull();
});

it('adds the graphics on a later attempt after GitHub refused the edit once', function () {
    $setup = graphicsJobSetup();
    $answers = [false, true];
    $setup['github']->shouldReceive('updatePullRequestReview')->andReturnUsing(function (...$arguments) use ($setup, &$answers): bool {
        $setup['edits'][] = $arguments;

        return array_shift($answers);
    });

    graphicsJobRun($setup['review'])->assertReleased(30);
    graphicsJobRun($setup['review'], attempt: 2)->assertNotReleased();

    expect($setup['edits'])->toHaveCount(2)
        ->and($setup['review']->fresh()->graphics['first']['applied']['pills'])->toBeTrue();
});

it('adds the deep review graphics to the deep review', function () {
    $setup = graphicsJobSetup();
    $setup['github']->shouldNotReceive('listPullRequestFilesOrFail');
    $graphics = $setup['review']->graphics;
    $setup['review']->update(['graphics' => [...$graphics, 'deep' => [...$graphics['first'], 'github_review_id' => 7002, 'yak_opened' => false]]]);

    graphicsJobRun($setup['review'], 'deep');

    expect($setup['edits'])->toHaveCount(1)
        ->and($setup['edits'][0][3])->toBe(7002)
        ->and($setup['edits'][0][4])->toStartWith('<picture>')
        ->and($setup['review']->fresh()->graphics['deep']['applied']['maps'])->toBe([]);
});

it('draws both maps on the first review of a pull request Yak did not open', function () {
    graphicsJobProfiledRisk();
    $setup = graphicsJobSetup(['yak_opened' => false]);

    graphicsJobRun($setup['review']);

    $maps = $setup['review']->fresh()->graphics['first']['applied']['maps'];

    expect(array_column($maps, 'alt'))->toBe(['High risk: 2 of 9 files need a careful look', '9 files changed, 36 lines added and 9 removed'])
        ->and($setup['edits'][0][4])->toContain('</picture>&emsp;<picture>')
        ->toEndWith("\n\nThe rest of the review.")
        ->and($setup['renderer']->compositions)->toContain('PrRiskMap')->toContain('PrFilesMap');
});

it('draws one map tile when only one map exists', function () {
    $setup = graphicsJobSetup(['yak_opened' => false]);

    graphicsJobRun($setup['review']);

    $maps = $setup['review']->fresh()->graphics['first']['applied']['maps'];

    expect($maps)->toHaveCount(1)
        ->and($maps[0]['alt'])->toBe('9 files changed, 36 lines added and 9 removed')
        ->and($setup['edits'][0][4])->not->toContain('&emsp;');
});

it('adds no maps row when no map exists', function () {
    $setup = graphicsJobSetup(['yak_opened' => false]);
    $setup['github']->shouldReceive('listPullRequestFilesOrFail')->andReturn([['filename' => 'app/Foo.php', 'additions' => 1, 'deletions' => 0]]);

    graphicsJobRun($setup['review']);

    expect($setup['review']->fresh()->graphics['first']['applied']['maps'])->toBe([])
        ->and($setup['renderer']->compositions)->not->toContain('PrFilesMap');
});

it('draws no maps on a pull request Yak opened', function () {
    $setup = graphicsJobSetup(['yak_opened' => true]);
    $setup['github']->shouldNotReceive('listPullRequestFilesOrFail');

    graphicsJobRun($setup['review']);

    expect($setup['review']->fresh()->graphics['first']['applied']['maps'])->toBe([]);
});

it('adds only the maps to a first review that a deeper review follows', function () {
    $setup = graphicsJobSetup(['is_final' => false, 'status_line' => GRAPHICS_JOB_RUNNING, 'yak_opened' => false], ['status' => 'running', 'fast' => []]);

    graphicsJobRun($setup['review']);

    expect($setup['edits'])->toHaveCount(1)
        ->and($setup['edits'][0][4])->toStartWith(GRAPHICS_JOB_RUNNING . "\n\n<picture>")
        ->toContain("</picture>\n\n" . GRAPHICS_JOB_VERDICT . "\n\nThe rest of the review.")
        ->not->toContain('| File | Findings |')
        ->and($setup['renderer']->compositions)->toBe(['PrFilesMap', 'PrFilesMap']);
});

it('ends with the final status line and the graphics in both orders of the two edits', function (string $order, string $state) {
    $setup = graphicsJobSetup(['is_final' => false, 'status_line' => GRAPHICS_JOB_RUNNING, 'yak_opened' => false], ['status' => $state === 'failed' ? 'failed' : 'running', 'fast' => []]);
    $repository = Repository::where('slug', 'acme/web')->sole();
    $finish = fn () => app(FirstReviewStatus::class)->finish($setup['review'], $repository, $state);

    if ($order === 'status first') {
        $finish();
        graphicsJobRun($setup['review']);
    } else {
        graphicsJobRun($setup['review']);
        $finish();
    }

    $last = $setup['edits'][count($setup['edits']) - 1][4];

    expect($last)->toStartWith(ReviewWording::statusLine($state, 'plain') . "\n\n")
        ->toContain('alt="9 files changed, 36 lines added and 9 removed"')
        ->toEndWith('The rest of the review.')
        ->and(str_contains($last, 'alt="1 problem blocks this merge.'))->toBe($state === 'failed');
})->with([
    'status first' => ['status first'],
    'graphics first' => ['graphics first'],
])->with(['posted', 'failed']);

it('queues the graphics of the first review once its deeper review failed', function (string $state, int $times) {
    $setup = graphicsJobSetup(['is_final' => false, 'status_line' => GRAPHICS_JOB_RUNNING], ['status' => $state === 'failed' ? 'failed' : 'running', 'fast' => []]);
    Queue::fake([AddReviewGraphicsJob::class]);

    app(FirstReviewStatus::class)->finish($setup['review'], Repository::where('slug', 'acme/web')->sole(), $state);

    Queue::assertPushedTimes(AddReviewGraphicsJob::class, $times);
    expect($setup['edits'])->toHaveCount(1);
})->with([
    'failed' => ['failed', 1],
    'posted' => ['posted', 0],
]);

/** Makes the review's body lock busy: every wait for it times out. */
function graphicsJobBusyLock(): void
{
    $manager = app('cache');
    $lock = Mockery::mock(Lock::class);
    $lock->shouldReceive('block')->andThrow(new LockTimeoutException);
    Cache::shouldReceive('lock')->with(Mockery::pattern('/^review-body:\\d+$/'), ReviewBodyComposer::LOCK_SECONDS)->andReturn($lock);
    // Everything else, such as the unique lock of a queued job, still reaches the real cache.
    Cache::shouldReceive('driver')->andReturnUsing(fn (...$arguments) => $manager->driver(...$arguments));
    Cache::shouldReceive('store')->andReturnUsing(fn (...$arguments) => $manager->store(...$arguments));
}

it('queues a retry of the status-line edit when the graphics edit holds the lock, and never throws', function () {
    $setup = graphicsJobSetup(['is_final' => false, 'status_line' => GRAPHICS_JOB_RUNNING], ['status' => 'running', 'fast' => []]);
    Queue::fake([FinishFirstReviewStatusJob::class]);
    graphicsJobBusyLock();

    app(FirstReviewStatus::class)->finish($setup['review'], Repository::where('slug', 'acme/web')->sole(), 'posted');

    expect($setup['edits'])->toHaveCount(0)
        ->and($setup['review']->fresh()->deep_review['fast'])->toBe([]);
    Queue::assertPushed(FinishFirstReviewStatusJob::class, fn (FinishFirstReviewStatusJob $job): bool => $job->prReviewId === $setup['review']->id && $job->state === 'posted' && $job->delay !== null);
});

it('makes the status-line edit in the retry once the lock is free', function (string $state) {
    $setup = graphicsJobSetup(['is_final' => false, 'status_line' => GRAPHICS_JOB_RUNNING], ['status' => $state === 'failed' ? 'failed' : 'running', 'fast' => []]);
    Queue::fake([AddReviewGraphicsJob::class]);

    app()->call([new FinishFirstReviewStatusJob($setup['review']->id, $state), 'handle']);

    expect($setup['edits'])->toHaveCount(1)
        ->and($setup['edits'][0][4])->toStartWith(ReviewWording::statusLine($state, 'plain') . "\n\n")
        ->and($setup['review']->fresh()->deep_review['fast']['status_line'])->toBe($state);
    Queue::assertPushedTimes(AddReviewGraphicsJob::class, $state === 'failed' ? 1 : 0);
})->with(['posted', 'failed']);

it('makes no GitHub call in a retry whose state is already written', function () {
    $setup = graphicsJobSetup(['is_final' => false, 'status_line' => GRAPHICS_JOB_RUNNING], ['status' => 'running', 'fast' => ['status_line' => 'posted']]);
    $setup['github']->shouldNotReceive('updatePullRequestReview');

    app()->call([new FinishFirstReviewStatusJob($setup['review']->id, 'posted'), 'handle']);

    expect($setup['edits'])->toHaveCount(0);
});

it('throws in the retry while the lock stays busy, so the queue runs it again', function () {
    $setup = graphicsJobSetup(['is_final' => false, 'status_line' => GRAPHICS_JOB_RUNNING], ['status' => 'running', 'fast' => []]);
    graphicsJobBusyLock();

    expect(fn () => app()->call([new FinishFirstReviewStatusJob($setup['review']->id, 'posted'), 'handle']))->toThrow(LockTimeoutException::class)
        ->and($setup['edits'])->toHaveCount(0);
});

it('edits the status line of a review without graphics without the lock', function () {
    $setup = graphicsJobSetup();
    $setup['review']->update(['graphics' => null, 'deep_review' => ['status' => 'done', 'fast' => ['body' => 'The first review.']]]);
    $lock = ReviewBodyComposer::lock($setup['review']->id);
    expect($lock->get())->toBeTrue();

    try {
        app(FirstReviewStatus::class)->finish($setup['review'], Repository::where('slug', 'acme/web')->sole(), 'posted');
    } finally {
        $lock->release();
    }

    expect($setup['edits'])->toHaveCount(1)
        ->and($setup['edits'][0][4])->toBe(ReviewWording::statusLine('posted', 'plain') . "\n\nThe first review.");
});

it('tries again later when the status-line edit holds the lock', function () {
    $setup = graphicsJobSetup();
    graphicsJobBusyLock();

    graphicsJobRun($setup['review'])->assertReleased(30);

    expect($setup['edits'])->toHaveCount(0);
});

it('queues a retry of the status-line edit when GitHub refuses it, and adds no graphics yet', function () {
    $setup = graphicsJobSetup(['is_final' => false, 'status_line' => GRAPHICS_JOB_RUNNING], ['status' => 'failed', 'fast' => []], editWorks: false);
    Queue::fake([FinishFirstReviewStatusJob::class, AddReviewGraphicsJob::class]);

    app(FirstReviewStatus::class)->finish($setup['review'], Repository::where('slug', 'acme/web')->sole(), 'failed');

    expect($setup['edits'])->toHaveCount(1)
        ->and($setup['review']->fresh()->deep_review['fast'])->toBe([]);
    Queue::assertPushed(FinishFirstReviewStatusJob::class, fn (FinishFirstReviewStatusJob $job): bool => $job->state === 'failed');
    Queue::assertNotPushed(AddReviewGraphicsJob::class);
});

it('releases the status-line retry when GitHub refuses the edit, and the last attempt ends quietly', function () {
    $setup = graphicsJobSetup(['is_final' => false, 'status_line' => GRAPHICS_JOB_RUNNING], ['status' => 'running', 'fast' => []], editWorks: false);

    $job = (new FinishFirstReviewStatusJob($setup['review']->id, 'posted'))->withFakeQueueInteractions();
    app()->call([$job, 'handle']);
    $job->assertReleased(30);

    $last = (new FinishFirstReviewStatusJob($setup['review']->id, 'posted'))->withFakeQueueInteractions();
    $last->job->attempts = 5;
    app()->call([$last, 'handle']);
    $last->assertNotReleased();

    expect($setup['edits'])->toHaveCount(2);
});

it('writes the failed status line with the graphics even when the status edit never reached GitHub', function () {
    $setup = graphicsJobSetup(['is_final' => false, 'status_line' => GRAPHICS_JOB_RUNNING], ['status' => 'failed', 'fast' => []]);

    graphicsJobRun($setup['review']);

    expect($setup['edits'][0][4])->toStartWith(ReviewWording::statusLine('failed', 'plain') . "\n\n<picture>")
        ->not->toContain('still running');
});

it('stores the deep review state it was handed when the row has none yet', function () {
    $setup = graphicsJobSetup();
    $deep = [...$setup['review']->graphics['first'], 'github_review_id' => 7002];

    $job = (new AddReviewGraphicsJob($setup['review']->id, 'deep', $deep))->withFakeQueueInteractions();
    app()->call([$job, 'handle']);

    $stored = $setup['review']->fresh()->graphics;

    expect($stored)->toHaveKeys(['first', 'deep'])
        ->and($stored['deep']['github_review_id'])->toBe(7002)
        ->and($stored['deep']['applied']['pills'])->toBeTrue()
        ->and($setup['edits'][0][3])->toBe(7002);
});

it('keeps the stored deep review state over the one it was handed', function () {
    $setup = graphicsJobSetup();
    $graphics = $setup['review']->graphics;
    $setup['review']->update(['graphics' => [...$graphics, 'deep' => [...$graphics['first'], 'github_review_id' => 7002]]]);

    $job = (new AddReviewGraphicsJob($setup['review']->id, 'deep', [...$graphics['first'], 'github_review_id' => 9999]))->withFakeQueueInteractions();
    app()->call([$job, 'handle']);

    expect($setup['edits'][0][3])->toBe(7002);
});

it('ends the status retry quietly on its last attempt and queues the graphics after a failed deep review', function (bool $busyLock) {
    $setup = graphicsJobSetup(['is_final' => false, 'status_line' => GRAPHICS_JOB_RUNNING], ['status' => 'failed', 'fast' => []], editWorks: false);
    Queue::fake([AddReviewGraphicsJob::class]);
    if ($busyLock) {
        graphicsJobBusyLock();
    }

    $job = (new FinishFirstReviewStatusJob($setup['review']->id, 'failed'))->withFakeQueueInteractions();
    $job->job->attempts = 5;
    app()->call([$job, 'handle']);

    $job->assertNotReleased();
    $job->assertNotFailed();
    Queue::assertPushed(AddReviewGraphicsJob::class, fn (AddReviewGraphicsJob $graphicsJob): bool => $graphicsJob->which === 'first');
    expect($setup['edits'])->toHaveCount($busyLock ? 0 : 1);
})->with([
    'refused edit' => [false],
    'busy lock' => [true],
]);
