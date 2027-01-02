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
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use Tests\Support\FakeImageRenderer;

const MEDIA_SYNC_DETAIL = "<details><summary>Changes in detail</summary>\n\n- Agent wrote this\n\n</details>";

beforeEach(function (): void {
    config()->set('yak.channels.github.installation_id', 77);
    Storage::fake('artifacts');
    app()->instance(ImageRenderer::class, new FakeImageRenderer);
    Repository::factory()->create(['slug' => 'acme/web', 'github_full_name' => 'acme/web']);
    $this->task = YakTask::factory()->create(['repo' => 'acme/web', 'pr_number' => 9, 'source' => 'manual', 'author_name' => 'Ada']);
});

function mediaSyncBody(): string
{
    return "<!-- yak:header -->\nold header\n<!-- /yak:header -->\n\n<!-- yak:description -->\nThe summary\n<!-- /yak:description -->\n\n"
        . "<!-- yak:risk -->\n\n<!-- /yak:risk -->\n\n<!-- yak:notes -->\n### What to check\n\nCheck it\n<!-- /yak:notes -->\n\n"
        . "<!-- yak:changes -->\n### What changed\n\n" . MEDIA_SYNC_DETAIL . "\n<!-- /yak:changes -->";
}

/**
 * Fakes GitHub with one live body and a risk check; returns the state the test reads afterwards.
 *
 * @param  array<string, mixed>  $overrides
 */
function mediaSyncGitHub(string $body, array $overrides = [], int $fileCount = 9, ?PullRequestRiskReport $report = null): object
{
    $state = (object) ['body' => $body, 'patches' => 0, 'labels' => [], 'head' => 'sha-1', 'headAfterFirstPatch' => null, 'firstReadBody' => null, 'reads' => 0, 'botLogin' => 'yak-bot[bot]', 'compareDiff' => null, 'checkedFiles' => []];
    $files = array_map(fn (int $number): array => ['filename' => "app/File{$number}.php", 'additions' => 4, 'deletions' => 1], range(1, $fileCount));
    $report ??= PullRequestRiskReport::judged('touched', 'high', 9, 3, [['name' => 'Billing', 'approval' => 'always_human', 'evidence' => 'Changes charges.']]);

    test()->mock(RiskReporter::class)->shouldReceive('report')->andReturnUsing(function (Repository $repository, array $checked) use ($state, $report): PullRequestRiskReport {
        $state->checkedFiles = $checked;

        return $report;
    });

    test()->mock(GitHubAppService::class, function (MockInterface $mock) use ($state, $overrides, $files): void {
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

function mediaSection(string $body, string $name): string
{
    return preg_match("/<!-- yak:{$name} -->.*?<!-- \\/yak:{$name} -->/s", $body, $matches) === 1 ? $matches[0] : '';
}

function mediaRunSync(): void
{
    app()->call([new SyncPullRequestDescriptionJob('acme/web', 9), 'handle']);
}

/** A thread repository pull request: the thread has a task, but none owns pull request 9. */
function mediaSyncThreadRow(YakTask $task, string $role): Thread
{
    $task->delete();
    $thread = Thread::factory()->create();
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/web', 'role' => $role])->forceFill(['pull_request_number' => 9])->save();

    return $thread;
}

it('writes the risk and changes sections for the current head, then the images in a second write', function (): void {
    $approver = User::factory()->create(['name' => 'Grace Hopper']);
    CoOwnerRequest::factory()->create([
        'task_id' => $this->task->id, 'root_task_id' => $this->task->id,
        'status' => CoOwnerRequestStatus::Approved, 'decided_by_user_id' => $approver->id,
    ]);
    // Media that a body without the walkthrough markers must not receive.
    Artifact::factory()->create(['yak_task_id' => $this->task->id, 'filename' => 'a.png', 'disk_path' => "{$this->task->id}/a.png"]);
    Artifact::factory()->videoCut()->create(['yak_task_id' => $this->task->id]);
    Artifact::factory()->videoThumbnail()->create(['yak_task_id' => $this->task->id]);
    $before = mediaSyncBody();
    $github = mediaSyncGitHub($before);
    $github->head = 'cafe1234';

    mediaRunSync();

    $risk = mediaSection($github->body, 'risk');
    expect($github->patches)->toBe(2)
        ->and($github->labels)->toBe(['high'])
        ->and($risk)->toContain("This change touches 1 of this repository's 3 [concerns]", 'Grace Hopper approved the touched concerns')
        ->not->toContain('### Where the risk is')
        ->and(substr_count($risk, '<img'))->toBe(1)
        ->and(mediaSection($github->body, 'changes'))->toBe("<!-- yak:changes -->\n" . MEDIA_SYNC_DETAIL . "\n<!-- /yak:changes -->")
        ->and(mediaSection($github->body, 'header'))->toContain('width="974"', '(max-width: 699px)')
        ->and(mediaSection($github->body, 'description'))->toBe(mediaSection($before, 'description'))
        ->and(mediaSection($github->body, 'notes'))->toBe(mediaSection($before, 'notes'))
        ->and($github->body)->not->toContain('yak:screenshots')->not->toContain('yak:walkthrough')
        ->and(Artifact::where('filename', 'like', '%cafe1234%')->count())->toBeGreaterThan(0);
});

it('writes once when only the text is stale and not at all when nothing changed', function (): void {
    $github = mediaSyncGitHub(mediaSyncBody());
    mediaRunSync();

    mediaRunSync();
    expect($github->patches)->toBe(2);

    $github->body = str_replace('This change touches 1 of', 'Stale sentence', $github->body);
    mediaRunSync();

    expect($github->patches)->toBe(3)
        ->and($github->body)->toContain('This change touches 1 of')
        ->and(mediaSection($github->body, 'risk'))->toContain('<img');
});

it('skips the image write when the head moved while the images rendered', function (): void {
    $github = mediaSyncGitHub(mediaSyncBody());
    $github->headAfterFirstPatch = 'sha-2';

    mediaRunSync();

    expect($github->patches)->toBe(1)
        ->and($github->body)->toContain('This change touches 1 of')->not->toContain('<img');
});

it('keeps the text sections and succeeds when the renderer throws', function (): void {
    app()->instance(ImageRenderer::class, new FakeImageRenderer(fails: true));
    $github = mediaSyncGitHub(mediaSyncBody());

    mediaRunSync();

    expect($github->patches)->toBe(1)
        ->and($github->body)->toContain("This change touches 1 of this repository's 3 [concerns]")->not->toContain('<img');
});

it('renders no image and adds no section where the markers are missing', function (): void {
    $github = mediaSyncGitHub((string) preg_replace('/<!-- yak:(header|risk) -->.*?<!-- \/yak:\1 -->\n?\n?/s', '', mediaSyncBody()));

    mediaRunSync();

    expect(Artifact::where('filename', 'like', 'header-%')->orWhere('filename', 'like', 'changes-%')->orWhere('filename', 'like', 'risk-%')->count())->toBe(0)
        ->and($github->body)->not->toContain('yak:risk')->not->toContain('Where the risk is');
});

it('writes nothing to a pull request that is closed or not Yak\'s', function (array $overrides, ?int $taskPullRequest): void {
    $this->task->update(['pr_number' => $taskPullRequest]);
    $github = mediaSyncGitHub(mediaSyncBody(), $overrides);

    mediaRunSync();

    expect($github->patches)->toBe(0)->and($github->labels)->toBe([]);
})->with([
    'closed' => [['state' => 'closed'], 9],
    'opened by a person' => [['user' => ['login' => 'ada-lovelace']], 9],
    'a person account named like the app' => [['user' => ['login' => 'yak-bot[bot]', 'type' => 'User']], 9],
    'no task with this number' => [[], 10],
]);

it('warns on the yak log when the pull request author is not Yak\'s bot', function (): void {
    $github = mediaSyncGitHub(mediaSyncBody(), ['user' => ['login' => 'ada-lovelace', 'type' => 'User']]);
    Log::shouldReceive('channel')->with('yak')->andReturnSelf();
    Log::shouldReceive('warning')->once()->withArgs(fn (string $message, array $context): bool => str_contains($message, 'the description was not synced because the pull request\'s author is not Yak\'s bot')
        && $context === ['repo' => 'acme/web', 'pr_number' => 9, 'author_login' => 'ada-lovelace', 'bot_login' => 'yak-bot[bot]']);

    mediaRunSync();

    expect($github->patches)->toBe(0);
});

it('syncs a pull request Yak opened as a person', function (): void {
    $this->task->forceFill(['pr_url' => 'https://github.com/acme/web/pull/9', 'pr_opened_at' => now()])->save();
    $github = mediaSyncGitHub(mediaSyncBody(), ['user' => ['login' => 'ada-lovelace', 'type' => 'User']]);

    mediaRunSync();

    expect($github->patches)->toBeGreaterThan(0)->and($github->labels)->toBe(['high']);
});

it('throws and writes nothing when it cannot confirm its bot login or the classifier errors', function (?string $botLogin, ?PullRequestRiskReport $report, string $message): void {
    $github = mediaSyncGitHub(mediaSyncBody(), report: $report);
    $github->botLogin = $botLogin;

    expect(fn () => mediaRunSync())->toThrow(RuntimeException::class, $message);
    expect($github->patches)->toBe(0)->and($github->labels)->toBe([]);
})->with([
    'bot login' => [null, null, 'could not confirm its own bot login'],
    'classifier' => ['yak-bot[bot]', fn () => PullRequestRiskReport::withoutReport('failed', 9, ConcernCheckFailure::ClassifierError), 'concern classifier failed'],
]);

it('retries a classifier error twice after waits for the lock, then writes the failed state', function (): void {
    config(['queue.default' => 'database']);
    $github = mediaSyncGitHub(mediaSyncBody(), report: PullRequestRiskReport::withoutReport('failed', 9, ConcernCheckFailure::ClassifierError));
    $job = new SyncPullRequestDescriptionJob('acme/web', 9);
    $runNext = function (): void {
        $this->travel(61)->seconds();
        Artisan::call('queue:work', ['--once' => true, '--sleep' => 0]);
    };
    $lock = Cache::lock((new WithoutOverlapping($job->uniqueId()))->getLockKey($job), 600);
    $lock->get();
    dispatch($job);

    $runNext();
    $runNext();
    $lock->release();
    expect(DB::table('jobs')->sole()->attempts)->toBe(2);

    $runNext();
    $runNext();
    expect($github->patches)->toBe(0)->and(DB::table('jobs')->count())->toBe(1);

    $runNext();
    expect($github->patches)->toBeGreaterThan(0)
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0);
});

it('syncs a thread repository pull request that has no task and places its header card', function (): void {
    $thread = mediaSyncThreadRow($this->task, 'changes');
    YakTask::factory()->create(['repo' => 'acme/web', 'thread_id' => $thread->id, 'pr_number' => null, 'author_name' => 'Ada', 'source' => 'manual']);
    $github = mediaSyncGitHub(mediaSyncBody());

    mediaRunSync();

    expect($github->body)->toContain('This change touches 1 of')
        ->and(mediaSection($github->body, 'risk'))->toContain('<img')
        ->and(mediaSection($github->body, 'header'))->toContain('<img', 'started by **Ada**');
});

it('finds no owner in a primary thread row, an external pull request task or a review task', function (): void {
    $this->task->update(['targets_external_pr' => true]);
    expect(OwnedPullRequest::find('acme/web', 9))->toBeNull();

    $this->task->update(['targets_external_pr' => false, 'mode' => 'review']);
    expect(OwnedPullRequest::find('acme/web', 9))->toBeNull();

    mediaSyncThreadRow($this->task, 'primary');
    expect(OwnedPullRequest::find('acme/web', 9))->toBeNull();
});

it('writes the poster as the first tile of a new screenshots block and empties the walkthrough block', function (): void {
    Storage::disk('artifacts')->put("{$this->task->id}/walkthrough-thumbnail.jpg", 'jpeg');
    Artifact::factory()->videoCut()->create(['yak_task_id' => $this->task->id]);
    $thumbnail = Artifact::factory()->videoThumbnail()->create(['yak_task_id' => $this->task->id, 'disk_path' => "{$this->task->id}/walkthrough-thumbnail.jpg"]);
    foreach (['a.png' => 'Orders page', 'b.png' => null] as $filename => $caption) {
        Artifact::factory()->create(['yak_task_id' => $this->task->id, 'filename' => $filename, 'disk_path' => "{$this->task->id}/{$filename}", 'caption' => $caption]);
    }
    $walkthrough = "<!-- yak:walkthrough -->\n[![Walkthrough, 0:00]({$thumbnail->publicUrl()})](" . route('walkthroughs.show', $this->task) . ")\n<!-- /yak:walkthrough -->";
    $github = mediaSyncGitHub(str_replace('<!-- yak:description -->', "{$walkthrough}\n\n<!-- yak:description -->", mediaSyncBody()));

    mediaRunSync();

    $poster = Artifact::where('yak_task_id', $this->task->id)->where('filename', 'like', 'poster-%')->sole();
    $rows = explode("\n\n", trim(Str::between(mediaSection($github->body, 'screenshots'), '<!-- yak:screenshots -->', '<!-- /yak:screenshots -->')));

    expect(trim(Str::between(mediaSection($github->body, 'walkthrough'), '<!-- yak:walkthrough -->', '<!-- /yak:walkthrough -->')))->toBe('')
        ->and($rows)->toHaveCount(2)
        ->and($rows[0])->toStartWith('<a href="' . route('walkthroughs.show', $this->task) . "\"><img src=\"{$poster->publicUrl()}\" alt=\"Walkthrough\" width=\"480\" align=\"top\"></a>&emsp;<img")
        ->toContain('title="Orders page"')
        ->and($rows[1])->toStartWith('<img')
        ->and($github->body)->not->toContain($thumbnail->publicUrl())
        ->and(strpos($github->body, '<!-- yak:screenshots -->'))->toBeGreaterThan(strpos($github->body, '<!-- /yak:walkthrough -->'))
        ->toBeLessThan(strpos($github->body, '<!-- yak:description -->'));
});

it('fills a missing patch from the compare diff before the risk check', function (): void {
    $github = mediaSyncGitHub(mediaSyncBody(), ['base' => ['sha' => 'base1']], fileCount: 1);
    $github->compareDiff = "diff --git a/app/File1.php b/app/File1.php\n--- a/app/File1.php\n+++ b/app/File1.php\n@@ -1 +1 @@\n-a\n+b\n";
    $github->head = 'head1';

    mediaRunSync();

    expect($github->checkedFiles[0]['patch'])->toContain('@@ -1 +1 @@');
});

it('writes the detail block the body has at the moment of the write', function (): void {
    $github = mediaSyncGitHub(str_replace('- Agent wrote this', '- Newer detail from a follow-up', mediaSyncBody()));
    $github->firstReadBody = mediaSyncBody();

    mediaRunSync();

    expect(mediaSection($github->body, 'changes'))->toContain('Newer detail from a follow-up')->not->toContain('Agent wrote this');
});

it('keeps what a person left in a changes block without a detail element', function (): void {
    $github = mediaSyncGitHub(str_replace(MEDIA_SYNC_DETAIL, 'A note a person wrote', mediaSyncBody()));

    mediaRunSync();

    expect(mediaSection($github->body, 'changes'))->toContain('A note a person wrote')->not->toContain('<img')
        ->and(mediaSection($github->body, 'risk'))->toContain('<img');
});
