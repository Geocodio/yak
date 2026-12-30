<?php

use App\Enums\TaskStatus;
use App\Enums\ThreadSource;
use App\Enums\ThreadStatus;
use App\Enums\TurnState;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use Tests\Support\SavedPage;

/*
 * The Open view of Observations in the states the server builds, saved for the page tests in tests/Pages/observations/open.test.ts.
 * UPDATE_PAGE_FIXTURES=1 saves them again.
 */
beforeEach(function (): void {
    SavedPage::start();
    $this->jane = User::factory()->create(['name' => 'Jane Cooper', 'email' => 'jane@example.com']);
    $this->actingAs($this->jane);
});

it('saves the page without errors', function (): void {
    SavedPage::matches('observations/open-empty', $this->get(route('observations.open')));
});

it('saves the page with an error in every section', function (): void {
    $priya = User::factory()->create(['name' => 'Priya Shah', 'email' => 'priya@example.com']);
    $error = function (string $id, string $title, string $at, array $thread = [], array $task = [], TurnState $turn = TurnState::Completed): Thread {
        $created = Thread::factory()->create(['public_id' => $id, 'title' => $title, 'repo' => 'acme/api', 'source' => ThreadSource::Sentry, 'created_at' => $at, 'last_activity_at' => $at, ...$thread]);
        $request = YakTask::factory()->create(['thread_id' => $created->id, 'repo' => $created->repo, 'description' => $title, 'started_by_user_id' => null, 'source' => 'sentry', 'status' => TaskStatus::Success, 'pr_url' => null, ...$task]);
        TaskRun::factory()->create(['yak_task_id' => $request->id, 'thread_id' => $created->id, 'turn_state' => $turn, 'driver_user_id' => null, 'created_at' => $at, 'finished_at' => $turn === TurnState::Completed ? $at : null]);

        return $created;
    };
    $fix = fn (Thread $thread, int $number, string $state = 'open'): ThreadRepository => ThreadRepository::factory()->create([
        'thread_id' => $thread->id, 'repo' => $thread->repo, 'pull_request_number' => $number, 'pull_request_url' => "https://github.com/{$thread->repo}/pull/{$number}",
        'pull_request_state' => $state, 'ci_status' => 'passing', 'pull_request_mergeable_state' => 'clean', 'pull_request_closed_at' => $state === 'merged' ? '2026-03-02 08:00:00' : null,
    ]);
    $question = ['open_questions' => [['id' => 'q1', 'userId' => null, 'runId' => null, 'questions' => [['text' => 'May an order have no address?', 'options' => ['Yes', 'No']]]]]];
    $check = ['source' => 'ci-failure'];

    $error('error001', 'Undefined key "address" in the order export', '2026-03-02 08:40:00', $question);
    $error('error002', 'The invoice mail has no sender', '2026-03-01 09:00:00', ['repo' => 'acme/web', 'owner_user_id' => $priya->id], ['status' => TaskStatus::Failed, 'error_log' => 'The sandbox did not start.'], TurnState::Failed);
    $fix($error('error003', 'Division by zero in the price per seat', '2026-03-01 12:00:00', ['owner_user_id' => $this->jane->id]), 41);
    $fix($error('error004', 'Login test fails on main', '2026-03-01 11:00:00', ['repo' => 'acme/web', 'source' => ThreadSource::Github], $check), 42);
    $error('error005', 'Preview of the login page does not start', '2026-03-02 09:20:00', ['source' => ThreadSource::PreviewRepair], ['source' => 'preview-repair', 'status' => TaskStatus::Running], TurnState::Running);
    $fix($error('error006', 'Too many queries on the start page', '2026-03-01 10:00:00', ['status' => ThreadStatus::Closed, 'close_reason' => 'pr_merged', 'closed_at' => '2026-03-02 08:00:00']), 40, 'merged');
    $error('error007', 'Timeout in the nightly import', '2026-02-20 09:00:00');
    $error('error008', 'Connection reset while sending a webhook', '2026-02-14 09:00:00', ['repo' => 'acme/web']);
    $error('error009', 'Checkout test fails now and then', '2026-02-18 09:00:00', ['owner_user_id' => $priya->id, 'source' => ThreadSource::Github], $check);
    $error('error010', 'Preview of the docs does not start', '2026-02-12 09:00:00', ['source' => ThreadSource::PreviewRepair], ['source' => 'preview-repair']);

    SavedPage::matches('observations/open-every-section', $this->get(route('observations.open')));
});
