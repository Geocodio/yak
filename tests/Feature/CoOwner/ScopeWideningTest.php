<?php

use App\DataTransferObjects\ConcernCheckResult;
use App\Enums\ConcernCheckFailure;
use App\Enums\CoOwnerRequestStatus;
use App\Jobs\CreatePullRequestJob;
use App\Jobs\PostScopeWideningCommentJob;
use App\Models\CoOwnerRequest;
use App\Models\Repository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\ConcernCheck;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;

function prFiles(string ...$names): array
{
    return ['api.github.com/repos/o/r/pulls/7/files*' => Http::response(array_map(fn (string $name): array => ['filename' => $name, 'status' => 'modified', 'patch' => '@@'], $names))];
}

function commentBodies(): array
{
    return Http::recorded(fn ($request) => str_ends_with($request->url(), '/issues/7/comments'))
        ->map(fn ($pair) => $pair[0]['body'])->values()->all();
}

/** Binds a ConcernCheck that answers with `$result`; `$calls` counts its calls. */
function fakeScopeConcernCheck(ConcernCheckResult $result, ?ArrayObject $calls = null): void
{
    app()->instance(ConcernCheck::class, new class($result, $calls ?? new ArrayObject) extends ConcernCheck
    {
        public function __construct(private ConcernCheckResult $result, private ArrayObject $calls) {}

        public function check(array $concerns, array $files): ConcernCheckResult
        {
            $this->calls[] = $files;

            return $this->result;
        }
    });
}

/** Fakes a PR with changed files and a comment endpoint that answers `$commentStatus`. */
function fakeScopeGitHub(int $commentStatus = 201, array $commentBody = [], string ...$files): void
{
    Http::fake(gitHubTokenFake() + prFiles(...($files ?: ['app/Billing.php', 'app/Auth.php'])) + ['*' => Http::response($commentBody, $commentStatus)]);
}

function touching(string ...$names): ConcernCheckResult
{
    return new ConcernCheckResult(array_map(fn (string $name): array => ['name' => $name, 'evidence' => 'x'], $names), 'behavior_change', false);
}

beforeEach(function () {
    configureFakeGitHubApp();
    $this->repository = Repository::factory()->create(['github_full_name' => 'o/r', 'default_branch' => 'main']);
    $this->task = YakTask::factory()->create(['repo' => $this->repository->slug, 'branch_name' => 'yak/x']);
    $this->approver = User::factory()->create(['name' => 'Sam Example', 'github_login' => 'sam']);
    $this->request = CoOwnerRequest::factory()->create([
        'task_id' => $this->task->id,
        'root_task_id' => $this->task->id,
        'repository_id' => $this->repository->id,
        'status' => CoOwnerRequestStatus::Approved,
        'decided_by_user_id' => $this->approver->id,
        'decided_by_login' => 'sam',
        'hold_reasons' => ['concern'],
        'matched_areas' => [['name' => 'Billing', 'risk' => 'critical', 'rationale' => '', 'paths' => ['app/Billing.php']]],
    ]);
    fakeYakFiles(['config.yml' => "version: 1\nco_owner_gate:\n  mode: enforce\n", 'risk-profile.yml' => concernsYaml()]);
});

it('comments once for each concern the approval did not cover', function () {
    fakeScopeConcernCheck(touching('Billing', 'Authentication'));
    fakeScopeGitHub();

    PostScopeWideningCommentJob::dispatchSync($this->task, 7);

    expect(commentBodies())->toBe(['The latest push touches **Authentication**, which was not part of what **Sam** @sam approved. Sam, can you take a look before this merges?'])
        ->and($this->request->fresh()->notified_areas)->toBe(['Authentication']);
});

it('posts one comment per new concern', function () {
    fakeScopeConcernCheck(touching('Billing', 'Authentication', 'Public API responses'));
    fakeScopeGitHub();

    PostScopeWideningCommentJob::dispatchSync($this->task, 7);

    expect(commentBodies())->toHaveCount(2)
        ->and($this->request->fresh()->notified_areas)->toBe(['Authentication', 'Public API responses']);
});

it('does not comment for a concern already notified', function () {
    $this->request->update(['notified_areas' => ['Authentication']]);
    fakeScopeConcernCheck(touching('Billing', 'Authentication'));
    fakeScopeGitHub();

    PostScopeWideningCommentJob::dispatchSync($this->task, 7);

    expect(commentBodies())->toBe([]);
});

it('says nothing and logs when the check fails or is unsure', function (ConcernCheckResult $result) {
    fakeScopeConcernCheck($result);
    fakeScopeGitHub();

    PostScopeWideningCommentJob::dispatchSync($this->task, 7);

    expect(commentBodies())->toBe([])
        ->and($this->request->fresh()->notified_areas)->toBe([])
        ->and($this->task->logs()->where('message', 'like', 'Scope-widening check skipped%')->exists())->toBeTrue();
})->with([
    'failed' => fn () => ConcernCheckResult::failed(ConcernCheckFailure::TooLarge, 'Diff is too large to classify.'),
    'unsure' => fn () => new ConcernCheckResult([['name' => 'Authentication', 'evidence' => 'x']], 'behavior_change', true),
]);

it('says nothing when the approval had no concern baseline', function (array $holdReasons, array $matchedAreas) {
    $this->request->update(['hold_reasons' => $holdReasons, 'matched_areas' => $matchedAreas]);
    fakeScopeConcernCheck(touching('Billing'));
    fakeScopeGitHub();

    PostScopeWideningCommentJob::dispatchSync($this->task, 7);

    expect(commentBodies())->toBe([])
        ->and($this->request->fresh()->notified_areas)->toBe([])
        ->and($this->task->logs()->where('message', 'like', 'Scope-widening check skipped%')->exists())->toBeTrue();
})->with([
    'floor hold' => [['floor'], []],
    'concern hold whose check failed' => [['concern'], []],
]);

it('returns without calling GitHub when there is no concerns file', function () {
    fakeYakFiles(['config.yml' => "version: 1\nco_owner_gate:\n  mode: enforce\n"]);
    fakeScopeConcernCheck(touching('Authentication'));
    fakeScopeGitHub();

    PostScopeWideningCommentJob::dispatchSync($this->task, 7);

    Http::assertNotSent(fn ($request) => str_contains($request->url(), '/pulls/7/files'));
    expect(commentBodies())->toBe([]);
});

it('falls back to the login when the approver has no name', function () {
    $this->approver->update(['name' => '']);
    fakeScopeConcernCheck(touching('Authentication'));
    fakeScopeGitHub();

    PostScopeWideningCommentJob::dispatchSync($this->task, 7);

    expect(commentBodies()[0])->toContain('what **sam** @sam approved. sam, can you');
});

it('calls them the co-owner when there is no name or valid login', function () {
    $this->approver->update(['name' => '']);
    $this->request->update(['decided_by_login' => 'bad login!']);
    fakeScopeConcernCheck(touching('Authentication'));
    fakeScopeGitHub();

    PostScopeWideningCommentJob::dispatchSync($this->task, 7);

    expect(commentBodies()[0])->toContain('what the co-owner approved. Can the co-owner take');
});

it('retries and posts nothing when the classifier errors', function () {
    fakeScopeConcernCheck(ConcernCheckResult::failed(ConcernCheckFailure::ClassifierError, 'Classifier failed: timeout'));
    fakeScopeGitHub();

    expect(fn () => PostScopeWideningCommentJob::dispatchSync($this->task, 7))->toThrow(RuntimeException::class);

    expect(commentBodies())->toBe([])
        ->and($this->request->fresh()->notified_areas)->toBe([]);
});

it('fills a missing patch from the compare diff before classifying', function () {
    $calls = new ArrayObject;
    fakeScopeConcernCheck(touching('Billing', 'Authentication'), $calls);
    Http::fake(gitHubTokenFake() + [
        'api.github.com/repos/o/r/pulls/7/files*' => Http::response([['filename' => 'app/Auth.php', 'status' => 'modified']]),
        'api.github.com/repos/o/r/pulls/7' => Http::response(['base' => ['sha' => 'base1'], 'head' => ['sha' => 'head1']]),
        'api.github.com/repos/o/r/compare/base1...head1' => Http::response("diff --git a/app/Auth.php b/app/Auth.php\n--- a/app/Auth.php\n+++ b/app/Auth.php\n@@ -1 +1 @@\n-a\n+b\n"),
        '*' => Http::response([], 201),
    ]);

    PostScopeWideningCommentJob::dispatchSync($this->task, 7);

    expect($calls[0][0]['patch'])->toContain('@@ -1 +1 @@');
});

it('logs a warning and retries when the comment fails', function () {
    fakeScopeConcernCheck(touching('Authentication'));
    fakeScopeGitHub(403, ['message' => 'Resource not accessible by integration'], 'app/Auth.php');

    expect(fn () => PostScopeWideningCommentJob::dispatchSync($this->task, 7))->toThrow(RequestException::class);

    expect($this->task->logs()->where('level', 'warning')->pluck('message')->all())->toBe(['Could not post the scope-widening comment on PR #7: 403 Resource not accessible by integration. The PR is unchanged. Reviewers may not be notified of every new concern. Retrying in 5m (1 of 3).'])
        ->and($this->request->fresh()->notified_areas)->toBe([]);
});

it('skips the scope check when no request was approved', function () {
    $this->request->update(['status' => CoOwnerRequestStatus::Expired]);
    Http::fake(gitHubTokenFake() + prFiles('app/Auth.php') + ['*' => Http::response([], 201)]);

    PostScopeWideningCommentJob::dispatchSync($this->task, 7);

    expect(commentBodies())->toBe([]);
    Http::assertNotSent(fn ($request) => str_contains($request->url(), '/pulls/7/files'));
});

it('dispatches the scope check when a follow-up pushes to an existing PR', function () {
    Bus::fake([PostScopeWideningCommentJob::class]);
    Http::fake(gitHubTokenFake() + [
        'api.github.com/repos/o/r/pulls?*' => Http::response([['number' => 7, 'html_url' => 'https://github.com/o/r/pull/7']]),
        '*' => Http::response([], 201),
    ]);

    CreatePullRequestJob::dispatchSync($this->task);

    Bus::assertDispatched(PostScopeWideningCommentJob::class, fn ($job) => $job->prNumber === 7);
});

it('does not dispatch the scope check when the conversation has no approved request', function () {
    $this->request->update(['status' => CoOwnerRequestStatus::Expired]);
    Bus::fake([PostScopeWideningCommentJob::class]);
    Http::fake(gitHubTokenFake() + ['api.github.com/repos/o/r/pulls?*' => Http::response([['number' => 7, 'html_url' => 'https://github.com/o/r/pull/7']])] + ['*' => Http::response([], 201)]);

    CreatePullRequestJob::dispatchSync($this->task);

    Bus::assertNotDispatched(PostScopeWideningCommentJob::class);
});

it('comments once when the classifier names a concern twice', function () {
    fakeScopeConcernCheck(touching('Authentication', 'Authentication'));
    fakeScopeGitHub();

    PostScopeWideningCommentJob::dispatchSync($this->task, 7);

    expect(commentBodies())->toHaveCount(1);
});

it('keeps notes already posted when a later comment fails, and a retry posts only the rest', function () {
    fakeScopeConcernCheck(touching('Authentication', 'Public API responses'));
    Http::fake(gitHubTokenFake() + prFiles('app/Auth.php') + ['api.github.com/repos/o/r/issues/7/comments' => Http::sequence()->push([], 201)->push(['message' => 'nope'], 403)->push([], 201)]);

    expect(fn () => PostScopeWideningCommentJob::dispatchSync($this->task, 7))->toThrow(RequestException::class);
    expect($this->request->fresh()->notified_areas)->toBe(['Authentication']);

    PostScopeWideningCommentJob::dispatchSync($this->task, 7);

    expect($this->request->fresh()->notified_areas)->toBe(['Authentication', 'Public API responses'])
        ->and(commentBodies())->toHaveCount(3)
        ->and(commentBodies()[2])->toContain('**Public API responses**');
});
