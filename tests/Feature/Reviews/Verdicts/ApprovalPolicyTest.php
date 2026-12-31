<?php

use App\Ai\Agents\ConcernClassifier;
use App\Channels\GitHub\AppService;
use App\DataTransferObjects\ParsedPriorFinding;
use App\DataTransferObjects\ParsedReview;
use App\DataTransferObjects\ReviewFinding;
use App\Enums\ThreadSource;
use App\Models\PrReview;
use App\Models\PrReviewComment;
use App\Models\PrReviewFinding;
use App\Models\Repository;
use App\Models\ReviewAddressRound;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\ReviewApprovalPolicy;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Ai\Ai;

const REVIEWS_G3_PR = 'https://github.com/acme/api/pull/42';
const REVIEWS_G3_BILLING = 'Customer charges and Stripe writes';
const REVIEWS_G3_METERING = 'Usage metering and credit accounting';

function reviewsG3Review(array $findings = [], array $priorFindings = [], string $verdict = 'Approve'): ParsedReview
{
    return new ParsedReview('Summary.', $verdict, 'Verified.', $findings, $priorFindings);
}

function reviewsG3Answer(string $kind = 'presentation_or_internal', array $touched = []): array
{
    return ['touched_concerns' => $touched, 'change_kind' => $kind, 'is_uncertain' => false];
}

function reviewsG3Files(string ...$paths): array
{
    return array_map(fn (string $path): array => ['filename' => $path, 'status' => 'modified', 'patch' => '+x'], $paths ?: ['app/Thing.php']);
}

function reviewsG3Evaluate(array $files, ParsedReview $review, array $metadata = []): array
{
    return app(ReviewApprovalPolicy::class)->evaluate(
        test()->repo, $review,
        array_merge(['pr_number' => 42, 'head_sha' => 'head', 'base_ref' => 'main', 'review_scope' => 'full', 'author' => 'alice', 'pr_url' => REVIEWS_G3_PR], $metadata),
        $files,
    );
}

function reviewsG3Classifier(string $kind = 'presentation_or_internal', array $touched = []): void
{
    Cache::flush();
    Ai::fakeAgent(ConcernClassifier::class, [reviewsG3Answer($kind, $touched), reviewsG3Answer($kind, $touched)]);
}

beforeEach(function () {
    config(['ai.providers.anthropic.key' => 'sk-ant-test']);
    $this->repo = Repository::factory()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api', 'pr_review_enabled' => true, 'is_active' => true]);
    $this->repo->setApproval(5, 'shadow', null);
    fakeYakFiles(['risk-profile.yml' => concernsYaml()]);
    $this->github = mock(AppService::class);
    $this->github->shouldReceive('appBotLogin')->andReturn('yak[bot]');
    $this->livePullRequest = [
        'state' => 'open', 'draft' => false, 'auto_merge' => null, 'changed_files' => 1, 'commits' => 1,
        'head' => ['sha' => 'head', 'repo' => ['full_name' => 'acme/api']],
        'base' => ['ref' => 'main', 'repo' => ['full_name' => 'acme/api']], 'user' => ['login' => 'alice'],
    ];
    $this->github->shouldReceive('getPullRequestOrFail')->andReturnUsing(fn () => $this->livePullRequest)->byDefault();
    $this->github->shouldReceive('hasRequiredStatusChecks')->andReturn(true)->byDefault();
    $this->pullRequestCommits = [['author' => ['login' => 'alice'], 'commit' => ['author' => ['email' => 'alice@example.com'], 'committer' => ['email' => 'noreply@github.com'], 'message' => 'Split warnings']]];
    $this->github->shouldReceive('listPullRequestCommits')->andReturnUsing(fn () => $this->pullRequestCommits)->byDefault();
    app()->instance(AppService::class, $this->github);
});

it('stays off at level 1 and for inactive repositories', function () {
    $this->repo->setApproval(1, 'shadow', null);
    $decision = reviewsG3Evaluate(reviewsG3Files(), reviewsG3Review());
    expect($decision['mode'])->toBe('off')->and($decision['event'])->toBe('COMMENT')->and($decision['reasons'])->toBe([]);

    $this->repo->setApproval(5, 'enforce', null);
    $this->repo->update(['is_active' => false]);
    expect(reviewsG3Evaluate(reviewsG3Files(), reviewsG3Review())['mode'])->toBe('off');
});

it('holds a pull request Yak opened with no person behind the work', function (array $thread) {
    expect(reviewsG3Evaluate(reviewsG3Files(), reviewsG3Review(), ['author' => 'Yak[bot]'])['reasons'])->toBe(['Yak opened this pull request on its own.']);

    ThreadRepository::factory()->for(Thread::factory()->state($thread))->create(['repo' => 'acme/api', 'pull_request_number' => 42, 'pull_request_url' => REVIEWS_G3_PR, 'pull_request_opened_by_yak' => true]);

    $decision = reviewsG3Evaluate(reviewsG3Files(), reviewsG3Review());
    expect($decision['reasons'])->toBe(['Yak opened this pull request on its own.']);
})->with([
    'no creator' => [[]],
    'automation' => [fn () => ['created_by_user_id' => User::factory()->create()->id, 'source' => ThreadSource::Automation]],
]);

it('holds a pull request an automation thread also opened, next to a person\'s thread', function () {
    foreach ([ThreadSource::Linear, ThreadSource::Automation] as $source) {
        ThreadRepository::factory()->for(Thread::factory()->state(['created_by_user_id' => User::factory()->create()->id, 'source' => $source]))
            ->create(['repo' => 'acme/api', 'pull_request_number' => 42, 'pull_request_url' => REVIEWS_G3_PR, 'pull_request_opened_by_yak' => true]);
    }

    expect(reviewsG3Evaluate(reviewsG3Files(), reviewsG3Review())['reasons'])->toBe(['Yak opened this pull request on its own.']);
});

it('treats a pull request a person asked Yak for like their own', function (string $author) {
    ThreadRepository::factory()->for(Thread::factory()->state(['created_by_user_id' => User::factory()->create()->id, 'source' => ThreadSource::Linear]))
        ->create(['repo' => 'acme/api', 'pull_request_number' => 42, 'pull_request_url' => REVIEWS_G3_PR, 'pull_request_opened_by_yak' => true]);
    $this->livePullRequest['user']['login'] = $author;
    $this->repo->setApproval(5, 'enforce', null);
    reviewsG3Classifier();

    expect(reviewsG3Evaluate(reviewsG3Files(), reviewsG3Review(), ['author' => $author]))->toMatchArray(['event' => 'APPROVE', 'reasons' => []]);
    expect(reviewsG3Evaluate(reviewsG3Files(), reviewsG3Review([new ReviewFinding('app/Thing.php', 3, 'must_fix', 'Bug', 'Broken.')]), ['author' => $author])['event'])->toBe('REQUEST_CHANGES');
})->with(['opened as the person' => 'alice', 'opened as the bot' => 'yak[bot]']);

it('holds a pull request with a commit Yak wrote or co-authored', function (array $commit) {
    config(['yak.git_user_email' => 'yak@noreply.github.com']);
    $this->livePullRequest['commits'] = 2;
    $this->pullRequestCommits[] = array_replace_recursive(['author' => ['login' => 'alice'], 'commit' => ['author' => ['email' => 'alice@example.com'], 'committer' => ['email' => 'alice@example.com'], 'message' => 'Fix it']], $commit);
    reviewsG3Classifier();

    expect(reviewsG3Evaluate(reviewsG3Files(), reviewsG3Review())['reasons'])->toBe(['Yak wrote commits on this pull request.']);
})->with([
    'bot account' => [['author' => ['login' => 'Yak[bot]']]],
    'author email' => [['commit' => ['author' => ['email' => 'Yak@noreply.github.com']]]],
    'committer email' => [['commit' => ['committer' => ['email' => 'yak@noreply.github.com']]]],
    'co-author trailer' => [['commit' => ['message' => "Fix it\n\nCo-authored-by: Yak <yak@noreply.github.com>"]]],
]);

function reviewsG3YakCommit(string $committedAt): array
{
    return ['author' => ['login' => null], 'commit' => ['author' => ['email' => 'yak@noreply.github.com'], 'committer' => ['email' => 'yak@noreply.github.com', 'date' => $committedAt], 'message' => 'Fix it']];
}

it('holds Yak commits on a pull request a person opened, even ones a person asked for', function (callable $setUp, string $committedAt) {
    config(['yak.git_user_email' => 'yak@noreply.github.com']);
    $this->livePullRequest['commits'] = 2;
    $this->pullRequestCommits[] = reviewsG3YakCommit($committedAt);
    $setUp($this);
    reviewsG3Classifier();

    expect(reviewsG3Evaluate(reviewsG3Files(), reviewsG3Review())['reasons'])->toBe(['Yak wrote commits on this pull request.']);
})->with([
    'a follow-up with no requester of its own' => [function () {
        $root = YakTask::factory()->create(['pr_url' => REVIEWS_G3_PR, 'targets_external_pr' => true, 'author_user_id' => User::factory()->create()->id, 'created_at' => now()->subHour()]);
        YakTask::factory()->create(['pr_url' => REVIEWS_G3_PR, 'targets_external_pr' => true, 'parent_task_id' => $root->id, 'created_at' => now()->subHour()]);
    }, now()->subMinutes(5)->toIso8601String()],
    'no recorded task' => [fn () => null, now()->subMinutes(5)->toIso8601String()],
    'only an answer-only task' => [fn () => YakTask::factory()->create(['pr_url' => REVIEWS_G3_PR, 'targets_external_pr' => true, 'answer_only' => true, 'author_user_id' => User::factory()->create()->id, 'created_at' => now()->subHour()]), now()->subMinutes(5)->toIso8601String()],
    'a commit from before the task, as on a stacked branch' => [fn () => YakTask::factory()->create(['pr_url' => REVIEWS_G3_PR, 'targets_external_pr' => true, 'author_user_id' => User::factory()->create()->id, 'created_at' => now()->subMinutes(10)]), now()->subDay()->toIso8601String()],
    'a commit after a task that ended without a finish time' => [fn () => DB::table('tasks')->where('id', YakTask::factory()->failed()->create(['pr_url' => REVIEWS_G3_PR, 'targets_external_pr' => true, 'author_user_id' => User::factory()->create()->id, 'created_at' => now()->subHour()])->id)->update(['completed_at' => null, 'updated_at' => now()->subMinutes(50)]), now()->subMinutes(5)->toIso8601String()],
    'a follow-up that only copies its head\'s starter' => [function () {
        $starter = User::factory()->create()->id;
        $root = YakTask::factory()->create(['pr_url' => REVIEWS_G3_PR, 'started_by_user_id' => $starter, 'created_at' => now()->subHour()]);
        YakTask::factory()->create(['pr_url' => REVIEWS_G3_PR, 'parent_task_id' => $root->id, 'started_by_user_id' => $starter, 'created_at' => now()->subHour()]);
    }, now()->subMinutes(5)->toIso8601String()],
    'one of two Yak commits outside every run' => [function ($test) {
        YakTask::factory()->create(['pr_url' => REVIEWS_G3_PR, 'targets_external_pr' => true, 'author_user_id' => User::factory()->create()->id, 'created_at' => now()->subMinutes(10), 'completed_at' => now()->subMinutes(2)]);
        $test->livePullRequest['commits'] = 3;
        $test->pullRequestCommits[] = reviewsG3YakCommit(now()->subMinutes(5)->toIso8601String());
    }, now()->subDay()->toIso8601String()],
    'a commit with no date' => [fn () => YakTask::factory()->create(['pr_url' => REVIEWS_G3_PR, 'targets_external_pr' => true, 'author_user_id' => User::factory()->create()->id, 'created_at' => now()->subMinutes(10)]), ''],
]);

it('approves a pull request a person opened when Yak only pushed review fixes to it', function (array $shas, array $round, string $author, array $reasons) {
    config(['yak.git_user_email' => 'yak@noreply.github.com']);
    $this->livePullRequest['commits'] = 1 + count($shas);
    $this->livePullRequest['user']['login'] = $author;
    array_push($this->pullRequestCommits, ...array_map(fn (string $sha): array => ['sha' => $sha, ...reviewsG3YakCommit(now()->toIso8601String())], $shas));
    ReviewAddressRound::factory()->create(['repo' => 'acme/api', 'pr_number' => 42, 'pr_url' => REVIEWS_G3_PR, ...$round]);
    reviewsG3Classifier();

    expect(reviewsG3Evaluate(reviewsG3Files(), reviewsG3Review(), ['author' => $author])['reasons'])->toBe($reasons);
})->with([
    'only review fixes' => [['f1', 'f2'], ['pushed_shas' => ['f1', 'f2']], 'alice', []],
    'one other commit by Yak' => [['f1', 'x1'], ['pushed_shas' => ['f1']], 'alice', ['Yak wrote commits on this pull request.']],
    'only the sha the agent gave' => [['f1'], ['sha' => 'f1', 'pushed_shas' => null], 'alice', ['Yak wrote commits on this pull request.']],
    'fixes of another pull request' => [['f1'], ['pr_number' => 43, 'pushed_shas' => ['f1']], 'alice', ['Yak wrote commits on this pull request.']],
    'a pull request Yak opened' => [['f1'], ['pushed_shas' => ['f1']], 'yak[bot]', ['Yak opened this pull request on its own.']],
]);

it('holds when not every pull request commit could be read', function (callable $change) {
    $change($this);
    reviewsG3Classifier();

    expect(reviewsG3Evaluate(reviewsG3Files(), reviewsG3Review())['reasons'])->toBe(['Could not verify the pull request commits.']);
})->with([
    'listing throws' => [fn ($test) => $test->github->shouldReceive('listPullRequestCommits')->andThrow(new RuntimeException('GitHub down'))],
    'error returns an empty list' => [fn ($test) => $test->pullRequestCommits = []],
    'listing stops at 250' => [fn ($test) => $test->livePullRequest['commits'] = 300],
    'commit count missing' => [function ($test) {
        unset($test->livePullRequest['commits']);
    }],
]);

it('holds without a concerns file', function () {
    fakeYakFiles([]);
    expect(reviewsG3Evaluate(reviewsG3Files(), reviewsG3Review())['reasons'])
        ->toBe(['No concerns file (.yak/risk-profile.yml) on the default branch.']);
});

it('holds without required status checks', function () {
    $this->github->shouldReceive('hasRequiredStatusChecks')->andReturn(false);
    $decision = reviewsG3Evaluate(reviewsG3Files(), reviewsG3Review());
    expect($decision['reasons'])->toBe(['Branch protection on main has no required status checks.'])
        ->and($decision['observed']['required_checks_present'])->toBeFalse();
});

it('holds with a distinct reason when branch protection cannot be read', function () {
    $this->github->shouldReceive('hasRequiredStatusChecks')->andThrow(new RuntimeException('403'));
    $decision = reviewsG3Evaluate(reviewsG3Files(), reviewsG3Review());
    expect($decision['reasons'])->toBe(['Could not read branch protection on main.'])
        ->and($decision['observed']['required_checks_present'])->toBeNull();
});

it('holds Yak config, CI, migrations and environment files, removed and renamed ones too, without asking the classifier', function () {
    Ai::fakeAgent(ConcernClassifier::class, [reviewsG3Answer()]);
    foreach ([
        ['filename' => '.env', 'status' => 'modified'],
        ['filename' => '.yak/risk-profile.yml', 'status' => 'modified'],
        ['filename' => 'database/migrations/2026_01_01_000000_x.php', 'status' => 'added'],
        ['filename' => '.github/workflows/ci.yml', 'status' => 'modified'],
        ['filename' => '.github/workflows/old.yml', 'status' => 'removed'],
        ['filename' => 'app/Other.php', 'previous_filename' => 'config/auth.php', 'status' => 'renamed'],
    ] as $file) {
        $decision = reviewsG3Evaluate([$file + ['patch' => '+x']], reviewsG3Review());
        $held = $file['previous_filename'] ?? $file['filename'];

        expect($decision['reasons'])->toBe(["Always needs a human: {$held}"])->and($decision['classification'])->toBeNull();
    }
    ConcernClassifier::assertNeverPrompted();
});

it('lets business and dependency paths through the floor', function () {
    foreach (['config/billing.php', 'composer.json', 'routes/web.php', 'app/Support/InvoicePolicy.php'] as $path) {
        reviewsG3Classifier();

        expect(reviewsG3Evaluate(reviewsG3Files($path), reviewsG3Review())['reasons'])->toBe([]);
    }
});

it('holds a file the review path excludes skip, and never calls the classifier', function () {
    Ai::fakeAgent(ConcernClassifier::class, [reviewsG3Answer()]);
    $this->livePullRequest['changed_files'] = 2;
    $decision = reviewsG3Evaluate(reviewsG3Files('app/Thing.php', 'public/build/app.js'), reviewsG3Review());
    expect($decision['reasons'])->toBe(['Not checked by Yak: public/build/app.js'])->and($decision['classification'])->toBeNull();

    $this->repo->update(['pr_review_path_excludes' => ['generated/**']]);
    $this->livePullRequest['changed_files'] = 1;
    expect(reviewsG3Evaluate(reviewsG3Files('generated/schema.php'), reviewsG3Review())['reasons'])->toBe(['Not checked by Yak: generated/schema.php']);
    ConcernClassifier::assertNeverPrompted();
});

it('holds an unclean review', function () {
    Ai::fakeAgent(ConcernClassifier::class, [reviewsG3Answer()]);
    foreach ([
        [reviewsG3Review([new ReviewFinding('app/Thing.php', 1, 'should_fix', 'Tests', 'Missing.')]), [], 'The check has findings.'],
        [reviewsG3Review(verdict: 'Request changes'), [], 'The verdict of the check is not a clean approval.'],
        [reviewsG3Review(), ['review_scope' => 'incremental'], 'Yak has not read the whole pull request yet; ask it to check again.'],
        [reviewsG3Review(priorFindings: [new ParsedPriorFinding(1, 'still_outstanding', '')]), [], 'An earlier finding is still open.'],
        [reviewsG3Review(priorFindings: [new ParsedPriorFinding(1, 'untouched', '')]), [], 'An earlier finding is still open.'],
    ] as [$review, $metadata, $reason]) {
        expect(reviewsG3Evaluate(reviewsG3Files(), $review, $metadata)['reasons'])->toContain($reason);
    }
    ConcernClassifier::assertNeverPrompted();
});

it('approves a review of new commits when the reviews before it read the rest', function (array $first, array $second, bool $isWhole) {
    reviewsG3Classifier();
    PrReview::factory()->create(['pr_url' => REVIEWS_G3_PR, 'commit_sha_reviewed' => 'one', 'review_scope' => 'full', ...$first]);
    PrReview::factory()->create(['pr_url' => REVIEWS_G3_PR, 'commit_sha_reviewed' => 'two', 'review_scope' => 'incremental', 'incremental_base_sha' => 'one', ...$second]);

    $decision = reviewsG3Evaluate(reviewsG3Files(), reviewsG3Review(), ['review_scope' => 'incremental', 'incremental_base_sha' => 'two']);

    expect($decision['candidate'])->toBe($isWhole ? 'APPROVE' : 'COMMENT');
})->with([
    'every commit read' => [['dismissed_at' => '2026-01-01'], ['deep_review' => ['status' => 'done']], true],
    'a gap between two reviews' => [[], ['incremental_base_sha' => 'zero'], false],
    'a deep review that failed' => [['deep_review' => ['status' => 'failed']], [], false],
    'a deep review that a newer round cancelled' => [[], ['deep_review' => ['status' => 'cancelled']], false],
]);

it('holds when the concern check is uncertain or failed', function () {
    Ai::fakeAgent(ConcernClassifier::class, [['touched_concerns' => [], 'change_kind' => 'no_runtime_change', 'is_uncertain' => true], reviewsG3Answer()]);
    expect(reviewsG3Evaluate(reviewsG3Files(), reviewsG3Review())['reasons'])->toBe(['Concern check is uncertain.']);

    $files = [['filename' => 'a.php', 'status' => 'modified']];
    expect(reviewsG3Evaluate($files, reviewsG3Review())['reasons'])->toBe(['Diff for a.php is not available.']);
});

it('fills a patch GitHub left out from the compare diff, and holds a file with no text hunks', function () {
    $this->livePullRequest['base']['sha'] = 'base';
    $this->livePullRequest['changed_files'] = 2;
    $this->github->shouldReceive('getCompareDiff')->with(Mockery::any(), 'acme/api', 'base', 'head')->andReturn(implode("\n", [
        'diff --git a/tests/.pest/shards.json b/tests/.pest/shards.json',
        'index 1111111..2222222 100644',
        '--- a/tests/.pest/shards.json',
        '+++ b/tests/.pest/shards.json',
        '@@ -1 +1 @@',
        '-{"a": 1}',
        '+{"a": 2}',
        'diff --git a/logo.png b/logo.png',
        'Binary files a/logo.png and b/logo.png differ',
        '',
    ]));
    $files = [['filename' => 'tests/.pest/shards.json', 'status' => 'modified'], ['filename' => 'app/Thing.php', 'status' => 'modified', 'patch' => '+x']];

    reviewsG3Classifier('no_runtime_change');
    expect(reviewsG3Evaluate($files, reviewsG3Review())['candidate'])->toBe('APPROVE');
    ConcernClassifier::assertPrompted(fn ($prompt) => $prompt->contains("@@ -1 +1 @@\n-{\"a\": 1}\n+{\"a\": 2}"));

    $files[1] = ['filename' => 'logo.png', 'status' => 'modified'];
    expect(reviewsG3Evaluate($files, reviewsG3Review())['reasons'])->toBe(['Diff for logo.png is not available.']);
});

it('approves a clean behavior change at level 5, only as a comment in shadow', function () {
    reviewsG3Classifier('behavior_change');
    $decision = reviewsG3Evaluate(reviewsG3Files(), reviewsG3Review());
    expect($decision['candidate'])->toBe('APPROVE')->and($decision['event'])->toBe('COMMENT')
        ->and($decision['classification']['change_kind'])->toBe('behavior_change')
        ->and($decision['level'])->toBe(5)->and($decision['concerns_version'])->not->toBeNull()
        ->and($decision['observed'])->not->toHaveKey('dismisses_stale_reviews');

    $this->repo->setApproval(5, 'enforce', null);
    reviewsG3Classifier('behavior_change');
    expect(reviewsG3Evaluate(reviewsG3Files(), reviewsG3Review())['event'])->toBe('APPROVE');
});

it('allows behavior changes at level 4 only with a test file', function () {
    $this->repo->setApproval(4, 'enforce', null);
    reviewsG3Classifier('behavior_change');
    $decision = reviewsG3Evaluate(reviewsG3Files(), reviewsG3Review());
    expect($decision['event'])->toBe('COMMENT')->and($decision['reasons'])->toBe(['DEFCON 4 does not cover behavior_change changes.']);

    reviewsG3Classifier('behavior_change');
    $this->livePullRequest['changed_files'] = 2;
    $decision = reviewsG3Evaluate(reviewsG3Files('app/Thing.php', 'tests/Feature/XTest.php'), reviewsG3Review());
    expect($decision['event'])->toBe('APPROVE')->and($decision['observed']['has_test_change'])->toBeTrue();
});

it('does not count a removed test file as a test change', function () {
    $this->repo->setApproval(4, 'enforce', null);
    reviewsG3Classifier('behavior_change');
    $files = [...reviewsG3Files(), ['filename' => 'tests/Feature/XTest.php', 'status' => 'removed', 'patch' => '-x']];
    expect(reviewsG3Evaluate($files, reviewsG3Review())['event'])->toBe('COMMENT');
});

it('fits the change kind to levels 2 and 3', function () {
    $this->repo->setApproval(3, 'enforce', null);
    reviewsG3Classifier('presentation_or_internal');
    expect(reviewsG3Evaluate(reviewsG3Files(), reviewsG3Review())['event'])->toBe('APPROVE');
    reviewsG3Classifier('behavior_change');
    expect(reviewsG3Evaluate(reviewsG3Files(), reviewsG3Review())['reasons'])->toBe(['DEFCON 3 does not cover behavior_change changes.']);

    $this->repo->setApproval(2, 'enforce', null);
    reviewsG3Classifier('presentation_or_internal');
    expect(reviewsG3Evaluate(reviewsG3Files(), reviewsG3Review())['reasons'])->toBe(['DEFCON 2 does not cover presentation_or_internal changes.']);
    reviewsG3Classifier('no_runtime_change');
    expect(reviewsG3Evaluate(reviewsG3Files(), reviewsG3Review())['event'])->toBe('APPROVE');
});

it('holds a touched always_human concern, and a when_tested one without a test change', function () {
    $this->repo->setApproval(5, 'enforce', null);
    reviewsG3Classifier('behavior_change', [['name' => REVIEWS_G3_BILLING, 'evidence' => 'charges']]);
    expect(reviewsG3Evaluate(reviewsG3Files('tests/Feature/XTest.php'), reviewsG3Review())['reasons'])->toBe(['Always needs a human: ' . REVIEWS_G3_BILLING]);

    reviewsG3Classifier('behavior_change', [['name' => REVIEWS_G3_METERING, 'evidence' => 'meter']]);
    expect(reviewsG3Evaluate(reviewsG3Files(), reviewsG3Review())['reasons'])->toBe(['Touches ' . REVIEWS_G3_METERING . ' without a test change.']);

    reviewsG3Classifier('behavior_change', [['name' => REVIEWS_G3_METERING, 'evidence' => 'meter']]);
    $this->livePullRequest['changed_files'] = 2;
    expect(reviewsG3Evaluate(reviewsG3Files('app/Thing.php', 'tests/Feature/XTest.php'), reviewsG3Review())['event'])->toBe('APPROVE');
});

it('requests changes for a visible must_fix finding in enforce only', function () {
    $review = reviewsG3Review([new ReviewFinding('app/Thing.php', 1, 'must_fix', 'Correctness', 'Broken.')]);
    $this->repo->setApproval(5, 'enforce', null);
    expect(reviewsG3Evaluate(reviewsG3Files(), $review)['event'])->toBe('REQUEST_CHANGES');
    expect(reviewsG3Evaluate(reviewsG3Files(), $review, ['author' => 'yak[bot]'])['event'])->toBe('COMMENT');

    $this->repo->setApproval(5, 'shadow', null);
    $decision = reviewsG3Evaluate(reviewsG3Files(), $review);
    expect($decision['candidate'])->toBe('REQUEST_CHANGES')->and($decision['event'])->toBe('COMMENT');
});

it('holds when the pull request author is unknown', function (bool $keyPresent) {
    Ai::fakeAgent(ConcernClassifier::class, [reviewsG3Answer()]);
    $metadata = ['pr_number' => 42, 'head_sha' => 'head', 'base_ref' => 'main', 'review_scope' => 'full'];
    if ($keyPresent) {
        $metadata['author'] = '';
    }
    $decision = app(ReviewApprovalPolicy::class)->evaluate($this->repo, reviewsG3Review(), $metadata, reviewsG3Files());
    expect($decision['candidate'])->not->toBe('APPROVE')->and($decision['reasons'])->toBe(['Pull request author is unknown.']);
    ConcernClassifier::assertNeverPrompted();
})->with([true, false]);

it('holds when the live pull request no longer matches the review', function () {
    Ai::fakeAgent(ConcernClassifier::class, [reviewsG3Answer()]);
    $unchanged = $this->livePullRequest;
    // The rows that replace what GitHub answers come after the ones that only change the pull request.
    foreach ([
        [fn ($t) => $t->livePullRequest['head']['sha'] = 'new', 'Pull request changed since the check; Yak will check again.'],
        [fn ($t) => $t->livePullRequest['base']['ref'] = 'dev', 'Pull request changed since the check; Yak will check again.'],
        [fn ($t) => $t->livePullRequest['state'] = 'closed', 'Pull request is not open.'],
        [fn ($t) => $t->livePullRequest['draft'] = true, 'Pull request is a draft.'],
        [fn ($t) => $t->livePullRequest['auto_merge'] = ['enabled_by' => []], 'Pull request has auto-merge on.'],
        [fn ($t) => $t->livePullRequest['head']['repo']['full_name'] = 'x/api', 'Pull request comes from a fork.'],
        [fn ($t) => $t->livePullRequest['changed_files'] = 2, 'Changed file list is incomplete.'],
        [fn ($t) => $t->github->shouldReceive('getPullRequestOrFail')->andReturn(null), 'Could not verify the pull request on GitHub.'],
        [fn ($t) => $t->github->shouldReceive('getPullRequestOrFail')->andThrow(new RuntimeException('500')), 'Could not verify the pull request on GitHub.'],
        [fn ($t) => $t->livePullRequest['user']['login'] = 'yak[bot]', 'Yak opened this pull request on its own.'],
        [fn ($t) => $t->livePullRequest['user'] = [], 'Pull request author is unknown.'],
    ] as [$change, $reason]) {
        $this->livePullRequest = $unchanged;
        $change($this);
        $decision = reviewsG3Evaluate(reviewsG3Files(), reviewsG3Review());

        expect($decision['candidate'])->not->toBe('APPROVE')->and($decision['reasons'])->toBe([$reason]);
    }
    ConcernClassifier::assertNeverPrompted();
});

function reviewsG3EarlierComment(?string $status, int $commentId = 900, string $severity = 'should_fix'): void
{
    $review = PrReview::factory()->create(['repo' => 'acme/api', 'pr_number' => 42, 'pr_url' => REVIEWS_G3_PR]);
    PrReviewComment::factory()->create(['pr_review_id' => $review->id, 'github_comment_id' => $commentId, 'resolution_status' => $status, 'severity' => $severity]);
}

function reviewsG3Threads(bool $isResolved, int $commentId = 900): void
{
    test()->github->shouldReceive('listReviewThreads')->andReturn([['is_resolved' => $isResolved, 'comment_database_ids' => [$commentId]]]);
}

it('holds while an earlier finding the reviewer omitted is still open', function (?string $status) {
    reviewsG3EarlierComment($status);
    reviewsG3Threads(false);
    Ai::fakeAgent(ConcernClassifier::class, [reviewsG3Answer()]);

    expect(reviewsG3Evaluate(reviewsG3Files(), reviewsG3Review())['reasons'])->toContain('An earlier Yak finding is still open.');
    ConcernClassifier::assertNeverPrompted();
})->with([null, 'untouched', 'still_outstanding']);

it('holds an unresolved-by-Yak finding even when its GitHub thread is resolved', function (?string $status) {
    reviewsG3EarlierComment($status);
    $this->github->shouldReceive('listReviewThreads')->andReturn([['is_resolved' => true, 'comment_database_ids' => [900]]]);
    Ai::fakeAgent(ConcernClassifier::class, [reviewsG3Answer()]);

    expect(reviewsG3Evaluate(reviewsG3Files(), reviewsG3Review())['reasons'])->toContain('An earlier Yak finding is still open.');
    ConcernClassifier::assertNeverPrompted();
})->with([null, 'untouched', 'still_outstanding']);

it('holds an earlier finding the reviewer reports as still outstanding', function () {
    reviewsG3EarlierComment('fixed', 900);
    reviewsG3EarlierComment(null, 901);
    $review = reviewsG3Review(priorFindings: [new ParsedPriorFinding(901, 'still_outstanding', '')]);

    expect(reviewsG3Evaluate(reviewsG3Files(), $review)['reasons'])->toContain('An earlier finding is still open.');
});

it('approves when Yak recorded every earlier finding as closed or reports it closed now, resolved threads or not', function () {
    reviewsG3EarlierComment('fixed', 900);
    reviewsG3EarlierComment('withdrawn', 901);
    reviewsG3EarlierComment('still_outstanding', 902);
    reviewsG3EarlierComment(null, 903);
    reviewsG3Classifier();
    $review = reviewsG3Review(priorFindings: [new ParsedPriorFinding(902, 'fixed', ''), new ParsedPriorFinding(903, 'withdrawn', '')]);

    expect(reviewsG3Evaluate(reviewsG3Files(), $review)['candidate'])->toBe('APPROVE');
});

it('counts a won\'t-fix should-fix or nit finding as closed', function (string $severity) {
    reviewsG3EarlierComment('wont_fix', severity: $severity);
    reviewsG3Classifier();

    expect(reviewsG3Evaluate(reviewsG3Files(), reviewsG3Review())['candidate'])->toBe('APPROVE');
})->with(['should_fix', 'consider']);

it('holds a won\'t-fix must-fix finding for a person to approve', function () {
    reviewsG3EarlierComment('wont_fix', severity: 'must_fix');
    reviewsG3Threads(false);
    Ai::fakeAgent(ConcernClassifier::class, [reviewsG3Answer()]);

    expect(reviewsG3Evaluate(reviewsG3Files(), reviewsG3Review())['reasons'])->toContain('An earlier Yak finding is still open.');
});

it('never approves a pull request a person asked Yak for when it holds Yak commits', function () {
    config(['yak.git_user_email' => 'yak@noreply.github.com']);
    ThreadRepository::factory()->for(Thread::factory()->state(['created_by_user_id' => User::factory()->create()->id, 'source' => ThreadSource::Linear]))
        ->create(['repo' => 'acme/api', 'pull_request_number' => 42, 'pull_request_url' => REVIEWS_G3_PR, 'pull_request_opened_by_yak' => true]);
    $this->livePullRequest['user']['login'] = 'yak[bot]';
    $this->pullRequestCommits = [['author' => ['login' => null], 'commit' => ['author' => ['email' => 'yak@noreply.github.com'], 'committer' => ['email' => 'yak@noreply.github.com'], 'message' => 'Fix it']]];
    $this->repo->setApproval(5, 'enforce', null);
    reviewsG3Classifier();

    $decision = reviewsG3Evaluate(reviewsG3Files(), reviewsG3Review(), ['author' => 'yak[bot]']);

    expect($decision['event'])->toBe('COMMENT')
        ->and($decision['reasons'])->toBe(['Yak wrote commits on this pull request.']);
});

function reviewsG3Loose(string $severity = 'should_fix', ?string $status = null): PrReviewFinding
{
    $review = PrReview::factory()->create(['repo' => 'acme/api', 'pr_number' => 42, 'pr_url' => REVIEWS_G3_PR, 'review_scope' => 'full', 'commit_sha_reviewed' => 'one', 'dismissed_at' => now()]);

    return PrReviewFinding::factory()->create(['pr_review_id' => $review->id, 'pr_review_comment_id' => null, 'repo' => 'acme/api', 'pr_number' => 42, 'pr_url' => REVIEWS_G3_PR, 'severity' => $severity, 'file_path' => 'app/Thing.php', 'placement' => PrReviewFinding::PLACEMENT_BODY, 'resolution_status' => $status]);
}

it('holds a review of new commits while an earlier finding without a comment is open', function () {
    $finding = reviewsG3Loose();
    reviewsG3Classifier();
    $newCommits = ['review_scope' => 'incremental', 'incremental_base_sha' => 'one'];

    expect(reviewsG3Evaluate(reviewsG3Files(), reviewsG3Review(), $newCommits)['reasons'])->toContain('An earlier Yak finding is still open.')
        ->and(reviewsG3Evaluate(reviewsG3Files(), reviewsG3Review(priorFindings: [new ParsedPriorFinding(-$finding->id, 'fixed', '')]), $newCommits)['candidate'])->toBe('APPROVE')
        ->and(reviewsG3Evaluate(reviewsG3Files(), reviewsG3Review())['candidate'])->toBe('APPROVE');
});

it('keeps asking for changes while an earlier must-fix is open', function (bool $hasComment, ?string $status, string $candidate) {
    $id = -reviewsG3Loose($hasComment ? 'should_fix' : 'must_fix', $hasComment ? 'fixed' : $status)->id;
    if ($hasComment) {
        reviewsG3EarlierComment($status, severity: 'must_fix');
        $id = 900;
    }
    reviewsG3Classifier();
    $evaluate = fn (array $prior): string => reviewsG3Evaluate(reviewsG3Files(), reviewsG3Review(priorFindings: $prior), ['review_scope' => 'incremental', 'incremental_base_sha' => 'one'])['candidate'];

    expect($evaluate([]))->toBe($candidate)
        ->and($evaluate([new ParsedPriorFinding($id, 'fixed', '')]))->toBe('APPROVE');
})->with([
    'comment, not judged' => [true, null, 'REQUEST_CHANGES'],
    'comment, not solved' => [true, 'still_outstanding', 'REQUEST_CHANGES'],
    'comment, will not be fixed' => [true, 'wont_fix', 'COMMENT'],
    'no comment, not judged' => [false, null, 'REQUEST_CHANGES'],
    'no comment, will not be fixed' => [false, 'wont_fix', 'COMMENT'],
]);

it('keeps a must-fix without a comment that was left open or will not be fixed', function (string $scope, string $status, string $candidate) {
    reviewsG3Loose('must_fix', $status);
    PrReview::factory()->create(['pr_url' => REVIEWS_G3_PR, 'review_scope' => 'full', 'commit_sha_reviewed' => 'two']);
    reviewsG3Classifier();

    expect(reviewsG3Evaluate(reviewsG3Files(), reviewsG3Review(), ['review_scope' => $scope, 'incremental_base_sha' => $scope === 'full' ? null : 'two'])['candidate'])->toBe($candidate);
})->with(['full', 'incremental'], [['still_outstanding', 'REQUEST_CHANGES'], ['untouched', 'REQUEST_CHANGES'], ['wont_fix', 'COMMENT']]);

it('leaves a must-fix in a skipped path out of the request for changes', function () {
    $this->repo->setApproval(5, 'enforce', null);
    $this->repo->update(['pr_review_path_excludes' => ['generated/**']]);
    fakeYakFiles(['risk-profile.yml' => concernsYaml()]);

    expect(reviewsG3Evaluate(reviewsG3Files(), reviewsG3Review([new ReviewFinding('generated/a.php', 1, 'must_fix', 'Bug', 'Broken.')]))['candidate'])->toBe('COMMENT');

    reviewsG3Loose('must_fix')->update(['file_path' => 'generated/a.php']);
    expect(reviewsG3Evaluate(reviewsG3Files(), reviewsG3Review(), ['review_scope' => 'incremental', 'incremental_base_sha' => 'one'])['candidate'])->toBe('COMMENT');
});

it('cannot verify earlier findings without the address of the pull request', function () {
    Ai::fakeAgent(ConcernClassifier::class, [reviewsG3Answer()]);

    expect(reviewsG3Evaluate(reviewsG3Files(), reviewsG3Review(), ['pr_url' => ''])['reasons'])->toContain('Could not verify earlier findings.');
});
