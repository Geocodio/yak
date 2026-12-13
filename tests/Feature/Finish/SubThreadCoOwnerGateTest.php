<?php

use App\Enums\TaskStatus;
use App\Enums\ThreadKind;
use App\Jobs\CreatePullRequestJob;
use App\Jobs\SendCoOwnerMessagesJob;
use App\Models\Thread;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;

require_once __DIR__ . '/../../Support/FinishTurnHelpers.php';

it('a sub-thread pull request passes the co-owner gate', function () {
    configureFakeGitHubApp();
    Bus::fake([SendCoOwnerMessagesJob::class]);
    fakeYakFiles(['config.yml' => "version: 1\nco_owner_gate:\n  mode: enforce\n", 'risk-profile.yml' => concernsYaml()]);
    Http::fake(gitHubTokenFake() + ['api.github.com/repos/o/r/compare/*' => Http::response(['files' => [['filename' => 'AGENTS.md', 'status' => 'modified', 'additions' => 4, 'deletions' => 1]]])] + ['*' => Http::response([])]);
    [$task, , $child] = endedTurn(taskAttributes: ['source' => 'stack', 'branch_name' => 'yak/main-fix/docs'], repositoryAttributes: ['github_full_name' => 'o/r', 'default_branch' => 'main']);
    $parent = Thread::factory()->create(['repo' => 'acme/app']);
    $child->update(['parent_thread_id' => $parent->id, 'root_thread_id' => $parent->id, 'kind' => ThreadKind::Implement, 'opens_pull_request' => true]);
    $task->update(['status' => TaskStatus::AwaitingCi, 'started_by_user_id' => null]);

    CreatePullRequestJob::dispatchSync($task->fresh());

    expect($task->fresh()->pr_url)->toBeNull()->and($task->fresh()->status)->toBe(TaskStatus::AwaitingCoOwner);
});
