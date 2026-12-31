<?php

use App\Ai\Agents\ConcernClassifier;
use App\Channels\GitHub\AppService;
use App\Models\PrReview;
use App\Models\Repository;
use App\Models\RepositoryConfigFile;
use App\Models\TelemetryEvent;
use App\Models\YakTask;
use App\Services\RepositoryConfig;
use App\Services\RepositoryConfigParser;
use Laravel\Ai\Ai;

const REPLAY_COLUMNS = ['PR', 'Title', 'Candidate', 'Change kind', 'Touched concerns', 'First reason'];

beforeEach(function () {
    configureFakeGitHubApp();
    fakeYakFiles(['risk-profile.yml' => concernsYaml()]);
});

function replayRepository(array $attributes = []): Repository
{
    return Repository::factory()->create(['github_full_name' => 'o/r', 'approval_level' => 3, 'pr_review_enabled' => true, ...$attributes]);
}

function storedReview(Repository $repository, int $number, int $priorFindings = 0, bool $hasTelemetry = true, array $severities = ['must_fix' => 0, 'should_fix' => 0]): PrReview
{
    $task = YakTask::factory()->create(['repo' => $repository->slug]);
    if ($hasTelemetry) {
        TelemetryEvent::create(['name' => 'review.submitted', 'yak_task_id' => $task->id, 'occurred_at' => now(), 'properties' => ['severities' => $severities, 'prior_findings' => $priorFindings]]);
    }

    return PrReview::factory()->create([
        'yak_task_id' => $task->id, 'repo' => $repository->slug, 'pr_number' => $number, 'verdict' => 'Approve', 'commit_sha_reviewed' => "head-{$number}",
        'risk_assessment' => ['mode' => 'shadow', 'candidate' => 'COMMENT', 'head_sha' => "head-{$number}", 'base_sha' => "base-{$number}"],
    ]);
}

/** A pull request that is long closed: the replay treats it as open. */
function replayGitHubAnswers(): void
{
    $github = test()->mock(AppService::class);
    $github->shouldReceive('appBotLogin')->andReturn('yak[bot]');
    $github->shouldReceive('getPullRequestOrFail')->andReturnUsing(fn (int $installation, string $repo, int $number): ?array => match ($number) {
        404 => null,
        500 => throw new RuntimeException('GitHub is down'),
        default => ['title' => "PR {$number}", 'user' => ['login' => 'human'], 'base' => ['ref' => 'main'], 'commits' => 0, 'state' => 'closed', 'draft' => true],
    });
    $github->shouldReceive('listPullRequestCommits')->andReturn([]);
    // The classifier caches by patch, so each comparison returns its own.
    $comparisons = 0;
    $github->shouldReceive('compareFilesOrFail')->andReturnUsing(function () use (&$comparisons): array {
        $comparisons++;

        return [['filename' => 'src/a.php', 'status' => 'modified', 'patch' => "@@ -1 +1 @@\n+change {$comparisons}"]];
    });
    $github->shouldNotReceive('hasRequiredStatusChecks');
    $github->shouldNotReceive('createPullRequestReview');
    $github->shouldNotReceive('dismissPullRequestReview');
}

/** The classifier is asked twice for each pull request, the newest first. */
function classifierAnswers(array ...$perPullRequest): void
{
    $answers = [];
    foreach ($perPullRequest as [$changeKind, $concern]) {
        $answer = ['touched_concerns' => $concern === null ? [] : [['name' => $concern, 'evidence' => 'x']], 'change_kind' => $changeKind, 'is_uncertain' => false];
        array_push($answers, $answer, $answer);
    }
    Ai::fakeAgent(ConcernClassifier::class, $answers);
}

it('replays the newest stored reviews through the policy without writing or posting', function () {
    $repository = replayRepository(['is_active' => false, 'pr_review_enabled' => false, 'config_commit_sha' => 'stale-sha']);
    foreach ([1, 2, 3] as $number) {
        storedReview($repository, $number);
    }
    replayGitHubAnswers();
    $concern = (new RepositoryConfigParser)->parse('risk-profile.yml', concernsYaml())['data']['concerns'][0]['name'];
    classifierAnswers(['behavior_change', $concern], ['no_runtime_change', null]);
    $before = $repository->fresh()->getAttributes();
    [$reviews, $configFiles, $github, $config] = [PrReview::count(), RepositoryConfigFile::count(), app(AppService::class), app(RepositoryConfig::class)];

    $this->artisan('yak:approval-replay', ['slug' => $repository->slug, '--limit' => 2])
        ->expectsTable(REPLAY_COLUMNS, [
            ['#3', 'PR 3', 'COMMENT', 'behavior_change', $concern, "Always needs a human: {$concern}"],
            ['#2', 'PR 2', 'APPROVE', 'no_runtime_change', '-', '-'],
        ])
        ->expectsTable(['Candidate', 'PRs'], [['APPROVE', 1], ['COMMENT', 1]])
        ->expectsTable(['Touched concern', 'PRs'], [[$concern, 1]])
        ->assertSuccessful();

    expect(PrReview::count())->toBe($reviews)
        ->and(RepositoryConfigFile::count())->toBe($configFiles)
        ->and($repository->fresh()->getAttributes())->toBe($before)
        ->and(app(AppService::class))->toBe($github)
        ->and(app(RepositoryConfig::class))->toBe($config);
});

it('uses --level for one run only', function () {
    $repository = replayRepository(['approval_level' => 2]);
    storedReview($repository, 1);
    replayGitHubAnswers();

    classifierAnswers(['behavior_change', null]);
    $this->artisan('yak:approval-replay', ['slug' => $repository->slug])->expectsTable(['Candidate', 'PRs'], [['COMMENT', 1]])->assertSuccessful();
    classifierAnswers(['behavior_change', null]);
    $this->artisan('yak:approval-replay', ['slug' => $repository->slug, '--level' => 5])->expectsTable(['Candidate', 'PRs'], [['APPROVE', 1]])->assertSuccessful();

    expect($repository->fresh()->approval_level)->toBe(2);
});

it('holds a review with findings and says why others could not be replayed', function () {
    $repository = replayRepository();
    storedReview($repository, 500);
    storedReview($repository, 404);
    storedReview($repository, 3, hasTelemetry: false);
    storedReview($repository, 2, priorFindings: 2);
    replayGitHubAnswers();

    $this->artisan('yak:approval-replay', ['slug' => $repository->slug])
        ->expectsTable(REPLAY_COLUMNS, [
            ['#2', 'PR 2', 'COMMENT', '-', '-', 'An earlier finding is still open.'],
            ['#3', '-', 'UNAVAILABLE', '-', '-', 'Stored check is missing its base commit or telemetry.'],
            ['#404', '-', 'UNAVAILABLE', '-', '-', 'Pull request or commits no longer exist.'],
            ['#500', '-', 'UNAVAILABLE', '-', '-', 'GitHub request failed.'],
        ])->assertSuccessful();
});

it('counts the findings of the stored review by severity', function () {
    $repository = replayRepository(['approval_level' => 5]);
    storedReview($repository, 1, severities: ['must_fix' => 1]);
    replayGitHubAnswers();

    $this->artisan('yak:approval-replay', ['slug' => $repository->slug])->expectsTable(['Candidate', 'PRs'], [['REQUEST_CHANGES', 1]])->assertSuccessful();
});

it('refuses an unknown repository, level or limit', function (array $arguments, string $message) {
    $repository = replayRepository();

    $this->artisan('yak:approval-replay', ['slug' => $repository->slug, ...$arguments])->expectsOutputToContain($message)->assertFailed();
})->with([
    [['slug' => 'nobody/nothing'], 'Unknown repository.'],
    [['--level' => '0'], 'The level must be 1 to 5.'],
    [['--level' => '6'], 'The level must be 1 to 5.'],
    [['--level' => 'x'], 'The level must be 1 to 5.'],
    [['--limit' => '0'], 'The limit must be a positive integer.'],
    [['--limit' => 'abc'], 'The limit must be a positive integer.'],
]);

it('says so when there is nothing to replay', function () {
    $this->artisan('yak:approval-replay', ['slug' => replayRepository()->slug])->expectsOutputToContain('No full checks to replay.')->assertSuccessful();
});

it('takes a local concerns file of version 2 and no other', function () {
    $repository = replayRepository(['approval_level' => 5]);
    storedReview($repository, 1);
    replayGitHubAnswers();
    classifierAnswers(['behavior_change', 'Local only concern']);
    $path = tempnam(sys_get_temp_dir(), 'concerns');

    try {
        file_put_contents($path, "version: 2\nconcerns:\n  - name: Local only concern\n    approval: always_human\n    description: A concern from the local file.\n");
        $this->artisan('yak:approval-replay', ['slug' => $repository->slug, '--concerns' => $path])
            ->expectsTable(REPLAY_COLUMNS, [['#1', 'PR 1', 'COMMENT', 'behavior_change', 'Local only concern', 'Always needs a human: Local only concern']])
            ->assertSuccessful();

        file_put_contents($path, versionOneRiskProfileYaml());
        $this->artisan('yak:approval-replay', ['slug' => $repository->slug, '--concerns' => $path])->expectsOutputToContain('Not a valid concerns file')->assertFailed();
        $this->artisan('yak:approval-replay', ['slug' => $repository->slug, '--concerns' => "{$path}.missing"])->expectsOutputToContain('Cannot read')->assertFailed();
    } finally {
        unlink($path);
    }
});
