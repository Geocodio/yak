<?php

use App\Enums\TurnMessageKind;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\ReviewAddressItem;
use App\Models\ReviewAddressRound;
use App\Models\ReviewQuestionCard;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\Reviews\ReviewAddressFlow;
use Tests\Support\SavedPage;

require_once __DIR__ . '/../../Support/ReviewAddressHelpers.php';

/*
 * The pages of addressing review feedback from a thread, with thread reviews on, saved for tests/Pages/reviews/address.test.ts.
 * UPDATE_PAGE_FIXTURES=1 saves them again.
 */
beforeEach(function (): void {
    SavedPage::start();
    config()->set('yak.pr_review.thread_reviews', true);
    $this->jane = User::factory()->create(['name' => 'Jane Cooper', 'email' => 'jane@example.com', 'github_login' => 'jane']);
    Repository::factory()->create(['slug' => 'acme/app', 'github_full_name' => 'acme/app', 'is_active' => true, 'pr_review_enabled' => true]);
    $this->thread = Thread::factory()->create(['public_id' => 'thread01', 'created_by_user_id' => $this->jane->id, 'title' => 'Export usage as CSV', 'repo' => 'acme/app']);
    YakTask::factory()->create(['thread_id' => $this->thread->id, 'description' => 'Export usage as CSV', 'repo' => 'acme/app', 'pr_url' => 'https://github.com/acme/app/pull/214']);
    addressPullRequest($this->thread, 214);
    $this->actingAs($this->jane);
});

/** @param array<string, mixed> $attributes */
function addressPlanItem(TaskRun $run, string $key, array $attributes = []): ReviewAddressItem
{
    return ReviewAddressItem::factory()->create([
        'thread_id' => $run->thread_id, 'task_run_id' => $run->id, 'repo' => 'acme/app', 'pr_number' => 214, 'pr_url' => 'https://github.com/acme/app/pull/214', 'item_key' => $key, ...$attributes,
    ]);
}

/**
 * @param  list<array{label: string, recommended: bool}>  $options
 * @param  array<string, mixed>  $attributes
 * @return array<string, mixed>
 */
function addressQuestionStep(string $id, string $header, string $question, array $options, array $attributes = []): array
{
    return [
        'id' => $id, 'pr' => 214, 'header' => $header, 'question' => $question, 'why' => null, 'findingId' => null, 'itemKey' => null, 'multiSelect' => false,
        'options' => array_map(fn (array $option): array => ['description' => '', ...$option], $options), 'addedInVersion' => 1, 'removedReason' => null, 'answer' => null, ...$attributes,
    ];
}

it('saves a thread while Yak addresses the feedback: the plan in every group, teammate replies and the question card', function (): void {
    $review = addressReview(214);
    $memory = addressFinding($review, 'must_fix', ['file_path' => 'app/Http/Controllers/UsageExportController.php', 'line_number' => 41, 'body' => 'Export loads every `usage_days` row into memory.', 'proof_status' => 'reproduced']);
    $format = addressFinding($review, 'should_fix', ['file_path' => 'app/Exports/UsageCsv.php', 'line_number' => 19, 'body' => 'Should the export name the file after the team or the date range?', 'is_question' => true]);
    $run = TaskRun::factory()->create(['thread_id' => $this->thread->id, 'turn_state' => 'running', 'started_at' => now()->subMinutes(3)]);
    ThreadTurnMessage::query()->create(['task_run_id' => $run->id, 'uuid' => 'address-1', 'kind' => TurnMessageKind::Prompt, 'state' => 'sent', 'text' => 'Address the review feedback on #214', 'intent' => ReviewAddressFlow::INTENT_ADDRESS]);

    addressPlanItem($run, "finding:{$memory->id}", ['severity' => 'must_fix', 'file_path' => 'app/Http/Controllers/UsageExportController.php', 'line_number' => 41, 'summary' => 'Stream the export instead of loading every row.', 'status' => 'fixed', 'sha' => 'c81d2e4000000000000000000000000000000000']);
    addressPlanItem($run, 'finding:9001', ['severity' => 'should_fix', 'file_path' => 'resources/js/pages/Usage/Index.tsx', 'line_number' => 88, 'summary' => 'Disable Export while the download runs.', 'status' => 'queued']);
    addressPlanItem($run, 'finding:9002', ['severity' => 'consider', 'file_path' => 'app/Exports/UsageCsv.php', 'line_number' => 30, 'summary' => 'Use the shared header list.', 'status' => 'wont_fix', 'why' => 'The shared list has no usage columns yet.']);
    addressPlanItem($run, "finding:{$format->id}", ['severity' => 'should_fix', 'is_question' => true, 'file_path' => 'app/Exports/UsageCsv.php', 'line_number' => 19, 'summary' => 'Name the file after the team or the date range?', 'status' => 'asking']);
    addressPlanItem($run, 'teammate_thread:1', ['kind' => ReviewAddressItem::KIND_TEAMMATE_THREAD, 'source' => 'teammate', 'author_login' => 'priya-shah', 'severity' => null, 'file_path' => 'routes/web.php', 'line_number' => 212, 'summary' => 'Add a policy check on the export route.', 'status' => 'fixed', 'sha' => 'c81d2e4000000000000000000000000000000000', 'reply_body' => 'Added `can:view,team` to the route in c81d2e4.', 'reply_status' => 'ready']);
    addressPlanItem($run, 'teammate_thread:2', ['kind' => ReviewAddressItem::KIND_TEAMMATE_THREAD, 'source' => 'teammate', 'author_login' => 'sam-lee', 'severity' => null, 'file_path' => null, 'line_number' => null, 'summary' => 'Keep the old CSV columns for one release.', 'status' => 'wont_fix', 'why' => 'The old columns were removed in #201.', 'reply_body' => 'The old columns went away in #201, so there is nothing left to keep.', 'reply_status' => 'failed', 'reply_error' => 'The review thread is resolved.']);

    ReviewQuestionCard::factory()->create(['thread_id' => $this->thread->id, 'task_run_id' => $run->id, 'version' => 2, 'steps' => [
        addressQuestionStep('s1', 'File name', 'What should the export file be called?', [['label' => 'Team and date range', 'recommended' => true], ['label' => 'Team only', 'recommended' => false]], [
            'why' => 'The finding asks which name people expect; both work.', 'findingId' => $format->id, 'itemKey' => "finding:{$format->id}",
        ]),
        addressQuestionStep('s2', 'Columns', 'Which columns go first?', [['label' => 'Date first', 'recommended' => false], ['label' => 'Team first', 'recommended' => true]], ['addedInVersion' => 2]),
        addressQuestionStep('s3', 'Old export', 'Keep the old export link?', [['label' => 'Keep it', 'recommended' => true], ['label' => 'Remove it', 'recommended' => false]], ['removedReason' => 'Priya resolved the thread on GitHub.']),
    ]]);

    ReviewAddressRound::factory()->create(['thread_id' => $this->thread->id, 'repo' => 'acme/app', 'pr_number' => 214, 'pr_url' => 'https://github.com/acme/app/pull/214', 'tier' => 'careful', 'state' => 'requested', 'sha' => 'b72d4f1000000000000000000000000000000000', 'tests_passed' => true, 'fixed_count' => 3, 'skipped_count' => 1, 'open_count' => 1, 'created_at' => now()->subHour()]);

    SavedPage::thread('thread/reviews/address-running', $this->thread);
});

it('saves a thread with a quick review that offers Apply, and an applied quick round', function (): void {
    $review = addressReview(214, ['verdict' => 'Approve with suggestions', 'risk_assessment' => ['risk' => 'low'], 'pipeline' => ['decision' => ['ran' => false]], 'deep_review' => null]);
    addressFinding($review, 'should_fix', ['file_path' => 'resources/js/pages/Usage/Index.tsx', 'line_number' => 88, 'body' => 'Export stays enabled while the download runs.']);
    addressFinding($review, 'consider', ['file_path' => 'app/Exports/UsageCsv.php', 'line_number' => 19, 'body' => 'Name the file after the team and the date range.']);
    addressFinding($review, 'consider', ['file_path' => 'app/Exports/UsageCsv.php', 'line_number' => 30, 'body' => 'Use the shared header list.']);
    $run = TaskRun::factory()->create(['thread_id' => $this->thread->id, 'turn_state' => 'completed', 'started_at' => now()->subHours(2)]);
    ThreadTurnMessage::query()->create(['task_run_id' => $run->id, 'uuid' => 'apply-1', 'kind' => TurnMessageKind::Prompt, 'state' => 'sent', 'text' => 'Apply 2 review fixes on #214.', 'intent' => ReviewAddressFlow::INTENT_APPLY]);
    ReviewAddressRound::factory()->create(['thread_id' => $this->thread->id, 'task_run_id' => $run->id, 'repo' => 'acme/app', 'pr_number' => 214, 'pr_url' => 'https://github.com/acme/app/pull/214', 'tier' => 'quick', 'state' => 'done', 'sha' => '1f2e3d4000000000000000000000000000000000', 'tests_passed' => true, 'fixed_count' => 2, 'skipped_count' => 1, 'created_at' => now()->subHours(2)]);

    SavedPage::thread('thread/reviews/address-quick', $this->thread);
});

it('saves the review page of a pull request a thread holds', function (): void {
    addressReview(214);

    SavedPage::matches('pr-reviews/for-pr-thread-hold', $this->get('/pr-reviews/for/acme/app/214'));
});

it('saves the new-thread page that addresses a reviewed pull request', function (): void {
    ClaudeAccount::factory()->default()->create(['owner_user_id' => $this->jane->id, 'name' => 'Main', 'validated_at' => now()]);
    addressReview(214);
    YakTask::query()->where('mode', 'review')->update(['branch_name' => 'yak/fix-214', 'description' => 'Review PR #214: Export usage as CSV']);

    SavedPage::matches('new-thread/address-start', $this->get(route('threads.new', ['address' => 'acme/app#214'])));
});
