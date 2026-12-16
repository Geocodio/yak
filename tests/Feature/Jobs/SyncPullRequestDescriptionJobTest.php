<?php

use App\Channels\GitHub\AppService as GitHubAppService;
use App\DataTransferObjects\PullRequestRiskReport;
use App\Enums\ConcernCheckFailure;
use App\Enums\CoOwnerRequestStatus;
use App\Jobs\SyncPullRequestDescriptionJob;
use App\Models\Artifact;
use App\Models\CoOwnerRequest;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\PullRequestDescription\ImageRenderer;
use App\Services\PullRequestDescription\OwnedPullRequest;
use App\Services\PullRequestDescription\RiskReporter;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery\MockInterface;

const SYNC_DETAIL = "<details><summary>Changes in detail</summary>\n\n- Agent wrote this\n\n</details>";

function syncRenderer(bool $fails = false): void
{
    Storage::fake('artifacts');
    app()->instance(ImageRenderer::class, new class($fails) extends ImageRenderer
    {
        public function __construct(private bool $fails)
        {
            parent::__construct(base_path('video'));
        }

        public function render(string $composition, array $props, array $stagedFiles = []): string
        {
            if ($this->fails) {
                throw new RuntimeException('remotion exploded');
            }

            $path = tempnam(sys_get_temp_dir(), 'pr-image');
            file_put_contents($path, 'png-bytes');

            return $path;
        }
    });
}

function syncBody(): string
{
    return "<!-- yak:header -->\nold header\n<!-- /yak:header -->\n\n<!-- yak:description -->\nThe summary\n<!-- /yak:description -->\n\n"
        . "<!-- yak:risk -->\n\n<!-- /yak:risk -->\n\n<!-- yak:notes -->\n### What to check\n\nCheck it\n<!-- /yak:notes -->\n\n"
        . "<!-- yak:changes -->\n### What changed\n\n" . SYNC_DETAIL . "\n<!-- /yak:changes -->";
}

/** Fakes GitHub with one live body; returns the state the test reads afterwards. */
function syncGitHub(string $body, array $overrides = [], int $fileCount = 9): object
{
    $state = (object) ['body' => $body, 'patches' => 0, 'labels' => [], 'head' => 'sha-1', 'headAfterFirstPatch' => null, 'firstReadBody' => null, 'reads' => 0, 'botLogin' => 'yak-bot[bot]', 'compareDiff' => null];
    $files = array_map(fn (int $number): array => ['filename' => "app/File{$number}.php", 'additions' => 4, 'deletions' => 1], range(1, $fileCount));

    $github = test()->mock(GitHubAppService::class, function (MockInterface $mock) use ($state, $overrides, $files): void {
        $mock->shouldReceive('getPullRequest')->andReturnUsing(fn (): array => array_merge([
            'state' => 'open', 'html_url' => 'https://github.com/acme/web/pull/9', 'head' => ['sha' => $state->head], 'user' => ['login' => 'yak-bot[bot]', 'type' => 'Bot'],
            'body' => ++$state->reads === 1 && $state->firstReadBody !== null ? $state->firstReadBody : $state->body,
        ], $overrides));
        $mock->shouldReceive('confirmedAppBotLogin')->andReturnUsing(fn (): ?string => $state->botLogin);
        $mock->shouldReceive('appBotLogin')->andReturn('yak-bot[bot]');
        $mock->shouldReceive('listPullRequestFilesOrFail')->andReturn($files);
        $mock->shouldReceive('updatePullRequest')->andReturnUsing(function (int $installation, string $repo, int $number, array $data) use ($state): array {
            $state->patches++;
            $state->head = $state->headAfterFirstPatch ?? $state->head;
            $state->body = $data['body'];

            return [];
        });
        $mock->shouldReceive('getCompareDiff')->andReturnUsing(fn (): ?string => $state->compareDiff);
        $mock->shouldReceive('replaceRiskLabel')->andReturnUsing(function (int $installation, string $repo, int $number, ?string $level) use ($state): void {
            $state->labels[] = $level;
        });
    });

    return $state;
}

function syncRiskReport(string $level = 'high'): void
{
    test()->mock(RiskReporter::class)->shouldReceive('report')->andReturn(PullRequestRiskReport::judged(
        'touched',
        $level,
        9,
        3,
        [['name' => 'Billing', 'approval' => 'always_human', 'evidence' => 'Changes charges.']],
    ));
}

function sectionOf(string $body, string $name): string
{
    return preg_match("/<!-- yak:{$name} -->.*?<!-- \\/yak:{$name} -->/s", $body, $matches) === 1 ? $matches[0] : '';
}

beforeEach(function () {
    config()->set('yak.channels.github.installation_id', 77);
    Repository::factory()->create(['slug' => 'acme/web', 'github_full_name' => 'acme/web']);
    $this->task = YakTask::factory()->create(['repo' => 'acme/web', 'pr_number' => 9, 'source' => 'manual', 'author_name' => 'Ada']);
    syncRenderer();
    syncRiskReport();
});

function runSync(): void
{
    app()->call([new SyncPullRequestDescriptionJob('acme/web', 9), 'handle']);
}

it('replaces the risk and changes sections and sets the risk label', function () {
    $github = syncGitHub(syncBody());

    runSync();

    expect($github->body)->toContain("This change touches 1 of this repository's 3 [concerns]")
        ->and($github->body)->not->toContain('### What changed')
        ->and(sectionOf($github->body, 'changes'))->toBe("<!-- yak:changes -->\n" . SYNC_DETAIL . "\n<!-- /yak:changes -->")
        ->and($github->labels)->toBe(['high']);
});

it('adds the images after the text', function () {
    $github = syncGitHub(syncBody());

    runSync();

    expect(substr_count(sectionOf($github->body, 'risk'), '<img'))->toBe(1)
        ->and(sectionOf($github->body, 'risk'))->not->toContain('### Where the risk is')
        ->and(sectionOf($github->body, 'changes'))->not->toContain('<img')
        ->and(sectionOf($github->body, 'header'))->toContain('width="974"')->toContain('(max-width: 699px)')
        ->and($github->patches)->toBe(2);
});

it('keeps the description, notes and the agent detail block byte for byte', function () {
    $before = syncBody();
    $github = syncGitHub($before);

    runSync();

    foreach (['description', 'notes'] as $name) {
        expect(sectionOf($github->body, $name))->toBe(sectionOf($before, $name));
    }

    expect(sectionOf($github->body, 'changes'))->toContain(SYNC_DETAIL);
});

it('syncs the head the pull request has now and names its images after that commit', function () {
    $github = syncGitHub(syncBody());
    $github->head = 'cafe1234';

    runSync();

    expect(Artifact::where('filename', 'like', '%cafe1234%')->count())->toBeGreaterThan(0)
        ->and($github->patches)->toBe(2);
});

it('skips the image write when the head moved while the images rendered', function () {
    $github = syncGitHub(syncBody());
    $github->headAfterFirstPatch = 'sha-2';

    runSync();

    expect($github->patches)->toBe(1)
        ->and($github->body)->toContain('This change touches 1 of')
        ->and($github->body)->not->toContain('<img');
});

it('sends nothing for a closed pull request', function () {
    $github = syncGitHub(syncBody(), ['state' => 'closed']);

    runSync();

    expect($github->patches)->toBe(0)->and($github->labels)->toBe([]);
});

it('adds no risk section to a body without risk markers', function () {
    $body = str_replace("<!-- yak:risk -->\n\n<!-- /yak:risk -->\n\n", '', syncBody());
    $github = syncGitHub($body);

    runSync();

    expect($github->body)->not->toContain('yak:risk')->and($github->body)->not->toContain('Where the risk is');
});

it('leaves the text sections in place and succeeds when the renderer throws', function () {
    syncRenderer(fails: true);
    $github = syncGitHub(syncBody());

    runSync();

    expect($github->body)->toContain("This change touches 1 of this repository's 3 [concerns]")
        ->and($github->body)->not->toContain('<img')
        ->and($github->patches)->toBe(1);
});

it('syncs a pull request of a thread repository that has no task and places its header card', function () {
    $this->task->delete();
    $thread = Thread::factory()->create();
    YakTask::factory()->create(['repo' => 'acme/web', 'thread_id' => $thread->id, 'pr_number' => null, 'author_name' => 'Ada', 'source' => 'manual']);
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/web', 'role' => 'changes'])->forceFill(['pull_request_number' => 9])->save();
    $github = syncGitHub(syncBody());

    runSync();

    expect($github->body)->toContain('This change touches 1 of')
        ->and(sectionOf($github->body, 'risk'))->toContain('<img')
        ->and(sectionOf($github->body, 'header'))->toContain('<img')
        ->and(sectionOf($github->body, 'header'))->toContain('started by **Ada**');
});

it('treats a primary row without an owning task as a pull request Yak did not open', function () {
    $this->task->delete();
    $thread = Thread::factory()->create();
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/web', 'role' => 'primary'])->forceFill(['pull_request_number' => 9])->save();

    expect(OwnedPullRequest::find('acme/web', 9))->toBeNull();
});

it('writes nothing when a person opened the pull request', function () {
    $github = syncGitHub(syncBody(), ['user' => ['login' => 'ada-lovelace']]);

    runSync();

    expect($github->patches)->toBe(0)->and($github->labels)->toBe([]);
});

it('syncs a pull request Yak opened as a person and sets its risk label', function () {
    $this->task->forceFill(['pr_url' => 'https://github.com/acme/web/pull/9', 'pr_opened_at' => now()])->save();
    $github = syncGitHub(syncBody(), ['user' => ['login' => 'ada-lovelace', 'type' => 'User']]);

    runSync();

    expect($github->patches)->toBeGreaterThan(0)->and($github->labels)->toBe(['high']);
});

it('warns on the yak log when the pull request author is not Yak\'s bot', function () {
    $github = syncGitHub(syncBody(), ['user' => ['login' => 'ada-lovelace', 'type' => 'User']]);
    Log::shouldReceive('channel')->with('yak')->andReturnSelf();
    Log::shouldReceive('warning')->once()->withArgs(fn (string $message, array $context): bool => str_contains($message, 'the description was not synced because the pull request\'s author is not Yak\'s bot')
        && $context === ['repo' => 'acme/web', 'pr_number' => 9, 'author_login' => 'ada-lovelace', 'bot_login' => 'yak-bot[bot]']);

    runSync();

    expect($github->patches)->toBe(0);
});

it('writes nothing when a person has an account named like the app', function () {
    $github = syncGitHub(syncBody(), ['user' => ['login' => 'yak-bot[bot]', 'type' => 'User']]);

    runSync();

    expect($github->patches)->toBe(0);
});

it('throws and writes nothing when Yak cannot confirm its own bot login', function () {
    $github = syncGitHub(syncBody());
    $github->botLogin = null;

    expect(fn () => runSync())->toThrow(RuntimeException::class, 'could not confirm its own bot login');
    expect($github->patches)->toBe(0);
});

it('sends no write on a second sync of the same head', function () {
    $github = syncGitHub(syncBody());
    runSync();
    $patches = $github->patches;

    runSync();

    expect($patches)->toBe(2)->and($github->patches)->toBe(2);
});

it('writes once with the images that exist when only the text changed', function () {
    $github = syncGitHub(syncBody());
    runSync();
    $github->body = str_replace('This change touches 1 of', 'Stale sentence', $github->body);
    $patches = $github->patches;

    runSync();

    expect($github->patches - $patches)->toBe(1)
        ->and($github->body)->toContain('This change touches 1 of')
        ->and(sectionOf($github->body, 'risk'))->toContain('<img');
});

/** A body in the media layout: the header and the walkthrough blocks, no screenshots block yet. */
function syncMediaBody(string $walkthrough): string
{
    return str_replace('<!-- yak:description -->', "{$walkthrough}\n\n<!-- yak:description -->", syncBody());
}

it('writes the poster as the first tile of a new screenshots block and empties the walkthrough block', function () {
    Storage::disk('artifacts')->put("{$this->task->id}/walkthrough-thumbnail.jpg", 'jpeg');
    Artifact::factory()->videoCut()->create(['yak_task_id' => $this->task->id]);
    $thumbnail = Artifact::factory()->videoThumbnail()->create(['yak_task_id' => $this->task->id, 'disk_path' => "{$this->task->id}/walkthrough-thumbnail.jpg"]);
    foreach (['a.png' => 'Orders page', 'b.png' => null] as $filename => $caption) {
        Artifact::create(['yak_task_id' => $this->task->id, 'type' => 'screenshot', 'role' => 'screenshot', 'filename' => $filename, 'disk_path' => "{$this->task->id}/{$filename}", 'size_bytes' => 1, 'caption' => $caption]);
    }
    $walkthrough = "<!-- yak:walkthrough -->\n[![Walkthrough, 0:00]({$thumbnail->publicUrl()})](" . route('walkthroughs.show', $this->task) . ")\n<!-- /yak:walkthrough -->";
    $github = syncGitHub(syncMediaBody($walkthrough));

    runSync();

    $poster = Artifact::where('yak_task_id', $this->task->id)->where('filename', 'like', 'poster-%')->sole();
    $rows = explode("\n\n", trim(Str::between(sectionOf($github->body, 'screenshots'), '<!-- yak:screenshots -->', '<!-- /yak:screenshots -->')));

    expect(trim(Str::between(sectionOf($github->body, 'walkthrough'), '<!-- yak:walkthrough -->', '<!-- /yak:walkthrough -->')))->toBe('')
        ->and($rows)->toHaveCount(2)
        ->and($rows[0])->toStartWith('<a href="' . route('walkthroughs.show', $this->task) . "\"><img src=\"{$poster->publicUrl()}\" alt=\"Walkthrough, 0:00\" width=\"480\" align=\"top\"></a>&emsp;<img")
        ->and($rows[0])->toContain('title="Orders page"')
        ->and($rows[1])->toStartWith('<img')
        ->and($github->body)->not->toContain($thumbnail->publicUrl())
        ->and(strpos($github->body, '<!-- yak:screenshots -->'))->toBeGreaterThan(strpos($github->body, '<!-- /yak:walkthrough -->'))
        ->and(strpos($github->body, '<!-- yak:screenshots -->'))->toBeLessThan(strpos($github->body, '<!-- yak:description -->'))
        ->and(sectionOf($github->body, 'header'))->toContain('width="974"')->toContain('(max-width: 699px)')
        ->and(substr_count(sectionOf($github->body, 'risk'), '<img'))->toBe(1)
        ->and(sectionOf($github->body, 'risk'))->not->toContain('### Where the risk is')->toContain("This change touches 1 of this repository's 3 [concerns]")
        ->and(sectionOf($github->body, 'changes'))->toBe("<!-- yak:changes -->\n" . SYNC_DETAIL . "\n<!-- /yak:changes -->");
});

it('leaves a body of the older shape without media rows', function () {
    $github = syncGitHub(syncBody());

    runSync();

    expect($github->body)->not->toContain('yak:screenshots')->not->toContain('yak:walkthrough');
});

it('writes nothing for a pull request Yak did not open', function () {
    $this->task->update(['pr_number' => 10]);
    $github = syncGitHub(syncBody());

    runSync();

    expect($github->patches)->toBe(0)->and($github->labels)->toBe([]);
});

it('names the approving co-owner in the risk section', function () {
    $approver = User::factory()->create(['name' => 'Grace Hopper']);
    CoOwnerRequest::factory()->create([
        'task_id' => $this->task->id, 'root_task_id' => $this->task->id,
        'status' => CoOwnerRequestStatus::Approved, 'decided_by_user_id' => $approver->id,
    ]);
    $github = syncGitHub(syncBody());

    runSync();

    expect(sectionOf($github->body, 'risk'))->toContain('Grace Hopper approved the touched concerns');
});

it('never treats a review task or an external pull request task as the owner', function () {
    $this->task->update(['targets_external_pr' => true]);

    expect(OwnedPullRequest::find('acme/web', 9))->toBeNull();

    $this->task->update(['targets_external_pr' => false, 'mode' => 'review']);

    expect(OwnedPullRequest::find('acme/web', 9))->toBeNull();
});

it('is unique per pull request until it starts', function () {
    expect((new SyncPullRequestDescriptionJob('acme/web', 9))->uniqueId())->toBe('acme/web#9')
        ->and(new SyncPullRequestDescriptionJob('acme/web', 9))->toBeInstanceOf(ShouldBeUniqueUntilProcessing::class);
});

it('writes the detail block the body has at the moment of the write', function () {
    $original = syncBody();
    $github = syncGitHub(str_replace('- Agent wrote this', '- Newer detail from a follow-up', $original));
    $github->firstReadBody = $original;

    runSync();

    expect(sectionOf($github->body, 'changes'))->toContain('Newer detail from a follow-up')->not->toContain('Agent wrote this');
});

it('keeps what a person left in the changes block when it holds no detail element', function () {
    $body = str_replace(SYNC_DETAIL, 'A note a person wrote', syncBody());
    $github = syncGitHub($body);

    runSync();

    expect(sectionOf($github->body, 'changes'))->toContain('A note a person wrote')->not->toContain('<img')
        ->and(sectionOf($github->body, 'risk'))->toContain('<img');
});

it('renders no image for a section whose markers are missing', function () {
    $body = preg_replace('/<!-- yak:(header|risk) -->.*?<!-- \/yak:\1 -->\n?\n?/s', '', syncBody());
    $github = syncGitHub($body);

    runSync();

    expect(Artifact::where('filename', 'like', 'header-%')->count())->toBe(0)
        ->and(Artifact::where('filename', 'like', 'changes-%')->count())->toBe(0)
        ->and(Artifact::where('filename', 'like', 'risk-%')->count())->toBe(0)
        ->and($github->body)->not->toContain('yak:risk');
});

it('never overlaps with another sync of the same pull request and may wait', function () {
    $job = new SyncPullRequestDescriptionJob('acme/web', 9);
    $middleware = $job->middleware()[0];

    expect($middleware)->toBeInstanceOf(WithoutOverlapping::class)
        ->and($middleware->key)->toBe('acme/web#9')
        ->and($middleware->releaseAfter)->toBe(15)
        ->and($middleware->expiresAfter)->toBe(300)
        ->and($job->retryUntil()->getTimestamp())->toBeGreaterThan(now()->addMinutes(5)->getTimestamp());
});

it('retries a real exception twice with a backoff instead of until the deadline', function () {
    $job = new SyncPullRequestDescriptionJob('acme/web', 9);

    expect($job->maxExceptions)->toBe(3)
        ->and($job->backoff)->toBe([10, 60]);
});

it('fills a missing patch from the compare diff before the risk check', function () {
    $seen = [];
    test()->mock(RiskReporter::class)->shouldReceive('report')->andReturnUsing(function (Repository $repository, array $files) use (&$seen): PullRequestRiskReport {
        $seen = $files;

        return PullRequestRiskReport::judged('clear', 'low', count($files), 1, []);
    });
    $github = syncGitHub(syncBody(), ['base' => ['sha' => 'base1']], fileCount: 1);
    $github->compareDiff = "diff --git a/app/File1.php b/app/File1.php\n--- a/app/File1.php\n+++ b/app/File1.php\n@@ -1 +1 @@\n-a\n+b\n";
    $github->head = 'head1';

    runSync();

    expect($seen[0]['patch'])->toContain('@@ -1 +1 @@');
});

it('retries instead of writing the failed state when the classifier errors', function () {
    test()->mock(RiskReporter::class)->shouldReceive('report')->andReturn(PullRequestRiskReport::withoutReport('failed', 9, ConcernCheckFailure::ClassifierError));
    $github = syncGitHub(syncBody());

    expect(fn () => runSync())->toThrow(RuntimeException::class);
    expect($github->patches)->toBe(0)->and($github->labels)->toBe([]);
});
