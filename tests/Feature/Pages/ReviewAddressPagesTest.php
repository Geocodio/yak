<?php

use App\Enums\ReviewFailureKind;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Enums\TurnMessageKind;
use App\Http\Resources\ReviewStatusData;
use App\Models\Artifact;
use App\Models\PrReview;
use App\Models\PrTeammateReview;
use App\Models\PrTeammateReviewThread;
use App\Models\Repository;
use App\Models\ReviewAddressItem;
use App\Models\ReviewAddressRound;
use App\Models\ReviewQuestionCard;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\Reviews\ReviewAddressFlow;
use App\Services\Threads\Reviews\ReviewFixTurn;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\Support\SavedPage;

require_once __DIR__ . '/../../Support/ReviewAddressHelpers.php';

/*
 * The pages of addressing review feedback from a thread, with thread reviews on, saved for tests/Pages/reviews.
 * UPDATE_PAGE_FIXTURES=1 saves them again.
 */
beforeEach(function (): void {
    SavedPage::start();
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
    ThreadTurnMessage::query()->create(['task_run_id' => $run->id, 'uuid' => '3f0c1c52-6f0e-4b1c-9a53-0c8f5a1d2101', 'kind' => TurnMessageKind::Prompt, 'state' => 'sent', 'text' => 'Address the review feedback on #214', 'intent' => ReviewAddressFlow::INTENT_ADDRESS]);

    addressPlanItem($run, "finding:{$memory->id}", ['severity' => 'must_fix', 'file_path' => 'app/Http/Controllers/UsageExportController.php', 'line_number' => 41, 'summary' => 'Stream the export instead of loading every row.', 'status' => 'fixed', 'sha' => 'c81d2e4000000000000000000000000000000000']);
    $disable = addressFinding($review, 'should_fix', ['file_path' => 'resources/js/pages/Usage/Index.tsx', 'line_number' => 88, 'body' => 'Export stays enabled while the download runs.']);
    $headers = addressFinding($review, 'consider', ['file_path' => 'app/Exports/UsageCsv.php', 'line_number' => 30, 'body' => 'Use the shared header list.']);
    $volume = addressFinding($review, 'should_fix', ['file_path' => 'app/Http/Controllers/UsageExportController.php', 'line_number' => 24, 'body' => 'Does any team export more than a million rows a month?', 'is_question' => true, 'source' => 'deep']);
    addressPlanItem($run, "finding:{$disable->id}", ['severity' => 'should_fix', 'file_path' => 'resources/js/pages/Usage/Index.tsx', 'line_number' => 88, 'summary' => 'Disable Export while the download runs.', 'status' => 'queued']);
    addressPlanItem($run, "finding:{$headers->id}", ['severity' => 'consider', 'file_path' => 'app/Exports/UsageCsv.php', 'line_number' => 30, 'summary' => 'Use the shared header list.', 'status' => 'handled', 'why' => 'Left as is: the shared list has no usage columns yet.']);
    addressPlanItem($run, "finding:{$volume->id}", ['severity' => 'should_fix', 'is_question' => true, 'source' => 'deep', 'file_path' => 'app/Http/Controllers/UsageExportController.php', 'line_number' => 24, 'summary' => 'Does any team export more than a million rows a month?', 'status' => 'asking']);
    addressPlanItem($run, "finding:{$format->id}", ['severity' => 'should_fix', 'is_question' => true, 'file_path' => 'app/Exports/UsageCsv.php', 'line_number' => 19, 'summary' => 'Name the file after the team or the date range?', 'status' => 'asking']);
    addressPlanItem($run, 'thread:1', ['kind' => ReviewAddressItem::KIND_TEAMMATE_THREAD, 'source' => 'teammate', 'author_login' => 'priya-shah', 'severity' => null, 'file_path' => 'routes/web.php', 'line_number' => 212, 'summary' => 'Add a policy check on the export route.', 'status' => 'fixed', 'sha' => 'c81d2e4000000000000000000000000000000000', 'reply_body' => 'Added `can:view,team` to the route in c81d2e4.', 'reply_status' => 'ready']);
    addressPlanItem($run, 'thread:2', ['kind' => ReviewAddressItem::KIND_TEAMMATE_THREAD, 'source' => 'teammate', 'author_login' => 'sam-lee', 'severity' => null, 'file_path' => null, 'line_number' => null, 'summary' => 'Keep the old CSV columns for one release.', 'status' => 'wont_fix', 'why' => 'The old columns were removed in #201.', 'reply_body' => 'The old columns went away in #201, so there is nothing left to keep.', 'reply_status' => 'failed', 'reply_error' => 'The review thread is resolved.']);

    ReviewQuestionCard::factory()->create(['thread_id' => $this->thread->id, 'task_run_id' => $run->id, 'version' => 2, 'steps' => [
        addressQuestionStep('s1', 'File name', 'What should the export file be called?', [
            ['label' => 'Team and date range', 'example' => 'acme-usage-2026-11.csv', 'description' => 'Each month gets its own file.', 'recommended' => true],
            ['label' => 'Team only', 'example' => 'acme-usage.csv', 'description' => 'Monthly downloads still collide.', 'recommended' => false],
        ], [
            'found' => 'Every export downloads as usage.csv.', 'why' => 'Finance downloads one file a month, and identical names overwrite each other.', 'recommendation' => 'It keeps months apart.', 'findingId' => $format->id, 'itemKey' => "finding:{$format->id}",
        ]),
        addressQuestionStep('s2', 'Volume', 'Does any team export more than a million rows a month?', [['label' => 'No, keep it a download', 'recommended' => true], ['label' => 'Yes, queue it', 'recommended' => false]], [
            'addedInVersion' => 2, 'found' => 'The export builds the whole file while the person waits.', 'why' => 'Above a million rows the download times out.', 'findingId' => $volume->id, 'itemKey' => "finding:{$volume->id}",
        ]),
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
    ThreadTurnMessage::query()->create(['task_run_id' => $run->id, 'uuid' => '3f0c1c52-6f0e-4b1c-9a53-0c8f5a1d2102', 'kind' => TurnMessageKind::Prompt, 'state' => 'sent', 'text' => 'Apply 2 review fixes on #214.', 'intent' => ReviewAddressFlow::INTENT_APPLY]);
    ReviewAddressRound::factory()->create(['thread_id' => $this->thread->id, 'task_run_id' => $run->id, 'repo' => 'acme/app', 'pr_number' => 214, 'pr_url' => 'https://github.com/acme/app/pull/214', 'tier' => 'quick', 'state' => 'done', 'sha' => '1f2e3d4000000000000000000000000000000000', 'tests_passed' => true, 'fixed_count' => 2, 'skipped_count' => 1, 'created_at' => now()->subHours(2)]);

    SavedPage::thread('thread/reviews/address-quick', $this->thread);
});

/**
 * The page of one review status, with the details the Review tab reads by itself.
 *
 * @param  array<int|string, string>  $alsoFetches
 */
function saveReviewState(Thread $thread, string $name, string $status, array $alsoFetches = []): void
{
    expect(ReviewStatusData::for(ThreadRepository::query()->where('pull_request_number', 214)->firstOrFail())['key'])->toBe($status);

    SavedPage::thread("thread/reviews/state-{$name}", $thread, ['/threads/thread01/reviews/214/findings' => route('threads.reviews.findings', [$thread, 214, 'repo' => 'acme/app']), ...$alsoFetches]);
}

/** @param array<string, mixed> $attributes */
function changeReviewedPullRequest(array $attributes): void
{
    ThreadRepository::query()->where('pull_request_number', 214)->update($attributes);
}

/**
 * The review of #214 and the turn Yak fixes it with: three fixes, a choice of its own, a request of Priya Shah, and what
 * the test asks. Each status is the item's status on the plan, or null to leave the item out of the plan.
 *
 * @param  array{memory?: string, admin?: string, failed?: string, zone?: string, header?: string}  $statuses
 * @return array{review: PrReview, run: TaskRun}
 */
function reviewWithFixTurn(Thread $thread, array $statuses = [], bool $isRunning = false, bool $isChecked = true): array
{
    User::factory()->withGitHub(4243, 'priya-shah')->create(['name' => 'Priya Shah', 'email' => 'priya@example.com']);
    $sha = 'b72d4f1000000000000000000000000000000000';
    $url = 'https://github.com/acme/app/pull/214';
    $review = addressReview(214, ['submitted_at' => now()->subMinutes(20)]);
    $run = TaskRun::factory()->create(['thread_id' => $thread->id, 'turn_state' => $isRunning ? 'running' : 'completed', 'started_at' => now()->subMinutes(15), 'finished_at' => $isRunning ? null : now()->subMinutes(8)]);
    ThreadTurnMessage::query()->create(['task_run_id' => $run->id, 'uuid' => '3f0c1c52-6f0e-4b1c-9a53-0c8f5a1d2103', 'kind' => TurnMessageKind::Prompt, 'state' => 'sent', 'text' => 'Fix the review feedback on #214', 'intent' => ReviewAddressFlow::INTENT_ADDRESS, 'source' => ReviewFixTurn::SOURCE, 'created_at' => now()->subMinutes(15)]);

    $findings = [
        'memory' => ['must_fix', 'app/Exports/UsageCsv.php', 26, "`UsageCsv` loads every row into memory.\n\n```original\n\$rows = UsageDay::all();\n```\n\n```suggestion\n\$rows = UsageDay::query()->lazy();\n```"],
        'admin' => ['must_fix', 'routes/exports.php', 58, '`PUT settings/exports` has no admin check.'],
        'failed' => ['should_fix', 'app/Jobs/ExportJob.php', 81, 'A failed export keeps the state `running`.'],
        'zone' => ['should_fix', 'app/Exports/UsageCsv.php', 44, 'Dates in the file have no time zone.'],
    ];

    foreach ($findings as $name => [$severity, $file, $line, $body]) {
        $status = $statuses[$name] ?? 'fixed';
        $isConfirmed = $status === 'fixed' && $isChecked;
        $finding = addressFinding($review, $severity, ['file_path' => $file, 'line_number' => $line, 'body' => $body, ...($isChecked ? ['resolution_status' => $isConfirmed ? 'fixed' : 'untouched'] : [])]);
        addressPlanItem($run, "finding:{$finding->id}", [
            'severity' => $severity, 'file_path' => $file, 'line_number' => $line, 'summary' => strtok($body, "\n"), 'status' => $status, 'sha' => $status === 'fixed' ? $sha : null, 'created_at' => now()->subMinutes(15),
            'why' => $status === 'held' ? 'The test for failed exports still fails after 3 tries.' : null,
            'choice' => $name === 'zone' && $status === 'fixed' ? ['label' => 'ISO 8601 with the offset', 'reason' => 'Spreadsheets and scripts both read it', 'options' => [['label' => 'The date as the page shows it', 'description' => 'Easier to read, harder to sort']]] : null,
        ]);
    }

    $header = $statuses['header'] ?? 'fixed';
    $thread1 = PrTeammateReviewThread::factory()->create(['pr_url' => $url, 'repo' => 'acme/app', 'pr_number' => 214, 'author_login' => 'priya-shah', 'author_github_id' => 4243, 'file_path' => 'app/Exports/UsageCsv.php', 'line_number' => 12, 'is_resolved' => $header === 'fixed' && $isChecked, 'comments' => [['id' => 9001, 'author' => 'priya-shah', 'authorId' => 4243, 'body' => 'Use the shared header list here.', 'url' => null, 'createdAt' => now()->subMinutes(18)->toIso8601String()]]]);
    PrTeammateReview::factory()->create(['pr_url' => $url, 'repo' => 'acme/app', 'pr_number' => 214, 'author_login' => 'priya-shah', 'author_github_id' => 4243, 'state' => 'changes_requested', 'body' => null]);
    addressPlanItem($run, "thread:{$thread1->id}", ['kind' => ReviewAddressItem::KIND_TEAMMATE_THREAD, 'source' => 'teammate', 'author_login' => 'priya-shah', 'severity' => null, 'file_path' => 'app/Exports/UsageCsv.php', 'line_number' => 12, 'summary' => 'Use the shared header list here.', 'status' => $header, 'sha' => $header === 'fixed' ? $sha : null, ...($header === 'fixed' && $isChecked ? ['reply_body' => 'Fixed in b72d4f1: it uses the shared header list.', 'reply_status' => 'posted'] : [])]);

    if ($isChecked) {
        addressReview(214, ['verdict' => 'Approve', 'review_scope' => 'incremental', 'github_review_id' => 4402, 'submitted_at' => now()->subMinutes(4)]);
        changeReviewedPullRequest(['pull_request_requested_reviewers' => json_encode(['priya-shah'])]);
    }

    changeReviewedPullRequest(['ci_status' => 'passing', 'review_rounds' => 1]);

    return ['review' => $review, 'run' => $run];
}

/**
 * Questions of Yak about items of the review, the first with a drawing and a picture on each option.
 *
 * @param  array{review: PrReview, run: TaskRun}  $turn
 */
function askAboutReview(Thread $thread, array $turn, int $count): void
{
    Storage::fake('artifacts');
    URL::forceRootUrl('http://yak.test');
    $files = [];

    foreach (['totals' => 'Where the totals differ', 'with' => 'With archived teams', 'without' => 'Active teams only'] as $name => $caption) {
        Storage::disk('artifacts')->put("shared/{$name}.png", 'png');
        $files[$name] = [['artifactId' => Artifact::factory()->shared("{$name}.png")->create(['yak_task_id' => $thread->headTask()?->id])->public_id, 'caption' => $caption]];
    }

    $steps = [];

    foreach (array_slice([
        ['Archived teams', 'Should the export include archived teams?', 31, 'The totals match the invoice.', [['label' => 'Include them', 'description' => 'The totals match the invoice', 'recommended' => true, 'attachments' => $files['with']], ['label' => 'Leave them out', 'description' => 'The file matches the page', 'recommended' => false, 'attachments' => $files['without']]], ['attachments' => $files['totals']]],
        ['Access', 'Who may download an export?', 60, 'It is who may see the invoice today.', [['label' => 'Billing admins', 'description' => 'The same people as the invoices', 'recommended' => true], ['label' => 'Everyone in the team', 'description' => 'The same people as the usage page', 'recommended' => false]], []],
        ['Time range', 'How far back may an export go?', 72, 'Longer ranges time out.', [['label' => '12 months', 'description' => 'One file, under a minute', 'recommended' => true], ['label' => 'Everything', 'description' => 'Needs a queue', 'recommended' => false]], []],
    ], 0, $count) as $index => [$header, $question, $line, $reason, $options, $extra]) {
        $finding = addressFinding($turn['review'], 'should_fix', ['file_path' => 'app/Exports/UsageCsv.php', 'line_number' => $line, 'body' => $question, 'is_question' => true, 'resolution_status' => 'untouched']);
        addressPlanItem($turn['run'], "finding:{$finding->id}", ['severity' => 'should_fix', 'is_question' => true, 'file_path' => 'app/Exports/UsageCsv.php', 'line_number' => $line, 'summary' => $question, 'status' => 'asking']);
        $steps[] = addressQuestionStep('s' . ($index + 1), $header, $question, $options, ['findingId' => $finding->id, 'itemKey' => "finding:{$finding->id}", 'recommendation' => $reason, 'found' => $index === 0 ? 'The invoice counts archived teams, the usage page does not.' : null, ...$extra]);
    }

    ReviewQuestionCard::factory()->create(['thread_id' => $thread->id, 'task_run_id' => $turn['run']->id, 'state' => 'open', 'steps' => $steps]);
}

it('saves a pull request that nobody reviewed', function (): void {
    changeReviewedPullRequest(['ci_status' => 'passing']);

    saveReviewState($this->thread, 'not-reviewed', 'not_reviewed');
});

it('saves a first review while it runs', function (): void {
    YakTask::factory()->create(['mode' => TaskMode::Review, 'repo' => 'acme/app', 'pr_url' => 'https://github.com/acme/app/pull/214', 'status' => TaskStatus::Running, 'started_at' => now()->subMinutes(2)]);

    saveReviewState($this->thread, 'reviewing', 'reviewing');
});

it('saves a fix turn that runs beside an open question', function (): void {
    $turn = reviewWithFixTurn($this->thread, ['failed' => 'fixing', 'zone' => 'queued', 'header' => 'queued'], isRunning: true, isChecked: false);
    askAboutReview($this->thread, $turn, 1);

    saveReviewState($this->thread, 'fixing', 'fixing');
});

it('saves three questions, one with a drawing and pictures', function (): void {
    askAboutReview($this->thread, reviewWithFixTurn($this->thread), 3);

    saveReviewState($this->thread, 'questions', 'needs_you');
});

it('saves a fix that failed', function (): void {
    reviewWithFixTurn($this->thread, ['failed' => 'held']);
    changeReviewedPullRequest(['review_rounds' => 8, 'review_stopped_for' => 'rounds']);

    saveReviewState($this->thread, 'stuck', 'needs_you');
});

it('saves findings left at the round limit, with what Yak tried', function (): void {
    ['review' => $review, 'run' => $run] = reviewWithFixTurn($this->thread);
    $file = ['file_path' => 'app/Exports/UsageCsv.php', 'line_number' => 48];
    $first = addressFinding($review, 'must_fix', [...$file, 'body' => 'The export breaks when a name holds a line break.', 'resolution_status' => 'still_outstanding']);
    addressPlanItem($run, "finding:{$first->id}", ['status' => 'fixed', 'sha' => 'a41c9e2000000000000000000000000000000000', 'why' => 'Put quotes around the name.', 'review_answer' => 'A line break still starts a new row in the preview.', 'created_at' => now()->subMinutes(15)]);
    $second = addressFinding($review, 'must_fix', [...$file, 'body' => 'The export breaks when a name holds a line break.', 'resolution_status' => 'still_outstanding', 'repeats_finding_id' => $first->id]);
    addressPlanItem($run, "finding:{$second->id}", ['status' => 'fixed', 'sha' => '7be03d5000000000000000000000000000000000', 'why' => 'Removed line breaks before the export.', 'review_answer' => 'The last fix also changes the stored name.', 'created_at' => now()->subMinutes(3)]);
    $last = addressReview(214, ['review_scope' => 'incremental', 'github_review_id' => 4403, 'submitted_at' => now()->subMinute()]);
    addressFinding($last, 'must_fix', [...$file, 'body' => 'The export breaks when a name holds a line break.', 'repeats_finding_id' => $second->id]);
    addressFinding($last, 'should_fix', ['file_path' => 'tests/Feature/UsageCsvTest.php', 'line_number' => 12, 'body' => 'No test covers an empty export.']);
    changeReviewedPullRequest(['review_rounds' => 8, 'review_stopped_for' => 'rounds']);

    saveReviewState($this->thread, 'tried', 'needs_you');
});

it('saves a finding that two fixes did not solve, with nothing else left', function (): void {
    ['review' => $review, 'run' => $run] = reviewWithFixTurn($this->thread);
    $first = addressFinding($review, 'must_fix', ['line_number' => 48, 'body' => 'The export breaks when a name holds a line break.', 'resolution_status' => 'still_outstanding']);
    addressPlanItem($run, "finding:{$first->id}", ['status' => 'fixed', 'why' => 'Put quotes around the name.', 'review_answer' => 'A line break still starts a new row in the preview.', 'created_at' => now()->subMinutes(15)]);
    $second = TaskRun::factory()->create(['thread_id' => $this->thread->id, 'turn_state' => 'completed', 'started_at' => now()->subMinutes(5), 'finished_at' => now()->subMinutes(3)]);
    addressPlanItem($second, "finding:{$first->id}", ['status' => 'fixed', 'why' => 'Removed line breaks before the export.', 'review_answer' => 'The last fix also changes the stored name.', 'created_at' => now()->subMinutes(3)]);
    addressReview(214, ['review_scope' => 'incremental', 'github_review_id' => 4403, 'submitted_at' => now()->subMinute()]);
    changeReviewedPullRequest(['review_rounds' => 2, 'review_stopped_for' => 'returned']);

    saveReviewState($this->thread, 'your-call', 'needs_you');
});

it('saves a review that stopped at the usage limit halfway', function (): void {
    reviewWithFixTurn($this->thread, ['failed' => 'queued', 'zone' => 'queued', 'header' => 'queued'], isChecked: false);
    YakTask::factory()->create(['mode' => TaskMode::Review, 'repo' => 'acme/app', 'pr_url' => 'https://github.com/acme/app/pull/214', 'status' => TaskStatus::Failed, 'failure_kind' => ReviewFailureKind::UsageLimit, 'resets_at' => now()->addHours(2)]);

    saveReviewState($this->thread, 'paused', 'paused');
});

it('saves open items that Yak may not push', function (): void {
    $review = addressReview(214);
    addressFinding($review, 'must_fix', ['line_number' => 26, 'body' => '`UsageCsv` loads every row into memory.']);
    addressFinding($review, 'should_fix', ['line_number' => 44, 'body' => 'Dates in the file have no time zone.']);
    changeReviewedPullRequest(['ci_status' => 'passing', 'review_stopped_for' => 'person']);

    saveReviewState($this->thread, 'blocked', 'blocked');
});

it('saves a review with newer commits', function (): void {
    reviewWithFixTurn($this->thread);
    changeReviewedPullRequest(['pull_request_head_sha' => str_repeat('c', 40), 'pull_request_head_moved_at' => now()]);

    saveReviewState($this->thread, 'new-commits', 'unreviewed_commits');
});

it('saves a finished review that waits for a teammate', function (): void {
    reviewWithFixTurn($this->thread);

    saveReviewState($this->thread, 'reviewed', 'reviewed');
});

it('saves a pull request that is ready to merge', function (): void {
    reviewWithFixTurn($this->thread);
    PrTeammateReview::query()->update(['state' => 'approved']);
    changeReviewedPullRequest(['pull_request_requested_reviewers' => null]);

    saveReviewState($this->thread, 'ready', 'ready');
});

it('saves a finished review that needs an approval nobody was asked for', function (): void {
    reviewWithFixTurn($this->thread);
    User::factory()->withGitHub(4244, 'sam-lee')->create(['name' => 'Sam Lee', 'email' => 'sam@example.com']);
    PrTeammateReview::query()->delete();
    changeReviewedPullRequest(['pull_request_requested_reviewers' => null, 'pull_request_mergeable_state' => 'blocked', 'pull_request_review_decision' => 'review_required', 'pull_request_required_approvals' => 1]);

    saveReviewState($this->thread, 'approval', 'reviewed', [route('threads.pull-requests.show', $this->thread)]);
});

it('saves a reply to a teammate that a person has to post', function (): void {
    reviewWithFixTurn($this->thread, ['header' => 'wont_fix']);
    ReviewAddressItem::query()->where('source', 'teammate')->update(['reply_body' => 'The shared list has no usage columns, so this file keeps its own header.', 'reply_status' => 'ready', 'why' => 'The shared list has no usage columns.']);

    saveReviewState($this->thread, 'reply', 'reply');
});
