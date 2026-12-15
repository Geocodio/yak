<?php

use App\Enums\TaskStatus;
use App\Enums\ThreadStatus;
use App\Models\BranchDeployment;
use App\Models\Observation;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use Tests\Support\SavedPage;

/*
 * The Observations page that the page tests (tests/Pages/observations) open. UPDATE_PAGE_FIXTURES=1 saves it again.
 */
it('saves two days of decisions with and without a thread', function (): void {
    SavedPage::start();
    $this->actingAs(User::factory()->create(['name' => 'Jane Cooper', 'email' => 'jane@example.com']));

    Repository::factory()->create(['slug' => 'acme/app', 'ci_system' => 'github_actions']);

    $opened = function (string $publicId, string $at, array $observation, array $task): YakTask {
        $thread = Thread::factory()->create(['public_id' => $publicId, 'repo' => $observation['repo'], 'status' => ThreadStatus::Open]);
        $task = YakTask::factory()->create(['public_id' => $publicId, 'thread_id' => $thread->id, 'repo' => $observation['repo'], 'created_at' => $at, ...$task]);
        Observation::factory()->create([...$observation, 'yak_task_id' => $task->id, 'created_at' => $at]);

        return $task;
    };
    $declined = fn (string $at, array $observation): Observation => Observation::factory()->declined()->create([...$observation, 'created_at' => $at]);

    $opened('merged01', '2026-03-01 07:10:00', ['repo' => 'acme/app', 'subject' => 'Tests\\Feature\\MapTest', 'metadata' => ['commit_sha' => '4be1c09d7712', 'test_classes' => ['Tests\\Feature\\MapTest', 'Tests\\Feature\\PinTest']]],
        ['status' => TaskStatus::Success, 'result_summary' => 'Both tests waited for a tile server that answers slowly. They now use a saved tile.', 'pr_url' => 'https://github.com/acme/app/pull/41', 'pr_opened_at' => '2026-03-01 07:32:00', 'pr_merged_at' => '2026-03-01 11:05:00', 'completed_at' => '2026-03-01 07:32:00']);
    $audit = $opened('answer01', '2026-03-01 08:00:00', ['repo' => 'acme/app', 'source' => 'ci-failure', 'kind' => 'ci_failure.task_created', 'subject' => 'Security audit', 'reference_url' => 'https://github.com/acme/app/actions/runs/1', 'metadata' => ['branch' => 'main', 'commit_sha' => '9ab20f41cc10', 'failed_step' => 'Run composer audit', 'evidence' => 'default_branch']],
        ['status' => TaskStatus::AwaitingClarification, 'result_summary' => 'One package has a known problem and no fixed release yet.']);
    $declined('2026-03-01 12:20:00', ['repo' => 'acme/site', 'source' => 'email', 'kind' => 'email.wrong_recipient', 'subject' => '<1@example.com>', 'summary' => 'Ignored email "Invoice for February" (wrong recipient).', 'metadata' => ['subject' => 'Invoice for February', 'from' => 'billing@example.com']]);

    $covered = YakTask::factory()->create(['public_id' => 'answer02', 'thread_id' => Thread::factory()->create(['public_id' => 'answer02', 'repo' => 'acme/app', 'status' => ThreadStatus::Open])->id, 'repo' => 'acme/app', 'status' => TaskStatus::AwaitingClarification, 'result_summary' => 'One package has a known problem and no fixed release yet.', 'created_at' => '2026-03-01 08:00:00']);

    foreach (['2026-03-02 06:15:00', '2026-03-02 07:15:00', '2026-03-02 08:15:00'] as $at) {
        $declined($at, ['repo' => 'acme/app', 'source' => 'ci-failure', 'kind' => 'ci_failure.already_claimed', 'subject' => 'Security audit', 'yak_task_id' => $covered->id, 'reference_url' => 'https://github.com/acme/app/actions/runs/2/job/20', 'metadata' => ['branch' => 'main', 'commit_sha' => '17d0aa3e5b21', 'failed_step' => 'Run composer audit']]);
    }

    foreach (['2026-03-01 10:41:00', '2026-03-01 14:05:00', '2026-03-02 01:59:00'] as $at) {
        $declined($at, ['repo' => 'acme/app', 'source' => 'ci-failure', 'kind' => 'ci_failure.already_claimed', 'subject' => 'Security audit', 'yak_task_id' => $audit->id, 'reference_url' => 'https://github.com/acme/app/actions/runs/1/job/10', 'metadata' => ['branch' => 'main']]);
    }
    $opened('review01', '2026-03-02 07:40:00', ['repo' => 'acme/site', 'source' => 'sentry', 'kind' => 'sentry.task_created', 'subject' => '8123', 'reference_url' => 'https://sentry.example.com/issues/8123', 'metadata' => ['title' => 'TypeError: Cannot read properties of undefined (reading "price")']],
        ['status' => TaskStatus::Success, 'result_summary' => 'The cart page read the price before the plan had loaded. It now waits for the plan.', 'pr_url' => 'https://github.com/acme/site/pull/88', 'pr_opened_at' => '2026-03-02 08:05:00', 'completed_at' => '2026-03-02 08:05:00']);
    BranchDeployment::factory()->create(['id' => 1, 'yak_task_id' => null]);

    foreach (['feature/new-header' => '2026-03-02 08:30:00', 'feature/footer-links' => '2026-03-02 08:50:00'] as $branch => $at) {
        $declined($at, ['repo' => 'acme/site', 'source' => 'preview-repair', 'kind' => 'preview_repair.capped', 'subject' => 'deployment:1', 'reference_url' => 'https://yak.example.com/deployments/1', 'metadata' => ['branch' => $branch, 'pr_number' => 90, 'commit_sha' => 'c0ffee12ab34', 'phase' => 'lifecycle', 'error' => 'npm error Missing script: "build:preview"']]);
    }
    $opened('working1', '2026-03-02 09:15:00', ['repo' => 'acme/app', 'source' => 'ci-failure', 'kind' => 'ci_failure.task_created', 'subject' => 'Static analysis', 'metadata' => ['branch' => 'feature/search', 'evidence' => 'cross_branch', 'failed_step' => 'Run the analyser']], ['status' => TaskStatus::Running]);

    SavedPage::matches('observations/timeline', $this->get(route('observations')));
});
