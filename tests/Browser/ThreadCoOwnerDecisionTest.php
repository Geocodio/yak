<?php

use App\Enums\CoOwnerRequestStatus;
use App\Enums\TaskStatus;
use App\Models\CoOwnerRequest;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\CoOwner\CoOwnerDecisions;
use Illuminate\Support\Facades\Cache;

/**
 * @return array{0: Thread, 1: CoOwnerRequest}
 */
function heldThreadForCoOwner(?User $requester = null, array $askedUserIds = []): array
{
    $repository = Repository::query()->where('slug', 'acme/app')->first() ?? Repository::factory()->create(['slug' => 'acme/app', 'github_full_name' => 'acme/app']);
    $task = YakTask::factory()->awaitingCoOwner()->create([
        'repo' => $repository->slug,
        'started_by_user_id' => $requester?->id,
        'branch_name' => 'yak/api-headers',
    ]);
    $request = CoOwnerRequest::factory()->create([
        'task_id' => $task->id,
        'repository_id' => $repository->id,
        'asked_user_ids' => $askedUserIds,
        'additions' => 84,
        'deletions' => 2,
        'file_count' => 3,
    ]);

    return [Thread::query()->findOrFail($task->thread_id), $request];
}

function grantThreadWriteAccess(CoOwnerRequest $request, User $user, string $access = 'write'): void
{
    Cache::put("co-owner:write-access:{$request->repository_id}:{$user->github_id}", $access, now()->addMinutes(10));
}

it('lets an asked co-owner approve from the card and turns the pull request button into the pull request', function () {
    $viewer = User::factory()->withGitHub(4242, 'jane-cooper')->create(['name' => 'Jane Cooper']);
    [$thread, $request] = heldThreadForCoOwner(User::factory()->create(['name' => 'Priya Shah']), [$viewer->id]);
    grantThreadWriteAccess($request, $viewer);
    $this->mock(CoOwnerDecisions::class, fn ($mock) => $mock->shouldReceive('approve')->once()->andReturnUsing(function (CoOwnerRequest $held) {
        $held->update(['status' => CoOwnerRequestStatus::Approved, 'decided_at' => now()]);
        $held->task->update(['status' => TaskStatus::Success, 'pr_url' => 'https://github.com/acme/app/pull/7', 'pr_number' => 7, 'pr_opened_at' => now()]);

        ThreadRepository::query()->where('thread_id', $held->task->thread_id)->update(['pull_request_url' => 'https://github.com/acme/app/pull/7', 'pull_request_number' => 7]);

        return $held->task->refresh();
    }));
    $this->actingAs($viewer);

    visit("/threads/{$thread->public_id}")
        ->assertVisible('[data-testid="card-co-owner"]')
        ->assertSeeIn('[data-testid="card-co-owner"]', 'Yak is waiting for a co-owner before it opens the pull request')
        ->assertSeeIn('[data-testid="pull-request-held"]', 'Held for a co-owner')
        ->assertSeeIn('[data-testid="overview-co-owner"]', 'Jane Cooper')
        ->click('[data-testid="co-owner-approve"]')
        ->assertSeeIn('[data-testid="thread-header-pr"]', '#7')
        ->assertMissing('[data-testid="pull-request-held"]')
        ->assertMissing('[data-testid="card-co-owner"]')
        ->assertNoJavaScriptErrors();
});
