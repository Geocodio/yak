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

const POLICY_PR_URL = 'https://github.com/acme/api/pull/42';
const BILLING = 'Customer charges and Stripe writes';
const METERING = 'Usage metering and credit accounting';

function policyReview(array $findings = [], array $priorFindings = [], string $verdict = 'Approve'): ParsedReview
{
    return new ParsedReview('Summary.', $verdict, 'Verified.', $findings, $priorFindings);
}

function policyAnswer(string $kind = 'presentation_or_internal', array $touched = []): array
{
    return ['touched_concerns' => $touched, 'change_kind' => $kind, 'is_uncertain' => false];
}

function policyFiles(string ...$paths): array
{
    return array_map(fn (string $path): array => ['filename' => $path, 'status' => 'modified', 'patch' => '+x'], $paths ?: ['app/Thing.php']);
}

function policyEvaluate(array $files, ParsedReview $review, array $metadata = []): array
{
    return app(ReviewApprovalPolicy::class)->evaluate(
        test()->repo, $review,
        array_merge(['pr_number' => 42, 'head_sha' => 'head', 'base_ref' => 'main', 'review_scope' => 'full', 'author' => 'alice', 'pr_url' => POLICY_PR_URL], $metadata),
        $files,
    );
}

function fakePolicyClassifier(string $kind = 'presentation_or_internal', array $touched = []): void
{
    Cache::flush();
    Ai::fakeAgent(ConcernClassifier::class, [policyAnswer($kind, $touched), policyAnswer($kind, $touched)]);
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
    $decision = policyEvaluate(policyFiles(), policyReview());
    expect($decision['mode'])->toBe('off')->and($decision['event'])->toBe('COMMENT')->and($decision['reasons'])->toBe([]);

    $this->repo->setApproval(5, 'enforce', null);
    $this->repo->update(['is_active' => false]);
    expect(policyEvaluate(policyFiles(), policyReview())['mode'])->toBe('off');
});

it('holds a pull request Yak opened with no person behind the work', function (array $thread) {
    ThreadRepository::factory()->for(Thread::factory()->state($thread))->create(['repo' => 'acme/api', 'pull_request_number' => 42, 'pull_request_url' => POLICY_PR_URL, 'pull_request_opened_by_yak' => true]);

    $decision = policyEvaluate(policyFiles(), policyReview());
    expect($decision['reasons'])->toBe(['Yak opened this pull request on its own.']);
})->with([
    'no creator' => [[]],
    'automation' => [fn () => ['created_by_user_id' => User::factory()->create()->id, 'source' => ThreadSource::Automation]],
]);

it('holds a pull request an automation thread also opened, next to a person\'s thread', function () {
    foreach ([ThreadSource::Linear, ThreadSource::Automation] as $source) {
        ThreadRepository::factory()->for(Thread::factory()->state(['created_by_user_id' => User::factory()->create()->id, 'source' => $source]))
            ->create(['repo' => 'acme/api', 'pull_request_number' => 42, 'pull_request_url' => POLICY_PR_URL, 'pull_request_opened_by_yak' => true]);
    }

    expect(policyEvaluate(policyFiles(), policyReview())['reasons'])->toBe(['Yak opened this pull request on its own.']);
});

it('treats a pull request a person asked Yak for like their own', function (string $author) {
    ThreadRepository::factory()->for(Thread::factory()->state(['created_by_user_id' => User::factory()->create()->id, 'source' => ThreadSource::Linear]))
        ->create(['repo' => 'acme/api', 'pull_request_number' => 42, 'pull_request_url' => POLICY_PR_URL, 'pull_request_opened_by_yak' => true]);
    $this->livePullRequest['user']['login'] = $author;
    $this->repo->setApproval(5, 'enforce', null);
    fakePolicyClassifier();

    expect(policyEvaluate(policyFiles(), policyReview(), ['author' => $author]))->toMatchArray(['event' => 'APPROVE', 'reasons' => []]);
    expect(policyEvaluate(policyFiles(), policyReview([new ReviewFinding('app/Thing.php', 3, 'must_fix', 'Bug', 'Broken.')]), ['author' => $author])['event'])->toBe('REQUEST_CHANGES');
})->with(['opened as the person' => 'alice', 'opened as the bot' => 'yak[bot]']);

it('holds a Yak-opened pull request', function () {
    $decision = policyEvaluate(policyFiles(), policyReview(), ['author' => 'Yak[bot]']);
    expect($decision['reasons'])->toBe(['Yak opened this pull request on its own.']);
});

it('holds a pull request with a commit Yak wrote or co-authored', function (array $commit) {
    config(['yak.git_user_email' => 'yak@noreply.github.com']);
    $this->livePullRequest['commits'] = 2;
    $this->pullRequestCommits[] = array_replace_recursive(['author' => ['login' => 'alice'], 'commit' => ['author' => ['email' => 'alice@example.com'], 'committer' => ['email' => 'alice@example.com'], 'message' => 'Fix it']], $commit);
    fakePolicyClassifier();

    expect(policyEvaluate(policyFiles(), policyReview())['reasons'])->toBe(['Yak wrote commits on this pull request.']);
})->with([
    'bot account' => [['author' => ['login' => 'Yak[bot]']]],
    'author email' => [['commit' => ['author' => ['email' => 'Yak@noreply.github.com']]]],
    'committer email' => [['commit' => ['committer' => ['email' => 'yak@noreply.github.com']]]],
    'co-author trailer' => [['commit' => ['message' => "Fix it\n\nCo-authored-by: Yak <yak@noreply.github.com>"]]],
]);

function personAskedYakCommit(string $committedAt): array
{
    return ['author' => ['login' => null], 'commit' => ['author' => ['email' => 'yak@noreply.github.com'], 'committer' => ['email' => 'yak@noreply.github.com', 'date' => $committedAt], 'message' => 'Fix it']];
}

it('holds Yak commits on a pull request a person opened, even ones a person asked for', function (callable $setUp, string $committedAt) {
    config(['yak.git_user_email' => 'yak@noreply.github.com']);
    $this->livePullRequest['commits'] = 2;
    $this->pullRequestCommits[] = personAskedYakCommit($committedAt);
    $setUp($this);
    fakePolicyClassifier();

    expect(policyEvaluate(policyFiles(), policyReview())['reasons'])->toBe(['Yak wrote commits on this pull request.']);
})->with([
    'a follow-up with no requester of its own' => [function () {
        $root = YakTask::factory()->create(['pr_url' => POLICY_PR_URL, 'targets_external_pr' => true, 'author_user_id' => User::factory()->create()->id, 'created_at' => now()->subHour()]);
        YakTask::factory()->create(['pr_url' => POLICY_PR_URL, 'targets_external_pr' => true, 'parent_task_id' => $root->id, 'created_at' => now()->subHour()]);
    }, now()->subMinutes(5)->toIso8601String()],
    'no recorded task' => [fn () => null, now()->subMinutes(5)->toIso8601String()],
    'only an answer-only task' => [fn () => YakTask::factory()->create(['pr_url' => POLICY_PR_URL, 'targets_external_pr' => true, 'answer_only' => true, 'author_user_id' => User::factory()->create()->id, 'created_at' => now()->subHour()]), now()->subMinutes(5)->toIso8601String()],
    'a commit from before the task, as on a stacked branch' => [fn () => YakTask::factory()->create(['pr_url' => POLICY_PR_URL, 'targets_external_pr' => true, 'author_user_id' => User::factory()->create()->id, 'created_at' => now()->subMinutes(10)]), now()->subDay()->toIso8601String()],
    'a commit after a task that ended without a finish time' => [fn () => DB::table('tasks')->where('id', YakTask::factory()->failed()->create(['pr_url' => POLICY_PR_URL, 'targets_external_pr' => true, 'author_user_id' => User::factory()->create()->id, 'created_at' => now()->subHour()])->id)->update(['completed_at' => null, 'updated_at' => now()->subMinutes(50)]), now()->subMinutes(5)->toIso8601String()],
    'a follow-up that only copies its head\'s starter' => [function () {
        $starter = User::factory()->create()->id;
        $root = YakTask::factory()->create(['pr_url' => POLICY_PR_URL, 'started_by_user_id' => $starter, 'created_at' => now()->subHour()]);
        YakTask::factory()->create(['pr_url' => POLICY_PR_URL, 'parent_task_id' => $root->id, 'started_by_user_id' => $starter, 'created_at' => now()->subHour()]);
    }, now()->subMinutes(5)->toIso8601String()],
    'one of two Yak commits outside every run' => [function ($test) {
        YakTask::factory()->create(['pr_url' => POLICY_PR_URL, 'targets_external_pr' => true, 'author_user_id' => User::factory()->create()->id, 'created_at' => now()->subMinutes(10), 'completed_at' => now()->subMinutes(2)]);
        $test->livePullRequest['commits'] = 3;
        $test->pullRequestCommits[] = personAskedYakCommit(now()->subMinutes(5)->toIso8601String());
    }, now()->subDay()->toIso8601String()],
    'a commit with no date' => [fn () => YakTask::factory()->create(['pr_url' => POLICY_PR_URL, 'targets_external_pr' => true, 'author_user_id' => User::factory()->create()->id, 'created_at' => now()->subMinutes(10)]), ''],
]);

it('approves a pull request a person opened when Yak only pushed review fixes to it', function (array $shas, array $round, string $author, array $reasons) {
    config(['yak.git_user_email' => 'yak@noreply.github.com']);
    $this->livePullRequest['commits'] = 1 + count($shas);
    $this->livePullRequest['user']['login'] = $author;
    array_push($this->pullRequestCommits, ...array_map(fn (string $sha): array => ['sha' => $sha, ...personAskedYakCommit(now()->toIso8601String())], $shas));
    ReviewAddressRound::factory()->create(['repo' => 'acme/api', 'pr_number' => 42, 'pr_url' => POLICY_PR_URL, ...$round]);
    fakePolicyClassifier();

    expect(policyEvaluate(policyFiles(), policyReview(), ['author' => $author])['reasons'])->toBe($reasons);
})->with([
    'only review fixes' => [['f1', 'f2'], ['pushed_shas' => ['f1', 'f2']], 'alice', []],
    'one other commit by Yak' => [['f1', 'x1'], ['pushed_shas' => ['f1']], 'alice', ['Yak wrote commits on this pull request.']],
    'only the sha the agent gave' => [['f1'], ['sha' => 'f1', 'pushed_shas' => null], 'alice', ['Yak wrote commits on this pull request.']],
    'fixes of another pull request' => [['f1'], ['pr_number' => 43, 'pushed_shas' => ['f1']], 'alice', ['Yak wrote commits on this pull request.']],
    'a pull request Yak opened' => [['f1'], ['pushed_shas' => ['f1']], 'yak[bot]', ['Yak opened this pull request on its own.']],
]);

it('holds when not every pull request commit could be read', function (callable $change) {
    $change($this);
    fakePolicyClassifier();

    expect(policyEvaluate(policyFiles(), policyReview())['reasons'])->toBe(['Could not verify the pull request commits.']);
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
    expect(policyEvaluate(policyFiles(), policyReview())['reasons'])
        ->toBe(['No concerns file (.yak/risk-profile.yml) on the default branch.']);
});

it('holds without required status checks', function () {
    $this->github->shouldReceive('hasRequiredStatusChecks')->andReturn(false);
    $decision = policyEvaluate(policyFiles(), policyReview());
    expect($decision['reasons'])->toBe(['Branch protection on main has no required status checks.'])
        ->and($decision['observed']['required_checks_present'])->toBeFalse();
});

it('holds with a distinct reason when branch protection cannot be read', function () {
    $this->github->shouldReceive('hasRequiredStatusChecks')->andThrow(new RuntimeException('403'));
    $decision = policyEvaluate(policyFiles(), policyReview());
    expect($decision['reasons'])->toBe(['Could not read branch protection on main.'])
        ->and($decision['observed']['required_checks_present'])->toBeNull();
});

it('never asks about stale approval dismissal', function () {
    fakePolicyClassifier();
    $decision = policyEvaluate(policyFiles(), policyReview());
    expect(implode(' ', $decision['reasons']))->not->toContain('stale')
        ->and($decision['observed'])->not->toHaveKey('dismisses_stale_reviews');
});

it('holds Yak config, CI and migrations, including removed and renamed ones', function (array $file) {
    Ai::fakeAgent(ConcernClassifier::class, [policyAnswer()]);
    $reasons = policyEvaluate([$file + ['patch' => '+x']], policyReview())['reasons'];
    expect($reasons)->not->toBe([])->and($reasons[0])->toStartWith('Always needs a human: ');
    ConcernClassifier::assertNeverPrompted();
})->with([
    'yak config' => [['filename' => '.yak/risk-profile.yml', 'status' => 'modified']],
    'migration' => [['filename' => 'database/migrations/2026_01_01_000000_x.php', 'status' => 'added']],
    'workflow' => [['filename' => '.github/workflows/ci.yml', 'status' => 'modified']],
    'removed' => [['filename' => '.github/workflows/old.yml', 'status' => 'removed']],
    'renamed away' => [['filename' => 'app/Other.php', 'previous_filename' => 'config/auth.php', 'status' => 'renamed']],
]);

it('lets business and dependency paths through the floor', function (string $path) {
    fakePolicyClassifier();
    expect(policyEvaluate(policyFiles($path), policyReview())['reasons'])->toBe([]);
})->with(['config/billing.php', 'composer.json', 'routes/web.php', 'app/Support/InvoicePolicy.php']);

it('holds a floor path and never calls the classifier', function () {
    Ai::fakeAgent(ConcernClassifier::class, [policyAnswer()]);
    $decision = policyEvaluate(policyFiles('.env'), policyReview());
    expect($decision['reasons'])->toBe(['Always needs a human: .env'])->and($decision['classification'])->toBeNull();
    ConcernClassifier::assertNeverPrompted();
});

it('holds a file the review path excludes skip, and never calls the classifier', function () {
    Ai::fakeAgent(ConcernClassifier::class, [policyAnswer()]);
    $this->livePullRequest['changed_files'] = 2;
    $decision = policyEvaluate(policyFiles('app/Thing.php', 'public/build/app.js'), policyReview());
    expect($decision['reasons'])->toBe(['Not checked by Yak: public/build/app.js'])->and($decision['classification'])->toBeNull();
    ConcernClassifier::assertNeverPrompted();
});

it('holds a file the repository review path excludes skip', function () {
    $this->repo->update(['pr_review_path_excludes' => ['generated/**']]);
    Ai::fakeAgent(ConcernClassifier::class, [policyAnswer()]);
    expect(policyEvaluate(policyFiles('generated/schema.php'), policyReview())['reasons'])->toBe(['Not checked by Yak: generated/schema.php']);
});

it('holds an unclean review', function (ParsedReview $review, array $metadata, string $reason) {
    Ai::fakeAgent(ConcernClassifier::class, [policyAnswer()]);
    expect(policyEvaluate(policyFiles(), $review, $metadata)['reasons'])->toContain($reason);
    ConcernClassifier::assertNeverPrompted();
})->with([
    'findings' => [fn () => policyReview([new ReviewFinding('app/Thing.php', 1, 'should_fix', 'Tests', 'Missing.')]), [], 'The check has findings.'],
    'verdict' => [fn () => policyReview(verdict: 'Request changes'), [], 'The verdict of the check is not a clean approval.'],
    'scope' => [fn () => policyReview(), ['review_scope' => 'incremental'], 'Yak has not read the whole pull request yet; ask it to check again.'],
    'outstanding' => [fn () => policyReview(priorFindings: [new ParsedPriorFinding(1, 'still_outstanding', '')]), [], 'An earlier finding is still open.'],
    'untouched' => [fn () => policyReview(priorFindings: [new ParsedPriorFinding(1, 'untouched', '')]), [], 'An earlier finding is still open.'],
]);

it('approves a review of new commits when the reviews before it read the rest', function (array $first, array $second, bool $isWhole) {
    fakePolicyClassifier();
    PrReview::factory()->create(['pr_url' => POLICY_PR_URL, 'commit_sha_reviewed' => 'one', 'review_scope' => 'full', ...$first]);
    PrReview::factory()->create(['pr_url' => POLICY_PR_URL, 'commit_sha_reviewed' => 'two', 'review_scope' => 'incremental', 'incremental_base_sha' => 'one', ...$second]);

    $decision = policyEvaluate(policyFiles(), policyReview(), ['review_scope' => 'incremental', 'incremental_base_sha' => 'two']);

    expect($decision['candidate'])->toBe($isWhole ? 'APPROVE' : 'COMMENT');
})->with([
    'every commit read' => [['dismissed_at' => '2026-01-01'], ['deep_review' => ['status' => 'done']], true],
    'a gap between two reviews' => [[], ['incremental_base_sha' => 'zero'], false],
    'a deep review that failed' => [['deep_review' => ['status' => 'failed']], [], false],
    'a deep review that a newer round cancelled' => [[], ['deep_review' => ['status' => 'cancelled']], false],
]);

it('approves a second round whose prior findings are fixed or withdrawn', function () {
    fakePolicyClassifier();
    $review = policyReview(priorFindings: [new ParsedPriorFinding(1, 'fixed', ''), new ParsedPriorFinding(2, 'withdrawn', '')]);
    expect(policyEvaluate(policyFiles(), $review)['candidate'])->toBe('APPROVE');
});

it('holds when the concern check is uncertain or failed', function () {
    Ai::fakeAgent(ConcernClassifier::class, [['touched_concerns' => [], 'change_kind' => 'no_runtime_change', 'is_uncertain' => true], policyAnswer()]);
    expect(policyEvaluate(policyFiles(), policyReview())['reasons'])->toBe(['Concern check is uncertain.']);

    $files = [['filename' => 'a.php', 'status' => 'modified']];
    expect(policyEvaluate($files, policyReview())['reasons'])->toBe(['Diff for a.php is not available.']);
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

    fakePolicyClassifier('no_runtime_change');
    expect(policyEvaluate($files, policyReview())['candidate'])->toBe('APPROVE');
    ConcernClassifier::assertPrompted(fn ($prompt) => $prompt->contains("@@ -1 +1 @@\n-{\"a\": 1}\n+{\"a\": 2}"));

    $files[1] = ['filename' => 'logo.png', 'status' => 'modified'];
    expect(policyEvaluate($files, policyReview())['reasons'])->toBe(['Diff for logo.png is not available.']);
});

it('approves a clean behavior change at level 5, only as a comment in shadow', function () {
    fakePolicyClassifier('behavior_change');
    $decision = policyEvaluate(policyFiles(), policyReview());
    expect($decision['candidate'])->toBe('APPROVE')->and($decision['event'])->toBe('COMMENT')
        ->and($decision['classification']['change_kind'])->toBe('behavior_change')
        ->and($decision['level'])->toBe(5)->and($decision['concerns_version'])->not->toBeNull();

    $this->repo->setApproval(5, 'enforce', null);
    fakePolicyClassifier('behavior_change');
    expect(policyEvaluate(policyFiles(), policyReview())['event'])->toBe('APPROVE');
});

it('allows behavior changes at level 4 only with a test file', function () {
    $this->repo->setApproval(4, 'enforce', null);
    fakePolicyClassifier('behavior_change');
    $decision = policyEvaluate(policyFiles(), policyReview());
    expect($decision['event'])->toBe('COMMENT')->and($decision['reasons'])->toBe(['DEFCON 4 does not cover behavior_change changes.']);

    fakePolicyClassifier('behavior_change');
    $this->livePullRequest['changed_files'] = 2;
    $decision = policyEvaluate(policyFiles('app/Thing.php', 'tests/Feature/XTest.php'), policyReview());
    expect($decision['event'])->toBe('APPROVE')->and($decision['observed']['has_test_change'])->toBeTrue();
});

it('does not count a removed test file as a test change', function () {
    $this->repo->setApproval(4, 'enforce', null);
    fakePolicyClassifier('behavior_change');
    $files = [...policyFiles(), ['filename' => 'tests/Feature/XTest.php', 'status' => 'removed', 'patch' => '-x']];
    expect(policyEvaluate($files, policyReview())['event'])->toBe('COMMENT');
});

it('fits the change kind to levels 2 and 3', function () {
    $this->repo->setApproval(3, 'enforce', null);
    fakePolicyClassifier('presentation_or_internal');
    expect(policyEvaluate(policyFiles(), policyReview())['event'])->toBe('APPROVE');
    fakePolicyClassifier('behavior_change');
    expect(policyEvaluate(policyFiles(), policyReview())['reasons'])->toBe(['DEFCON 3 does not cover behavior_change changes.']);

    $this->repo->setApproval(2, 'enforce', null);
    fakePolicyClassifier('presentation_or_internal');
    expect(policyEvaluate(policyFiles(), policyReview())['reasons'])->toBe(['DEFCON 2 does not cover presentation_or_internal changes.']);
    fakePolicyClassifier('no_runtime_change');
    expect(policyEvaluate(policyFiles(), policyReview())['event'])->toBe('APPROVE');
});

it('holds a touched always_human concern, and a when_tested one without a test change', function () {
    $this->repo->setApproval(5, 'enforce', null);
    fakePolicyClassifier('behavior_change', [['name' => BILLING, 'evidence' => 'charges']]);
    expect(policyEvaluate(policyFiles('tests/Feature/XTest.php'), policyReview())['reasons'])->toBe(['Always needs a human: ' . BILLING]);

    fakePolicyClassifier('behavior_change', [['name' => METERING, 'evidence' => 'meter']]);
    expect(policyEvaluate(policyFiles(), policyReview())['reasons'])->toBe(['Touches ' . METERING . ' without a test change.']);

    fakePolicyClassifier('behavior_change', [['name' => METERING, 'evidence' => 'meter']]);
    $this->livePullRequest['changed_files'] = 2;
    expect(policyEvaluate(policyFiles('app/Thing.php', 'tests/Feature/XTest.php'), policyReview())['event'])->toBe('APPROVE');
});

it('requests changes for a visible must_fix finding in enforce only', function () {
    $review = policyReview([new ReviewFinding('app/Thing.php', 1, 'must_fix', 'Correctness', 'Broken.')]);
    $this->repo->setApproval(5, 'enforce', null);
    expect(policyEvaluate(policyFiles(), $review)['event'])->toBe('REQUEST_CHANGES');
    expect(policyEvaluate(policyFiles(), $review, ['author' => 'yak[bot]'])['event'])->toBe('COMMENT');

    $this->repo->setApproval(5, 'shadow', null);
    $decision = policyEvaluate(policyFiles(), $review);
    expect($decision['candidate'])->toBe('REQUEST_CHANGES')->and($decision['event'])->toBe('COMMENT');
});

it('holds when the pull request author is unknown', function (bool $keyPresent) {
    Ai::fakeAgent(ConcernClassifier::class, [policyAnswer()]);
    $metadata = ['pr_number' => 42, 'head_sha' => 'head', 'base_ref' => 'main', 'review_scope' => 'full'];
    if ($keyPresent) {
        $metadata['author'] = '';
    }
    $decision = app(ReviewApprovalPolicy::class)->evaluate($this->repo, policyReview(), $metadata, policyFiles());
    expect($decision['candidate'])->not->toBe('APPROVE')->and($decision['reasons'])->toBe(['Pull request author is unknown.']);
    ConcernClassifier::assertNeverPrompted();
})->with([true, false]);

it('holds when the live pull request no longer matches the review', function (callable $change, string $reason) {
    Ai::fakeAgent(ConcernClassifier::class, [policyAnswer()]);
    $change($this);
    $decision = policyEvaluate(policyFiles(), policyReview());
    expect($decision['candidate'])->not->toBe('APPROVE')->and($decision['reasons'])->toBe([$reason]);
    ConcernClassifier::assertNeverPrompted();
})->with([
    'moved head' => [fn ($t) => $t->livePullRequest['head']['sha'] = 'new', 'Pull request changed since the check; Yak will check again.'],
    'moved base ref' => [fn ($t) => $t->livePullRequest['base']['ref'] = 'dev', 'Pull request changed since the check; Yak will check again.'],
    'closed' => [fn ($t) => $t->livePullRequest['state'] = 'closed', 'Pull request is not open.'],
    'draft' => [fn ($t) => $t->livePullRequest['draft'] = true, 'Pull request is a draft.'],
    'auto merge' => [fn ($t) => $t->livePullRequest['auto_merge'] = ['enabled_by' => []], 'Pull request has auto-merge on.'],
    'fork' => [fn ($t) => $t->livePullRequest['head']['repo']['full_name'] = 'x/api', 'Pull request comes from a fork.'],
    'file count' => [fn ($t) => $t->livePullRequest['changed_files'] = 2, 'Changed file list is incomplete.'],
    'not found' => [fn ($t) => $t->github->shouldReceive('getPullRequestOrFail')->andReturn(null), 'Could not verify the pull request on GitHub.'],
    'throws' => [fn ($t) => $t->github->shouldReceive('getPullRequestOrFail')->andThrow(new RuntimeException('500')), 'Could not verify the pull request on GitHub.'],
    'live author is the bot' => [fn ($t) => $t->livePullRequest['user']['login'] = 'yak[bot]', 'Yak opened this pull request on its own.'],
    'live author empty' => [fn ($t) => $t->livePullRequest['user'] = [], 'Pull request author is unknown.'],
]);

function earlierComment(?string $status, int $commentId = 900, string $severity = 'should_fix'): void
{
    $review = PrReview::factory()->create(['repo' => 'acme/api', 'pr_number' => 42, 'pr_url' => POLICY_PR_URL]);
    PrReviewComment::factory()->create(['pr_review_id' => $review->id, 'github_comment_id' => $commentId, 'resolution_status' => $status, 'severity' => $severity]);
}

function fakeThreads(bool $isResolved, int $commentId = 900): void
{
    test()->github->shouldReceive('listReviewThreads')->andReturn([['is_resolved' => $isResolved, 'comment_database_ids' => [$commentId]]]);
}

it('holds while an earlier finding the reviewer omitted is still open', function (?string $status) {
    earlierComment($status);
    fakeThreads(false);
    Ai::fakeAgent(ConcernClassifier::class, [policyAnswer()]);

    expect(policyEvaluate(policyFiles(), policyReview())['reasons'])->toContain('An earlier Yak finding is still open.');
    ConcernClassifier::assertNeverPrompted();
})->with([null, 'untouched', 'still_outstanding']);

it('holds an unresolved-by-Yak finding even when its GitHub thread is resolved', function (?string $status) {
    earlierComment($status);
    $this->github->shouldReceive('listReviewThreads')->andReturn([['is_resolved' => true, 'comment_database_ids' => [900]]]);
    Ai::fakeAgent(ConcernClassifier::class, [policyAnswer()]);

    expect(policyEvaluate(policyFiles(), policyReview())['reasons'])->toContain('An earlier Yak finding is still open.');
    ConcernClassifier::assertNeverPrompted();
})->with([null, 'untouched', 'still_outstanding']);

it('holds an earlier finding the reviewer reports as still outstanding', function () {
    earlierComment('fixed', 900);
    earlierComment(null, 901);
    $review = policyReview(priorFindings: [new ParsedPriorFinding(901, 'still_outstanding', '')]);

    expect(policyEvaluate(policyFiles(), $review)['reasons'])->toContain('An earlier finding is still open.');
});

it('approves when Yak recorded every earlier finding as closed or reports it closed now, resolved threads or not', function () {
    earlierComment('fixed', 900);
    earlierComment('withdrawn', 901);
    earlierComment('still_outstanding', 902);
    earlierComment(null, 903);
    fakePolicyClassifier();
    $review = policyReview(priorFindings: [new ParsedPriorFinding(902, 'fixed', ''), new ParsedPriorFinding(903, 'withdrawn', '')]);

    expect(policyEvaluate(policyFiles(), $review)['candidate'])->toBe('APPROVE');
});

it('counts a won\'t-fix should-fix or nit finding as closed', function (string $severity) {
    earlierComment('wont_fix', severity: $severity);
    fakePolicyClassifier();

    expect(policyEvaluate(policyFiles(), policyReview())['candidate'])->toBe('APPROVE');
})->with(['should_fix', 'consider']);

it('holds a won\'t-fix must-fix finding for a person to approve', function () {
    earlierComment('wont_fix', severity: 'must_fix');
    fakeThreads(false);
    Ai::fakeAgent(ConcernClassifier::class, [policyAnswer()]);

    expect(policyEvaluate(policyFiles(), policyReview())['reasons'])->toContain('An earlier Yak finding is still open.');
});

it('never approves a pull request a person asked Yak for when it holds Yak commits', function () {
    config(['yak.git_user_email' => 'yak@noreply.github.com']);
    ThreadRepository::factory()->for(Thread::factory()->state(['created_by_user_id' => User::factory()->create()->id, 'source' => ThreadSource::Linear]))
        ->create(['repo' => 'acme/api', 'pull_request_number' => 42, 'pull_request_url' => POLICY_PR_URL, 'pull_request_opened_by_yak' => true]);
    $this->livePullRequest['user']['login'] = 'yak[bot]';
    $this->pullRequestCommits = [['author' => ['login' => null], 'commit' => ['author' => ['email' => 'yak@noreply.github.com'], 'committer' => ['email' => 'yak@noreply.github.com'], 'message' => 'Fix it']]];
    $this->repo->setApproval(5, 'enforce', null);
    fakePolicyClassifier();

    $decision = policyEvaluate(policyFiles(), policyReview(), ['author' => 'yak[bot]']);

    expect($decision['event'])->toBe('COMMENT')
        ->and($decision['reasons'])->toBe(['Yak wrote commits on this pull request.']);
});

function findingWithoutThread(string $severity = 'should_fix', ?string $status = null): PrReviewFinding
{
    $review = PrReview::factory()->create(['repo' => 'acme/api', 'pr_number' => 42, 'pr_url' => POLICY_PR_URL, 'review_scope' => 'full', 'commit_sha_reviewed' => 'one', 'dismissed_at' => now()]);

    return PrReviewFinding::factory()->create(['pr_review_id' => $review->id, 'pr_review_comment_id' => null, 'repo' => 'acme/api', 'pr_number' => 42, 'pr_url' => POLICY_PR_URL, 'severity' => $severity, 'file_path' => 'app/Thing.php', 'placement' => PrReviewFinding::PLACEMENT_BODY, 'resolution_status' => $status]);
}

it('holds a review of new commits while an earlier finding without a comment is open', function () {
    $finding = findingWithoutThread();
    fakePolicyClassifier();
    $newCommits = ['review_scope' => 'incremental', 'incremental_base_sha' => 'one'];

    expect(policyEvaluate(policyFiles(), policyReview(), $newCommits)['reasons'])->toContain('An earlier Yak finding is still open.')
        ->and(policyEvaluate(policyFiles(), policyReview(priorFindings: [new ParsedPriorFinding(-$finding->id, 'fixed', '')]), $newCommits)['candidate'])->toBe('APPROVE')
        ->and(policyEvaluate(policyFiles(), policyReview())['candidate'])->toBe('APPROVE');
});

it('keeps asking for changes while an earlier must-fix is open', function (bool $hasComment, ?string $status, string $candidate) {
    $id = -findingWithoutThread($hasComment ? 'should_fix' : 'must_fix', $hasComment ? 'fixed' : $status)->id;
    if ($hasComment) {
        earlierComment($status, severity: 'must_fix');
        $id = 900;
    }
    fakePolicyClassifier();
    $evaluate = fn (array $prior): string => policyEvaluate(policyFiles(), policyReview(priorFindings: $prior), ['review_scope' => 'incremental', 'incremental_base_sha' => 'one'])['candidate'];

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
    findingWithoutThread('must_fix', $status);
    PrReview::factory()->create(['pr_url' => POLICY_PR_URL, 'review_scope' => 'full', 'commit_sha_reviewed' => 'two']);
    fakePolicyClassifier();

    expect(policyEvaluate(policyFiles(), policyReview(), ['review_scope' => $scope, 'incremental_base_sha' => $scope === 'full' ? null : 'two'])['candidate'])->toBe($candidate);
})->with(['full', 'incremental'], [['still_outstanding', 'REQUEST_CHANGES'], ['untouched', 'REQUEST_CHANGES'], ['wont_fix', 'COMMENT']]);
