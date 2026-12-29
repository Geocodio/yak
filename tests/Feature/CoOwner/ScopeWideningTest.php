<?php

use App\DataTransferObjects\ConcernCheckResult;
use App\Enums\ConcernCheckFailure;
use App\Enums\CoOwnerRequestStatus;
use App\Enums\GitHubVisibility;
use App\Jobs\PostScopeWideningCommentJob;
use App\Models\CoOwnerRequest;
use App\Models\Repository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\ConcernCheck;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

/**
 * A pull request with one changed file, and a comment endpoint. An override replaces the stub with the same pattern.
 *
 * @param  array<string, mixed>  $overrides
 */
function scopeGitHub(array $overrides = []): void
{
    Http::fake($overrides + gitHubTokenFake() + [
        'api.github.com/repos/o/r/pulls/7/files*' => Http::response([['filename' => 'app/Auth.php', 'status' => 'modified', 'patch' => '@@']]),
        'api.github.com/repos/o/r/issues/7/comments' => Http::response([], 201),
    ]);
}

/** Binds a ConcernCheck that gives `$result`, and returns the file lists it was asked about. */
function scopeClassifier(ConcernCheckResult $result): ArrayObject
{
    $calls = new ArrayObject;
    app()->instance(ConcernCheck::class, new class($result, $calls) extends ConcernCheck
    {
        public function __construct(private ConcernCheckResult $result, private ArrayObject $calls) {}

        public function check(array $concerns, array $files): ConcernCheckResult
        {
            $this->calls[] = $files;

            return $this->result;
        }
    });

    return $calls;
}

function scopeTouching(string ...$names): ConcernCheckResult
{
    return new ConcernCheckResult(array_map(fn (string $name): array => ['name' => $name, 'evidence' => 'x'], $names), 'behavior_change', false);
}

/** @return list<string> */
function scopeComments(): array
{
    return Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/issues/7/comments'))
        ->map(fn (array $pair): string => $pair[0]['body'])->values()->all();
}

beforeEach(function () {
    configureFakeGitHubApp();
    $this->repository = Repository::factory()->create(['github_full_name' => 'o/r', 'default_branch' => 'main']);
    $this->task = YakTask::factory()->create(['repo' => $this->repository->slug, 'branch_name' => 'yak/x']);
    $this->approver = User::factory()->create(['name' => 'Sam Example', 'github_login' => 'sam-renamed']);
    $this->request = CoOwnerRequest::factory()->create([
        'task_id' => $this->task->id,
        'repository_id' => $this->repository->id,
        'status' => CoOwnerRequestStatus::Approved,
        'decided_by_user_id' => $this->approver->id,
        'decided_by_login' => 'sam',
        'hold_reasons' => ['concern'],
        'matched_areas' => [['name' => 'Billing', 'risk' => 'critical', 'rationale' => '', 'paths' => ['app/Billing.php']]],
    ]);
    fakeYakFiles(['risk-profile.yml' => concernsYaml()]);
});

it('comments once for each concern that is neither approved nor already flagged', function () {
    $this->request->update(['notified_areas' => ['Public API responses']]);
    scopeClassifier(scopeTouching('Billing', 'Authentication', 'Authentication', 'Public API responses', 'Exports'));
    scopeGitHub();

    PostScopeWideningCommentJob::dispatchSync($this->task, 7);

    expect(scopeComments())->toBe([
        'The latest push touches **Authentication**, which was not part of what **Sam** @sam approved. Sam, can you take a look before this merges?',
        'The latest push touches **Exports**, which was not part of what **Sam** @sam approved. Sam, can you take a look before this merges?',
    ])->and($this->request->fresh()->notified_areas)->toBe(['Public API responses', 'Authentication', 'Exports']);
});

it('names the approver only as far as it safely can', function (string $name, string $login, GitHubVisibility $visibility, string $expected) {
    $this->approver->update(['name' => $name]);
    $this->request->update(['decided_by_login' => $login]);
    $this->repository->update(['github_visibility' => $visibility]);
    scopeClassifier(scopeTouching('Authentication'));
    scopeGitHub();

    PostScopeWideningCommentJob::dispatchSync($this->task, 7);

    expect(scopeComments())->toBe(["The latest push touches **Authentication**, which was not part of what {$expected} take a look before this merges?"]);
})->with([
    'no name falls back to the login' => ['', 'sam', GitHubVisibility::Private, '**sam** @sam approved. sam, can you'],
    'neither a name nor a valid login' => ['', 'bad login!', GitHubVisibility::Private, 'the co-owner approved. Can the co-owner'],
    'a name without a valid login is not mentioned' => ['Sam Example', 'bad login!', GitHubVisibility::Private, '**Sam** approved. Sam, can you'],
    'a public repository never shows the Yak name' => ['Sam Example', 'sam', GitHubVisibility::Public, '@sam approved. @sam, can you'],
    'a public repository without a valid login' => ['Sam Example', 'bad login!', GitHubVisibility::Public, 'the co-owner approved. Can the co-owner'],
]);

it('says nothing and logs why when it cannot tell what the push widened', function (array $holdReasons, array $matchedAreas, ConcernCheckResult $result, string $why) {
    $this->request->update(['hold_reasons' => $holdReasons, ...($matchedAreas === [] ? ['matched_areas' => []] : [])]);
    scopeClassifier($result);
    scopeGitHub();

    PostScopeWideningCommentJob::dispatchSync($this->task, 7);

    expect(scopeComments())->toBe([])
        ->and($this->request->fresh()->notified_areas)->toBe([])
        ->and($this->task->logs()->pluck('message')->all())->toContain("Scope-widening check skipped on PR #7: {$why}");
})->with([
    'the check failed' => [['concern'], ['Billing'], fn () => ConcernCheckResult::failed(ConcernCheckFailure::TooLarge, 'Diff is too large to classify.'), 'Diff is too large to classify..'],
    'the classifier was unsure' => [['concern'], ['Billing'], fn () => new ConcernCheckResult([['name' => 'Authentication', 'evidence' => 'x']], 'behavior_change', true), 'the classifier was unsure.'],
    'the hold was not about a concern' => [['floor'], ['Billing'], fn () => scopeTouching('Authentication'), 'the approval had no concern baseline.'],
    'the concern hold matched nothing' => [['concern'], [], fn () => scopeTouching('Authentication'), 'the approval had no concern baseline.'],
]);

it('does not read the pull request when there is nothing to compare against', function (bool $isApproved, array $configFiles) {
    if (! $isApproved) {
        $this->request->update(['status' => CoOwnerRequestStatus::Expired]);
    }
    fakeYakFiles($configFiles);
    scopeClassifier(scopeTouching('Authentication'));

    PostScopeWideningCommentJob::dispatchSync($this->task, 7);

    Http::assertNothingSent();
})->with([
    'no approved request' => [false, fn () => ['risk-profile.yml' => concernsYaml()]],
    'no concerns file' => [true, []],
]);

it('retries and posts nothing when the classifier errors', function () {
    scopeClassifier(ConcernCheckResult::failed(ConcernCheckFailure::ClassifierError, 'timeout'));
    scopeGitHub();

    expect(fn () => PostScopeWideningCommentJob::dispatchSync($this->task, 7))->toThrow(RuntimeException::class, 'The concern classifier failed: timeout');

    expect(scopeComments())->toBe([])
        ->and($this->request->fresh()->notified_areas)->toBe([]);
});

it('fills a missing patch from the compare diff before classifying', function () {
    $calls = scopeClassifier(scopeTouching('Billing'));
    scopeGitHub([
        'api.github.com/repos/o/r/pulls/7/files*' => Http::response([['filename' => 'app/Auth.php', 'status' => 'modified']]),
        'api.github.com/repos/o/r/pulls/7' => Http::response(['base' => ['sha' => 'base1'], 'head' => ['sha' => 'head1']]),
        'api.github.com/repos/o/r/compare/base1...head1' => Http::response("diff --git a/app/Auth.php b/app/Auth.php\n--- a/app/Auth.php\n+++ b/app/Auth.php\n@@ -1 +1 @@\n-a\n+b\n"),
    ]);

    PostScopeWideningCommentJob::dispatchSync($this->task, 7);

    expect($calls[0][0]['patch'])->toContain('@@ -1 +1 @@');
});

it('logs what GitHub refused and promises a retry only while one is left', function (int $attempt, string $retry) {
    scopeClassifier(scopeTouching('Authentication'));
    scopeGitHub(['api.github.com/repos/o/r/issues/7/comments' => Http::response(['message' => 'Resource not accessible by integration'], 403)]);
    $job = (new PostScopeWideningCommentJob($this->task, 7))->withFakeQueueInteractions();
    $job->job->attempts = $attempt;

    expect(fn () => app()->call([$job, 'handle']))->toThrow(RequestException::class);

    expect($this->task->logs()->where('level', 'warning')->pluck('message')->all())->toBe(["Could not post the scope-widening comment on PR #7: 403 Resource not accessible by integration. The PR is unchanged. Reviewers may not be notified of every new concern.{$retry}"])
        ->and($this->request->fresh()->notified_areas)->toBe([]);
})->with([
    'first attempt' => [1, ' Retrying in 5m (1 of 3).'],
    'last attempt' => [3, ''],
]);

it('keeps the notes already posted when a later one fails, so a retry posts only the rest', function () {
    scopeClassifier(scopeTouching('Authentication', 'Public API responses'));
    scopeGitHub(['api.github.com/repos/o/r/issues/7/comments' => Http::sequence()->push([], 201)->push(['message' => 'nope'], 403)->push([], 201)]);

    expect(fn () => PostScopeWideningCommentJob::dispatchSync($this->task, 7))->toThrow(RequestException::class);
    expect($this->request->fresh()->notified_areas)->toBe(['Authentication']);

    PostScopeWideningCommentJob::dispatchSync($this->task, 7);

    expect($this->request->fresh()->notified_areas)->toBe(['Authentication', 'Public API responses'])
        ->and(scopeComments())->toHaveCount(3)
        ->and(scopeComments()[2])->toContain('**Public API responses**');
});
