<?php

use App\Channels\GitHub\AppService as GitHubAppService;
use App\DataTransferObjects\PullRequestRiskReport;
use App\Jobs\AddReviewGraphicsJob;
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
    $github->shouldReceive('getPullRequest')->andReturn(['state' => $pullRequestState])->byDefault();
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
    'the pull request closed' => [fn (array $setup) => $setup['github']->shouldReceive('getPullRequest')->andReturn(['state' => 'closed'])],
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

    graphicsJobRun($setup['review']);

    expect($setup['edits'][0][4])->toContain('[L12](' . GRAPHICS_JOB_PULL_URL . '#discussion_r7101) blocks merge')
        ->not->toContain('<sub>Red blocks the merge');
});

it('makes no GitHub call when nothing could be drawn and no link changed', function () {
    $setup = graphicsJobSetup(['items' => [
        ['file' => 'app/Foo.php', 'line' => 12, 'kind' => 'blocks', 'comment_id' => null],
        ['file' => 'app/Foo.php', 'line' => 13, 'kind' => 'should_fix', 'comment_id' => null],
    ], 'has_inline_comments' => false]);
    $setup['renderer']->failing = ['PrVerdictCard', 'PrLinePill'];

    graphicsJobRun($setup['review']);

    expect($setup['edits'])->toHaveCount(0)
        ->and($setup['review']->fresh()->graphics['first']['applied'])->toBeNull();
});

it('waits once for the inline comment ids, then keeps the links it has', function () {
    $setup = graphicsJobSetup(['items' => [
        ['file' => 'app/Foo.php', 'line' => 12, 'kind' => 'blocks', 'comment_id' => null],
        ['file' => 'app/Foo.php', 'line' => 13, 'kind' => 'should_fix', 'comment_id' => null],
    ]]);
    $setup['renderer']->failing = ['PrLinePill'];

    graphicsJobRun($setup['review'])->assertReleased(20);

    expect($setup['edits'])->toHaveCount(0);

    graphicsJobRun($setup['review'], attempt: 2)->assertNotReleased();

    expect($setup['edits'])->toHaveCount(1)
        ->and($setup['edits'][0][4])->toContain('[L12](' . GRAPHICS_JOB_PULL_URL . '/files#diff-' . hash('sha256', 'app/Foo.php') . 'R12) blocks merge');
});

it('reads the inline comment ids again from the stored comments', function () {
    $setup = graphicsJobSetup(['items' => [
        ['file' => 'app/Foo.php', 'line' => 12, 'kind' => 'blocks', 'comment_id' => null],
        ['file' => 'app/Foo.php', 'line' => 13, 'kind' => 'should_fix', 'comment_id' => null],
    ]]);
    PrReviewComment::factory()->create(['pr_review_id' => $setup['review']->id, 'github_comment_id' => 8123, 'file_path' => 'app/Foo.php', 'line_number' => 13]);

    graphicsJobRun($setup['review'])->assertNotReleased();

    expect(array_column($setup['review']->fresh()->graphics['first']['items'], 'comment_id'))->toBe([null, 8123])
        ->and($setup['edits'][0][4])->toContain('<a href="' . GRAPHICS_JOB_PULL_URL . '#discussion_r8123">');
});

it('makes no second edit when it runs again after a success', function () {
    $setup = graphicsJobSetup();

    graphicsJobRun($setup['review']);
    graphicsJobRun($setup['review']);

    expect($setup['edits'])->toHaveCount(1)
        ->and($setup['renderer']->compositions)->toHaveCount(4);
});

it('puts applied back when the edit fails, so a later run tries again', function () {
    $setup = graphicsJobSetup(editWorks: false);

    graphicsJobRun($setup['review']);

    expect($setup['edits'])->toHaveCount(1)
        ->and($setup['review']->fresh()->graphics['first']['applied'])->toBeNull();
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
        ->and($setup['edits'][0][4])->toStartWith(GRAPHICS_JOB_RUNNING . "\n\n" . GRAPHICS_JOB_VERDICT . "\n\n<picture>")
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
        ->and($last)->{$state === 'failed' ? 'toContain' : 'not'}('alt="1 problem blocks this merge.');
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
    $lock = Mockery::mock(Lock::class);
    $lock->shouldReceive('block')->andThrow(new LockTimeoutException);
    Cache::shouldReceive('lock')->with(Mockery::pattern('/^review-body:\\d+$/'), 60)->andReturn($lock);
}

it('skips the status-line edit when the graphics edit holds the lock, and never throws', function () {
    $setup = graphicsJobSetup(['is_final' => false, 'status_line' => GRAPHICS_JOB_RUNNING], ['status' => 'running', 'fast' => []]);
    graphicsJobBusyLock();

    app(FirstReviewStatus::class)->finish($setup['review'], Repository::where('slug', 'acme/web')->sole(), 'posted');

    expect($setup['edits'])->toHaveCount(0)
        ->and($setup['review']->fresh()->deep_review['fast'])->toBe([]);
});

it('tries again later when the status-line edit holds the lock', function () {
    $setup = graphicsJobSetup();
    graphicsJobBusyLock();

    graphicsJobRun($setup['review'])->assertReleased(10);

    expect($setup['edits'])->toHaveCount(0);
});
