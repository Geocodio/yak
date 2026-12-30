<?php

use App\Enums\CoOwnerRequestStatus;
use App\Jobs\RunFollowUpJob;
use App\Jobs\SendCoOwnerMessagesJob;
use App\Jobs\SendNotificationJob;
use App\Models\ActionRun;
use App\Models\CoOwnerRequest;
use App\Models\Repository;
use App\Models\User;
use App\Models\YakTask;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    configureFakeGitHubApp();
    config()->set('yak.pr_title_writer.enabled', false);
    Bus::fake([SendCoOwnerMessagesJob::class, SendNotificationJob::class, RunFollowUpJob::class]);
    $repository = Repository::factory()->create(['slug' => 'o-r', 'github_full_name' => 'o/r', 'default_branch' => 'main']);
    $this->requester = User::factory()->create(['name' => 'Rita Requester']);
    $viewer = User::factory()->withGitHub()->create(['name' => 'Alex Morgan']);
    $this->task = YakTask::factory()->awaitingCoOwner()->create([
        'repo' => 'o-r', 'branch_name' => 'yak/x', 'source' => 'slack', 'description' => 'Fix auth', 'started_by_user_id' => $this->requester->id,
    ]);
    $this->request = CoOwnerRequest::factory()->create([
        'task_id' => $this->task->id,
        'repository_id' => $repository->id,
        'asked_user_ids' => [$viewer->id],
        'matched_areas' => [['name' => 'HTTP kernel', 'risk' => 'high', 'rationale' => 'Every request passes through it.', 'paths' => ['app/Http/Kernel.php']]],
    ]);
    $this->actingAs($viewer);
});

function tasksG6FakeCoOwnerGitHub(string $role = 'write', int $pullStatus = 200): void
{
    Http::fake(gitHubTokenFake() + [
        'api.github.com/user/4242' => Http::response(['login' => 'amorgan']),
        'api.github.com/repos/o/r/collaborators/*/permission' => Http::response(['role_name' => $role]),
        'api.github.com/repos/o/r/pulls?*' => Http::response([]),
        'api.github.com/repos/o/r/compare/*' => Http::response([], 404),
        'api.github.com/repos/o/r/pulls' => Http::response($pullStatus === 200 ? ['number' => 7, 'html_url' => 'https://github.com/o/r/pull/7'] : ['message' => 'Validation Failed'], $pullStatus),
        'api.github.com/repos/o/r/pulls/7' => Http::response(['number' => 7, 'html_url' => 'https://github.com/o/r/pull/7']),
        'api.github.com/repos/o/r/issues/*/labels' => Http::response([]),
        'api.github.com/repos/o/r/assignees/*' => Http::response([], 204),
        'api.github.com/repos/o/r/issues/*/assignees' => Http::response([], 201),
        'api.github.com/graphql' => Http::response(['data' => []]),
        'api.github.com/app' => Http::response(['slug' => 'yak']),
        'api.github.com/repos/o/r/pulls/*/requested_reviewers' => Http::response([]),
        'api.github.com/repos/o/r/git/refs/*' => Http::response([], 204),
    ]);
}

/** The run the last decision left on the thread: the queue is synchronous in tests, so the job has finished. */
function tasksG6DecisionRun(string $verb): ActionRun
{
    return ActionRun::query()->where('kind', 'like', "co-owner.{$verb}:%")->latest('id')->firstOrFail();
}

it('takes a decision from the thread', function (string $verb, string $sentence, CoOwnerRequestStatus $status, bool $asRequester) {
    tasksG6FakeCoOwnerGitHub();
    if ($asRequester) {
        $this->actingAs($this->requester);
    }

    $this->post(route("threads.co-owner.{$verb}", $this->task->thread), ['feedback' => 'Use the existing guard.'])->assertRedirect();

    expect(tasksG6DecisionRun($verb)->result)->toBe(['sentence' => $sentence])
        ->and($this->request->fresh()->status)->toBe($status)
        ->and($this->request->fresh()->feedback)->toBe($verb === 'request-changes' ? 'Use the existing guard.' : null)
        ->and($this->task->fresh()->pr_url)->toBe($verb === 'approve' ? 'https://github.com/o/r/pull/7' : null);
})->with([
    ['approve', 'Approved. PR #7 is open.', CoOwnerRequestStatus::Approved, false],
    ['request-changes', 'Feedback sent. Yak is running a follow-up.', CoOwnerRequestStatus::ChangesRequested, false],
    ['reject', 'Rejected. The branch was deleted.', CoOwnerRequestStatus::Rejected, false],
    ['withdraw', 'Withdrawn. The branch was deleted.', CoOwnerRequestStatus::Withdrawn, true],
]);

it('refuses a decision that the person may not take or that GitHub refuses', function (string $verb, string $role, int $pullStatus, array $result, string $message = '') {
    tasksG6FakeCoOwnerGitHub($role, $pullStatus);

    $this->post(route("threads.co-owner.{$verb}", $this->task->thread))->assertRedirect();

    expect(tasksG6DecisionRun($verb))->status->toBe('failed')->result->toMatchArray($result)->message->toContain($message)
        ->and($this->request->fresh()->status)->toBe(CoOwnerRequestStatus::Pending);
})->with([
    'no write access' => ['approve', 'read', 200, ['reason' => 'no_write_access']],
    'withdrawal by someone else' => ['withdraw', 'write', 200, ['reason' => 'not_requester']],
    'GitHub error' => ['approve', 'write', 422, ['reason' => 'github_failed', 'status' => 422], '422'],
]);

it('refuses a decision on a request that is already resolved', function () {
    tasksG6FakeCoOwnerGitHub();
    $this->request->update(['status' => CoOwnerRequestStatus::Rejected]);

    $this->post(route('threads.co-owner.approve', $this->task->thread))->assertRedirect();

    expect(tasksG6DecisionRun('approve'))->status->toBe('failed')->result->toMatchArray(['reason' => 'already_resolved']);
});

it('requires feedback of a sensible length to request changes', function (string $feedback) {
    $this->post(route('threads.co-owner.request-changes', $this->task->thread), ['feedback' => $feedback])->assertSessionHasErrors('feedback');

    expect($this->request->fresh()->status)->toBe(CoOwnerRequestStatus::Pending);
})->with(['empty' => '', 'too long' => str_repeat('a', 5001)]);
