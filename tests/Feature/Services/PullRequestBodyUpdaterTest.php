<?php

use App\Channels\GitHub\AppService as GitHubAppService;
use App\Services\PullRequestBodySections;
use App\Services\PullRequestBodyUpdater;
use App\Services\WalkthroughPrSection;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

beforeEach(function () {
    config()->set('yak.channels.github.installation_id', 77);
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

test('swaps the legacy walkthrough link for the linked thumbnail', function () {
    $existing = "## Yak Automated PR\n\nSome summary\n\n### Video walkthrough\n\n- [walkthrough.webm](https://signed.example/webm?exp=1)\n\n### Files changed\n\n- `foo.php`";

    walkthroughUpdaterWithBody($existing, fn (string $body): bool => str_contains($body, WalkthroughPrSection::MARKER_START)
        && str_contains($body, '[![Walkthrough, 1:28](https://signed.example/thumb)](https://yak.test/threads/abc?walkthrough=0)')
        && ! str_contains($body, 'walkthrough.webm')
        && ! str_contains($body, '### Video walkthrough')
        && str_contains($body, '### Files changed'))
        ->setWalkthrough('owner/repo', 42, 'https://yak.test/threads/abc?walkthrough=0', 'https://signed.example/thumb', 88.0);
});

test('prepends the walkthrough section when the body has none', function () {
    walkthroughUpdaterWithBody("## Summary\n\nNo walkthrough yet", fn (string $body): bool => str_starts_with($body, WalkthroughPrSection::MARKER_START)
        && str_contains($body, '[Watch the walkthrough (0:00)](https://yak.test/p)')
        && str_contains($body, 'No walkthrough yet'))
        ->setWalkthrough('owner/repo', 42, 'https://yak.test/p');
});

test('fills an empty body with the walkthrough section', function () {
    $github = Mockery::mock(GitHubAppService::class);
    $github->shouldReceive('getPullRequest')->once()->andReturn(['body' => null]);
    $github->shouldReceive('updatePullRequest')->once()->withArgs(fn ($i, $r, $n, array $data): bool => str_contains($data['body'], '](https://yak.test/p)'))->andReturn([]);

    (new PullRequestBodyUpdater($github))->setWalkthrough('owner/repo', 42, 'https://yak.test/p');
});

test('does not patch when the marked section already says exactly this', function () {
    $existing = "Summary\n\n" . WalkthroughPrSection::ready(null, 'https://yak.test/p', 0.0);

    walkthroughUpdaterWithBody($existing, null)->setWalkthrough('owner/repo', 42, 'https://yak.test/p');
});

test('replaces the rendering line in a marked section and leaves the rest of the body alone', function () {
    $existing = "Summary\n\n" . WalkthroughPrSection::pending() . "\n\n### What to check\n\n- a";

    walkthroughUpdaterWithBody($existing, fn (string $body): bool => str_contains($body, '](https://yak.test/p)')
        && ! str_contains($body, 'is rendering')
        && str_contains($body, "\n\n### What to check\n\n- a")
        && substr_count($body, WalkthroughPrSection::MARKER_START) === 1)
        ->setWalkthrough('owner/repo', 42, 'https://yak.test/p');
});

test('upgrades a legacy image-embed walkthrough', function () {
    $existing = "### Video walkthrough\n\n[![Watch walkthrough.mp4](https://signed.example/thumb?exp=1)](https://signed.example/video?exp=1)\n";

    walkthroughUpdaterWithBody($existing, fn (string $body): bool => str_contains($body, WalkthroughPrSection::MARKER_START)
        && str_contains($body, '(https://signed.example/thumb?exp=2)')
        && ! str_contains($body, 'Watch walkthrough.mp4'))
        ->setWalkthrough('owner/repo', 42, 'https://yak.test/p', 'https://signed.example/thumb?exp=2');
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

    app(PullRequestBodyUpdater::class)->setWalkthrough(
        repoFullName: 'acme/site',
        prNumber: 7,
        playerUrl: 'https://yak.test/threads/abc?walkthrough=0',
        thumbnailUrl: 'https://yak.test/jpg',
        durationSeconds: 84.0,
    );

    expect($captured())
        ->toContain('[![Walkthrough, 1:24](https://yak.test/jpg)](https://yak.test/threads/abc?walkthrough=0)')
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
