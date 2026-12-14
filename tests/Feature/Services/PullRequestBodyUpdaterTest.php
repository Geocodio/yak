<?php

use App\Channels\GitHub\AppService as GitHubAppService;
use App\Models\Artifact;
use App\Models\Repository;
use App\Models\VideoMetric;
use App\Models\YakTask;
use App\Services\PullRequestBodySections;
use App\Services\PullRequestBodyUpdater;
use App\Services\WalkthroughPrSection;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

beforeEach(function () {
    config()->set('yak.channels.github.installation_id', 77);
    Repository::factory()->create(['slug' => 'owner/repo', 'github_full_name' => 'owner/repo']);
});

function walkthroughUpdaterWithBody(string $body, ?Closure $assertPatched): PullRequestBodyUpdater
{
    $github = Mockery::mock(GitHubAppService::class);
    $github->shouldReceive('getPullRequest')->once()->with(77, 'owner/repo', 42)->andReturn(['body' => $body]);

    if ($assertPatched === null) {
        $github->shouldNotReceive('updatePullRequest');
    } else {
        $github->shouldReceive('updatePullRequest')->once()->withArgs(fn (int $installationId, string $repo, int $number, array $data): bool => $assertPatched($data['body']))->andReturn([]);
    }

    return new PullRequestBodyUpdater($github);
}

function bodyUpdaterMediaTask(int $screenshotCount = 0): YakTask
{
    $task = YakTask::factory()->create(['source' => 'manual', 'repo' => 'owner/repo', 'pr_url' => 'https://github.com/owner/repo/pull/42', 'pr_number' => 42]);
    Artifact::factory()->videoCut()->create(['yak_task_id' => $task->id]);

    foreach (range(1, $screenshotCount) as $number) {
        Artifact::create(['yak_task_id' => $task->id, 'type' => 'screenshot', 'role' => 'screenshot', 'filename' => "s{$number}.png", 'disk_path' => "{$task->id}/s{$number}.png", 'size_bytes' => 1, 'caption' => "Shot {$number}"]);
    }

    return $task;
}

/** A body in the media layout: the header and the walkthrough blocks, and no screenshots block yet. */
function mediaLayoutBody(string $walkthrough): string
{
    return implode("\n\n", [
        PullRequestBodySections::wrap(PullRequestBodySections::HEADER, 'header'),
        PullRequestBodySections::wrap(PullRequestBodySections::DESCRIPTION, 'summary'),
        $walkthrough,
        PullRequestBodySections::wrap(PullRequestBodySections::RISK, 'risk'),
    ]);
}

test('swaps the legacy walkthrough link for the linked thumbnail', function () {
    $task = bodyUpdaterMediaTask();
    $existing = "## Yak Automated PR\n\nSome summary\n\n### Video walkthrough\n\n- [walkthrough.webm](https://signed.example/webm?exp=1)\n\n### Files changed\n\n- `foo.php`";

    walkthroughUpdaterWithBody($existing, fn (string $body): bool => str_contains($body, WalkthroughPrSection::MARKER_START)
        && str_contains($body, '[![Walkthrough, 1:28](https://signed.example/thumb)](' . route('walkthroughs.show', $task) . ')')
        && ! str_contains($body, 'walkthrough.webm')
        && ! str_contains($body, '### Video walkthrough')
        && str_contains($body, '### Files changed'))
        ->setWalkthroughMedia('owner/repo', 42, $task, 'https://signed.example/thumb', 88.0);
});

test('prepends the walkthrough section when the body has none', function () {
    $task = bodyUpdaterMediaTask();

    walkthroughUpdaterWithBody("## Summary\n\nNo walkthrough yet", fn (string $body): bool => str_starts_with($body, WalkthroughPrSection::MARKER_START)
        && str_contains($body, '[Watch the walkthrough (0:00)](' . route('walkthroughs.show', $task) . ')')
        && str_contains($body, 'No walkthrough yet'))
        ->setWalkthroughMedia('owner/repo', 42, $task, null, 0.0);
});

test('fills an empty body with the walkthrough section', function () {
    $task = bodyUpdaterMediaTask();
    $github = Mockery::mock(GitHubAppService::class);
    $github->shouldReceive('getPullRequest')->once()->andReturn(['body' => null]);
    $github->shouldReceive('updatePullRequest')->once()->withArgs(fn ($i, $r, $n, array $data): bool => str_contains($data['body'], route('walkthroughs.show', $task)))->andReturn([]);

    (new PullRequestBodyUpdater($github))->setWalkthroughMedia('owner/repo', 42, $task, null, 0.0);
});

test('does not patch when the marked section already says exactly this', function () {
    $task = bodyUpdaterMediaTask();
    $existing = "Summary\n\n" . WalkthroughPrSection::ready(null, route('walkthroughs.show', $task), 0.0);

    walkthroughUpdaterWithBody($existing, null)->setWalkthroughMedia('owner/repo', 42, $task, null, 0.0);
});

test('replaces the rendering line in a marked section and leaves the rest of the body alone', function () {
    $task = bodyUpdaterMediaTask();
    $existing = "Summary\n\n" . WalkthroughPrSection::pending() . "\n\n### What to check\n\n- a";

    walkthroughUpdaterWithBody($existing, fn (string $body): bool => str_contains($body, '](' . route('walkthroughs.show', $task) . ')')
        && ! str_contains($body, 'is rendering')
        && str_contains($body, "\n\n### What to check\n\n- a")
        && substr_count($body, WalkthroughPrSection::MARKER_START) === 1)
        ->setWalkthroughMedia('owner/repo', 42, $task, null, 0.0);
});

test('upgrades a legacy image-embed walkthrough', function () {
    $existing = "### Video walkthrough\n\n[![Watch walkthrough.mp4](https://signed.example/thumb?exp=1)](https://signed.example/video?exp=1)\n";

    walkthroughUpdaterWithBody($existing, fn (string $body): bool => str_contains($body, WalkthroughPrSection::MARKER_START)
        && str_contains($body, '(https://signed.example/thumb?exp=2)')
        && ! str_contains($body, 'Watch walkthrough.mp4'))
        ->setWalkthroughMedia('owner/repo', 42, bodyUpdaterMediaTask(), 'https://signed.example/thumb?exp=2', 0.0);
});

test('setWalkthroughUnavailable empties the block and keeps the markers', function () {
    $existing = "Summary\n\n" . WalkthroughPrSection::pending() . "\n\n### What to check\n- a\n";

    walkthroughUpdaterWithBody($existing, fn (string $body): bool => str_contains($body, WalkthroughPrSection::MARKER_START . "\n\n" . WalkthroughPrSection::MARKER_END)
        && ! str_contains($body, 'rendering')
        && str_contains($body, "### What to check\n- a"))
        ->setWalkthroughUnavailable('owner/repo', 42);
});

test('setWalkthroughUnavailable is idempotent and prepends an empty block when none exists', function () {
    walkthroughUpdaterWithBody("Summary only\n", fn (string $body): bool => str_starts_with($body, WalkthroughPrSection::unavailable() . "\n\n"))
        ->setWalkthroughUnavailable('owner/repo', 42);

    walkthroughUpdaterWithBody("Summary only\n\n" . WalkthroughPrSection::unavailable(), null)->setWalkthroughUnavailable('owner/repo', 42);
});

test('a finished walkthrough becomes the first tile of a new screenshots block and every screenshot stays', function () {
    $task = bodyUpdaterMediaTask(3);
    VideoMetric::create(['yak_task_id' => $task->id, 'status' => VideoMetric::STATUS_RENDERED, 'render_ms' => 1, 'duration_seconds' => 88.0]);
    $player = route('walkthroughs.show', $task);

    walkthroughUpdaterWithBody(mediaLayoutBody(WalkthroughPrSection::pending()), function (string $body) use ($player): bool {
        $screenshots = Str::between($body, '<!-- yak:screenshots -->', '<!-- /yak:screenshots -->');
        $rows = explode("\n\n", trim($screenshots));

        return trim(Str::between($body, WalkthroughPrSection::MARKER_START, WalkthroughPrSection::MARKER_END)) === ''
            && count($rows) === 2
            && str_starts_with($rows[0], '<a href="' . $player . '"><img src="https://yak.test/poster.png" alt="Walkthrough, 1:28" width="480" align="top"></a>&emsp;<img')
            && substr_count($screenshots, 'title="Shot ') === 3
            && ! str_contains($body, '<details>')
            && strpos($body, '<!-- yak:screenshots -->') > strpos($body, WalkthroughPrSection::MARKER_END)
            && strpos($body, '<!-- yak:screenshots -->') < strpos($body, '<!-- yak:risk -->');
    })->setWalkthroughMedia('owner/repo', 42, $task, 'https://yak.test/poster.png', 88.0);
});

test('a finished walkthrough with no image stays a plain link and the screenshots stay rows', function () {
    $task = bodyUpdaterMediaTask(1);
    walkthroughUpdaterWithBody(mediaLayoutBody(WalkthroughPrSection::pending()), fn (string $body): bool => str_contains($body, '[Watch the walkthrough (0:00)](')
        && ! str_contains($body, 'width="480" align="top"></a>')
        && substr_count($body, 'title="Shot 1"') === 1)
        ->setWalkthroughMedia('owner/repo', 42, $task, null, 0.0);
});

test('a failed render empties the walkthrough block and keeps the screenshot rows', function () {
    $task = bodyUpdaterMediaTask(2);
    $task->artifacts()->cut()->delete();
    $before = mediaLayoutBody(WalkthroughPrSection::pending());

    walkthroughUpdaterWithBody($before, fn (string $body): bool => trim(Str::between($body, WalkthroughPrSection::MARKER_START, WalkthroughPrSection::MARKER_END)) === ''
        && ! str_contains($body, 'rendering')
        && substr_count($body, 'title="Shot ') === 2)
        ->setWalkthroughUnavailable('owner/repo', 42, $task);
});

test('a render that finishes after the pull request closed writes nothing and issues no screenshot link', function (array $closed) {
    $task = bodyUpdaterMediaTask(2);
    $task->update($closed);
    $github = Mockery::mock(GitHubAppService::class);
    $github->shouldNotReceive('getPullRequest');
    $github->shouldNotReceive('updatePullRequest');
    $updater = new PullRequestBodyUpdater($github);

    $updater->setWalkthroughMedia('owner/repo', 42, $task, 'https://yak.test/poster.png', 88.0);
    $updater->setWalkthroughUnavailable('owner/repo', 42, $task);

    expect(Artifact::where('yak_task_id', $task->id)->where('role', 'screenshot')->whereNotNull('public_token')->count())->toBe(0);
})->with([
    'merged' => [['pr_merged_at' => now()]],
    'closed' => [['pr_closed_at' => now()]],
]);

test('a rerender of the root links the root poster only when the root owns the cut the tile shows', function () {
    $root = bodyUpdaterMediaTask(0);
    $followUp = YakTask::factory()->create(['source' => 'manual', 'repo' => 'owner/repo', 'parent_task_id' => $root->id, 'pr_url' => $root->pr_url, 'pr_number' => 42, 'created_at' => now()->addMinute()]);
    Artifact::factory()->videoCut()->create(['yak_task_id' => $followUp->id]);
    $thumbnail = Artifact::factory()->videoThumbnail()->create(['yak_task_id' => $followUp->id]);

    walkthroughUpdaterWithBody(mediaLayoutBody(WalkthroughPrSection::pending()), fn (string $body): bool => str_contains($body, 'href="' . route('walkthroughs.show', $followUp) . '"><img src="' . $thumbnail->publicUrl() . '"')
        && ! str_contains($body, 'root-poster.png')
        && ! str_contains($body, route('walkthroughs.show', $root)))
        ->setWalkthroughMedia('owner/repo', 42, $root, 'https://yak.test/root-poster.png', 10.0);

    walkthroughUpdaterWithBody(mediaLayoutBody(WalkthroughPrSection::pending()), fn (string $body): bool => str_contains($body, 'href="' . route('walkthroughs.show', $followUp) . '"')
        && str_contains($body, 'https://yak.test/follow-up-poster.png'))
        ->setWalkthroughMedia('owner/repo', 42, $followUp, 'https://yak.test/follow-up-poster.png', 10.0);
});

/**
 * Fakes the GitHub PR fetch and captures the body sent in the PATCH.
 *
 * @return Closure(): string
 */
function fakeGitHubPrWithBody(string $body): Closure
{
    $captured = new stdClass;
    $captured->body = '';

    $github = Mockery::mock(GitHubAppService::class);
    $github->shouldReceive('getPullRequest')->andReturn(['body' => $body]);
    $github->shouldReceive('updatePullRequest')
        ->andReturnUsing(function (int $installationId, string $repo, int $prNumber, array $payload) use ($captured): array {
            $captured->body = (string) $payload['body'];

            return [];
        });

    app()->instance(GitHubAppService::class, $github);

    return fn (): string => (string) $captured->body;
}

it('replaces the whole marked section on success', function (): void {
    $captured = fakeGitHubPrWithBody("Intro\n\n" . WalkthroughPrSection::pending() . "\n\n### Files changed");

    $task = bodyUpdaterMediaTask();
    Repository::factory()->create(['slug' => 'acme/site', 'github_full_name' => 'acme/site']);

    app(PullRequestBodyUpdater::class)->setWalkthroughMedia(
        repoFullName: 'acme/site',
        prNumber: 7,
        task: $task,
        imageUrl: 'https://yak.test/jpg',
        durationSeconds: 84.0,
    );

    expect($captured())
        ->toContain('[![Walkthrough, 1:24](https://yak.test/jpg)](' . route('walkthroughs.show', $task) . ')')
        ->toContain('### Files changed')
        ->not->toContain('is rendering');
});

it('empties the marked section on failure', function (): void {
    $captured = fakeGitHubPrWithBody("Intro\n\n" . WalkthroughPrSection::pending());

    app(PullRequestBodyUpdater::class)->setWalkthroughUnavailable('acme/site', 7);

    expect($captured())->toBe("Intro\n\n" . WalkthroughPrSection::unavailable());
});

test('setSections replaces several named sections with one read and one write', function () {
    $existing = implode("\n\n", [
        '**Source:** github',
        PullRequestBodySections::wrap(PullRequestBodySections::DESCRIPTION, 'old description'),
        PullRequestBodySections::wrap(PullRequestBodySections::SCREENSHOTS, 'old shots'),
        WalkthroughPrSection::pending(),
    ]);

    $github = $this->mock(GitHubAppService::class);
    $github->shouldReceive('getPullRequest')->once()->with(77, 'owner/repo', 42)->andReturn(['body' => $existing]);
    $github->shouldReceive('updatePullRequest')
        ->once()
        ->withArgs(function (int $installationId, string $repo, int $num, array $data): bool {
            return str_contains($data['body'], 'new description')
                && str_contains($data['body'], 'new shots')
                && ! str_contains($data['body'], 'old description')
                && ! str_contains($data['body'], 'old shots')
                && str_contains($data['body'], 'is rendering and will appear here')
                && str_contains($data['body'], '**Source:** github');
        })
        ->andReturn(['body' => 'ok']);

    (new PullRequestBodyUpdater($github))->setSections('owner/repo', 42, [
        PullRequestBodySections::DESCRIPTION => PullRequestBodySections::wrap(PullRequestBodySections::DESCRIPTION, 'new description'),
        PullRequestBodySections::SCREENSHOTS => PullRequestBodySections::wrap(PullRequestBodySections::SCREENSHOTS, 'new shots'),
    ]);
});

test('setSections writes nothing when no named section exists in the body', function () {
    $github = $this->mock(GitHubAppService::class);
    $github->shouldReceive('getPullRequest')->once()->andReturn(['body' => "## Summary\n\nlegacy body"]);
    $github->shouldNotReceive('updatePullRequest');

    (new PullRequestBodyUpdater($github))->setSections('owner/repo', 42, [
        PullRequestBodySections::DESCRIPTION => PullRequestBodySections::wrap(PullRequestBodySections::DESCRIPTION, 'new description'),
    ]);
});

test('setSections returns only the names of the sections it actually replaced', function () {
    $existing = implode("\n\n", [
        '**Source:** github',
        PullRequestBodySections::wrap(PullRequestBodySections::DESCRIPTION, 'old description'),
    ]);

    $github = $this->mock(GitHubAppService::class);
    $github->shouldReceive('getPullRequest')->once()->andReturn(['body' => $existing]);
    $github->shouldReceive('updatePullRequest')->once()->andReturn(['body' => 'ok']);

    $applied = (new PullRequestBodyUpdater($github))->setSections('owner/repo', 42, [
        PullRequestBodySections::DESCRIPTION => PullRequestBodySections::wrap(PullRequestBodySections::DESCRIPTION, 'new description'),
        PullRequestBodySections::SCREENSHOTS => PullRequestBodySections::wrap(PullRequestBodySections::SCREENSHOTS, 'new shots'),
    ]);

    expect($applied)->toBe([PullRequestBodySections::DESCRIPTION]);
});

test('setSections blocks on a lock already held for the same PR', function () {
    config()->set('yak.channels.github.installation_id', 77);

    $held = Cache::lock('pr-body:owner/repo#42', 10);
    expect($held->get())->toBeTrue();

    try {
        $github = $this->mock(GitHubAppService::class);
        $github->shouldNotReceive('getPullRequest');
        $github->shouldNotReceive('updatePullRequest');

        expect(fn () => (new PullRequestBodyUpdater($github))->setSections('owner/repo', 42, [
            PullRequestBodySections::DESCRIPTION => PullRequestBodySections::wrap(PullRequestBodySections::DESCRIPTION, 'new description'),
        ]))->toThrow(LockTimeoutException::class);
    } finally {
        $held->release();
    }
});

test('insertSectionBefore inserts the section right before the anchor section start marker', function () {
    $existing = implode("\n\n", [
        '**Source:** github',
        PullRequestBodySections::wrap(PullRequestBodySections::DESCRIPTION, 'old description'),
        '### Files changed',
    ]);

    $github = $this->mock(GitHubAppService::class);
    $github->shouldReceive('getPullRequest')->once()->with(77, 'owner/repo', 42)->andReturn(['body' => $existing]);
    $github->shouldReceive('updatePullRequest')
        ->once()
        ->withArgs(function (int $installationId, string $repo, int $num, array $data): bool {
            $descriptionStart = strpos($data['body'], PullRequestBodySections::startMarker(PullRequestBodySections::DESCRIPTION));
            $screenshotsStart = strpos($data['body'], PullRequestBodySections::startMarker(PullRequestBodySections::SCREENSHOTS));

            return str_contains($data['body'], 'new shots')
                && $screenshotsStart < $descriptionStart
                && str_contains($data['body'], '### Files changed');
        })
        ->andReturn(['body' => 'ok']);

    $inserted = (new PullRequestBodyUpdater($github))->insertSectionBefore(
        'owner/repo',
        42,
        PullRequestBodySections::DESCRIPTION,
        PullRequestBodySections::SCREENSHOTS,
        PullRequestBodySections::wrap(PullRequestBodySections::SCREENSHOTS, 'new shots'),
    );

    expect($inserted)->toBeTrue();
});

test('insertSectionBefore leaves a legacy PR with no anchor markers untouched', function () {
    $github = $this->mock(GitHubAppService::class);
    $github->shouldReceive('getPullRequest')->once()->andReturn(['body' => "## Summary\n\nlegacy body, no markers"]);
    $github->shouldNotReceive('updatePullRequest');

    $inserted = (new PullRequestBodyUpdater($github))->insertSectionBefore(
        'owner/repo',
        42,
        PullRequestBodySections::DESCRIPTION,
        PullRequestBodySections::SCREENSHOTS,
        PullRequestBodySections::wrap(PullRequestBodySections::SCREENSHOTS, 'new shots'),
    );

    expect($inserted)->toBeFalse();
});

test('insertSectionBefore leaves the body untouched when the section already has markers', function () {
    $existing = implode("\n\n", [
        PullRequestBodySections::wrap(PullRequestBodySections::DESCRIPTION, 'old description'),
        PullRequestBodySections::wrap(PullRequestBodySections::SCREENSHOTS, 'existing shots'),
    ]);

    $github = $this->mock(GitHubAppService::class);
    $github->shouldReceive('getPullRequest')->once()->andReturn(['body' => $existing]);
    $github->shouldNotReceive('updatePullRequest');

    $inserted = (new PullRequestBodyUpdater($github))->insertSectionBefore(
        'owner/repo',
        42,
        PullRequestBodySections::DESCRIPTION,
        PullRequestBodySections::SCREENSHOTS,
        PullRequestBodySections::wrap(PullRequestBodySections::SCREENSHOTS, 'new shots'),
    );

    expect($inserted)->toBeFalse();
});

test('builds the sections from the live body inside the body lock', function () {
    $body = PullRequestBodySections::wrap('risk', 'old') . "\n" . PullRequestBodySections::wrap('notes', 'keep');
    $seen = null;

    walkthroughUpdaterWithBody($body, fn (string $patched): bool => str_contains($patched, 'new risk') && str_contains($patched, 'keep'))
        ->setSectionsUsing('owner/repo', 42, function (string $liveBody) use (&$seen): array {
            $seen = $liveBody;

            return ['risk' => PullRequestBodySections::wrap('risk', 'new risk')];
        });

    expect($seen)->toBe($body);
});

test('rewriteUsing patches what the closure returns from the live pull request', function () {
    $github = Mockery::mock(GitHubAppService::class);
    $github->shouldReceive('getPullRequest')->once()->with(77, 'owner/repo', 42)->andReturn(['title' => 'Old', 'body' => 'old body']);
    $github->shouldReceive('updatePullRequest')->once()->with(77, 'owner/repo', 42, ['title' => 'Old!', 'body' => 'new body'])->andReturn([]);

    $isWritten = (new PullRequestBodyUpdater($github))->rewriteUsing('owner/repo', 42, fn (array $live): array => ['title' => $live['title'] . '!', 'body' => 'new body']);

    expect($isWritten)->toBeTrue();
});

test('rewriteUsing writes nothing when the closure returns null', function () {
    $github = Mockery::mock(GitHubAppService::class);
    $github->shouldReceive('getPullRequest')->once()->andReturn(['body' => 'x']);
    $github->shouldNotReceive('updatePullRequest');

    expect((new PullRequestBodyUpdater($github))->rewriteUsing('owner/repo', 42, fn (): ?array => null))->toBeFalse();
});

test('rewriteUsing waits on the same body lock as the section writers', function () {
    $held = Cache::lock('pr-body:owner/repo#42', 30);
    $held->get();

    try {
        $github = $this->mock(GitHubAppService::class);
        $github->shouldNotReceive('getPullRequest');

        expect(fn () => (new PullRequestBodyUpdater($github))->rewriteUsing('owner/repo', 42, fn (): array => ['body' => 'x']))->toThrow(LockTimeoutException::class);
    } finally {
        $held->release();
    }
});
