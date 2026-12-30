<?php

use App\Enums\ConnectionAccess;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Enums\ThreadSource;
use App\Enums\TurnState;
use App\Models\ClaudeAccount;
use App\Models\Connection;
use App\Models\DatasetLogin;
use App\Models\PrReview;
use App\Models\PrReviewCandidate;
use App\Models\PrReviewComment;
use App\Models\PrReviewCommentReaction;
use App\Models\Repository;
use App\Models\TaskLog;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\ConfigPullRequests;
use App\Services\Remote\RemoteRead;
use Illuminate\Support\Facades\Http;
use Tests\Support\SavedPage;

/*
 * The repository, PR review and prompt pages that the page tests (tests/Pages/repositories) open.
 * UPDATE_PAGE_FIXTURES=1 saves them again.
 */
beforeEach(function (): void {
    SavedPage::start();
    $this->jane = User::factory()->admin()->create(['name' => 'Jane Cooper', 'email' => 'jane@example.com']);
    $this->actingAs($this->jane);
    $this->repository = Repository::factory()->create(['slug' => 'acme/site', 'name' => 'Site', 'ci_system' => 'github_actions', 'sandbox_snapshot' => 'acme-site-v1', 'sandbox_base_version' => 6, 'test_command' => 'make test']);
    fakeYakFiles([]);
    $this->mock(ConfigPullRequests::class)->shouldReceive('openPullRequest')->andReturn(null);
});

/** One setup run that failed, one that is ready, and a research run with its thread. */
function seedRepositoryRuns(): array
{
    $ready = YakTask::factory()->create(['public_id' => 'r3adyk01', 'repo' => 'acme/site', 'mode' => TaskMode::Setup, 'external_id' => 'setup-ready', 'status' => TaskStatus::Success, 'created_at' => now()->subDays(2), 'num_turns' => 16, 'duration_ms' => 120000, 'result_summary' => 'The dev environment is set up.']);
    $thread = Thread::factory()->create(['public_id' => 'thread01', 'repo' => 'acme/site', 'source' => ThreadSource::RepositoryResearch, 'title' => 'Repository research for acme/site']);
    $research = YakTask::factory()->create(['public_id' => 'rsrch001', 'repo' => 'acme/site', 'mode' => TaskMode::Research, 'external_id' => 'risk-profile-abc', 'status' => TaskStatus::Success, 'thread_id' => $thread->id, 'created_at' => now()->subDay()]);
    $failed = YakTask::factory()->create(['public_id' => 'fa11ed01', 'repo' => 'acme/site', 'mode' => TaskMode::Setup, 'external_id' => 'setup-failed', 'status' => TaskStatus::Failed, 'created_at' => now(), 'error_log' => 'port 8000 never answered within 90 seconds']);
    TaskLog::create(['yak_task_id' => $failed->id, 'level' => 'info', 'message' => 'Starting the app']);

    return [$ready, $research, $failed];
}

it('saves the repository list and the add repository page', function (): void {
    Repository::factory()->create(['slug' => 'acme/api', 'name' => 'Api', 'ci_system' => 'drone', 'pr_review_enabled' => true]);
    YakTask::factory()->create(['repo' => 'acme/site', 'status' => TaskStatus::Success]);

    $this->jane->update(['github_login' => 'jane-cooper']);
    foreach ([['Back to you thread', ['pull_request_reviews' => ['jane-cooper' => ['state' => 'commented', 'commitSha' => 'head1']]]], ['Not reviewed thread', ['pull_request_mergeable_state' => 'dirty']], ['With Yak thread', []], ['Approved thread', ['pull_request_reviews' => ['jane-cooper' => ['state' => 'approved', 'commitSha' => 'head1']]]]] as $index => [$title, $pullRequest]) {
        $thread = Thread::factory()->create(['public_id' => 'revq000' . ($index + 1), 'created_by_user_id' => $this->jane->id, 'title' => $title]);
        ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/site', 'pull_request_state' => 'open', 'pull_request_number' => 7 + $index, 'pull_request_url' => 'https://github.com/acme/site/pull/' . (7 + $index), 'pull_request_opened_at' => now()->subDay(), 'pull_request_head_sha' => 'head1', ...$pullRequest]);

        if ($title === 'With Yak thread') {
            TaskRun::factory()->create(['yak_task_id' => YakTask::factory()->create(['thread_id' => $thread->id])->id, 'thread_id' => $thread->id, 'turn_state' => TurnState::Running]);
        }
    }

    $this->jane->forceFill(['is_admin' => true])->save();

    SavedPage::matches('repositories/index', $this->get(route('repos')), ['/threads/list' => route('threads.list', ['filter' => 'review'])]);
});

it('saves the add repositories page and the setup progress page', function (): void {
    config(['yak.channels.github.installation_id' => 42]);
    $repo = fn (int $id, string $name, ?string $pushedAt, array $extra = []): array => ['id' => $id, 'full_name' => "acme/{$name}", 'name' => $name, 'description' => "The {$name} service", 'default_branch' => 'main', 'clone_url' => "https://github.com/acme/{$name}.git", 'pushed_at' => $pushedAt, 'private' => true, 'language' => 'PHP', 'archived' => false, 'permission' => 'admin', ...$extra];
    $this->jane->forceFill(['github_id' => 101, 'github_login' => 'jane-cooper', 'github_linked_at' => now(), 'github_access_token' => 'token'])->save();
    RemoteRead::put("github-person-accounts:42:{$this->jane->id}:101", ['readAt' => now()->toIso8601String(), 'accounts' => [
        ['login' => 'acme', 'isPersonal' => false, 'state' => 'connected', 'url' => null],
        ['login' => 'jane-cooper', 'isPersonal' => true, 'state' => 'none', 'url' => 'https://github.com/apps/yak-acme/installations/new/permissions?suggested_target_id=101'],
    ], 'repositories' => [
        $repo(11, 'widgets', '2026-02-27T10:00:00Z'),
        $repo(12, 'gadgets', '2026-02-20T10:00:00Z', ['language' => 'TypeScript', 'private' => false]),
        $repo(13, 'sprockets', '2026-01-05T10:00:00Z'),
        $repo(14, 'legacy-tools', '2024-03-05T10:00:00Z', ['language' => 'Ruby']),
        $repo(15, 'frozen-docs', '2025-12-01T10:00:00Z', ['archived' => true]),
        $repo(1, 'site', '2026-02-27T10:00:00Z'),
    ]]);
    $this->repository->update(['github_full_name' => 'acme/site']);

    SavedPage::matches('repositories/create', primedRepositoryGet(route('repos.create')));

    config(['yak.channels.github.installation_id' => 0]);
    SavedPage::matches('repositories/create-unreachable', primedRepositoryGet(route('repos.create')));

    $running = Repository::factory()->create(['slug' => 'acme/widgets', 'name' => 'widgets', 'setup_status' => 'running', 'pr_review_enabled' => true]);
    $runningTask = YakTask::factory()->create(['repo' => 'acme/widgets', 'mode' => TaskMode::Setup, 'status' => TaskStatus::Running, 'external_id' => 'setup-widgets']);
    TaskLog::create(['yak_task_id' => $runningTask->id, 'level' => 'info', 'message' => 'Installing composer packages']);
    $running->update(['setup_task_id' => $runningTask->id]);
    Repository::factory()->create(['slug' => 'acme/gadgets', 'name' => 'gadgets', 'setup_status' => 'ready', 'pr_review_enabled' => false]);
    Repository::factory()->create(['slug' => 'acme/sprockets', 'name' => 'sprockets', 'setup_status' => 'pending', 'pr_review_enabled' => true]);
    $failed = Repository::factory()->create(['slug' => 'acme/legacy-tools', 'name' => 'legacy-tools', 'setup_status' => 'failed']);
    $failedTask = YakTask::factory()->create(['repo' => 'acme/legacy-tools', 'mode' => TaskMode::Setup, 'status' => TaskStatus::Failed, 'external_id' => 'setup-legacy', 'error_log' => 'The clone failed: repository not found']);
    $failed->update(['setup_task_id' => $failedTask->id]);

    SavedPage::matches('repositories/adding', $this->get(route('repos.adding', ['ids' => ['acme/widgets', 'acme/gadgets', 'acme/sprockets', 'acme/legacy-tools']])));
});

it('saves the auto-approval page', function (): void {
    configureFakeGitHubApp();
    Http::fake(gitHubTokenFake() + [
        'api.github.com/repos/*/rules/branches/*' => Http::response([]),
        'api.github.com/repos/*/branches/*' => Http::response(['protection' => ['enabled' => false]]),
        'api.github.com/repos/*/pulls*' => Http::response([]),
    ]);

    SavedPage::matches('repositories/approvals', primedRepositoryGet(route('repos.approvals.show', $this->repository)));
});

it('saves the runs of a repository, each with another run open', function (): void {
    [$ready, $research, $failed] = seedRepositoryRuns();
    $running = YakTask::factory()->create(['public_id' => 'r3nn1ng1', 'repo' => 'acme/site', 'mode' => TaskMode::Setup, 'status' => TaskStatus::Running, 'created_at' => now()->addMinute()]);
    TaskLog::create(['yak_task_id' => $running->id, 'level' => 'info', 'message' => 'Installing composer packages']);
    $this->repository->update(['setup_task_id' => $running->id, 'setup_status' => 'running']);

    SavedPage::matches('repositories/runs/running', primedRepositoryGet(route('repos.runs.show', [$this->repository, $running])), ["/repos/acme/site/runs/{$running->public_id}/log"]);
    $this->repository->update(['setup_task_id' => null, 'setup_status' => 'ready']);
    $running->delete();

    SavedPage::matches('repositories/runs/failed', primedRepositoryGet(route('repos.runs.index', $this->repository)), ["/repos/acme/site/runs/{$failed->public_id}/log"]);
    SavedPage::matches('repositories/runs/ready', primedRepositoryGet(route('repos.runs.show', [$this->repository, $ready])));
    SavedPage::matches('repositories/runs/research', primedRepositoryGet(route('repos.runs.show', [$this->repository, $research])));
});

it('saves every section of the repository settings', function (): void {
    ClaudeAccount::factory()->system()->default()->create(['name' => 'Yak Acme', 'validated_at' => now()]);

    SavedPage::matches('repositories/settings/general', primedRepositoryGet(route('repos.edit', $this->repository)));
    SavedPage::matches('repositories/settings/review', primedRepositoryGet(route('repos.settings.show', [$this->repository, 'review'])));
    SavedPage::matches('repositories/settings/previews', primedRepositoryGet(route('repos.settings.show', [$this->repository, 'previews'])));
    SavedPage::matches('repositories/settings/sandbox', primedRepositoryGet(route('repos.settings.show', [$this->repository, 'sandbox'])));
    SavedPage::matches('repositories/settings/accounts', primedRepositoryGet(route('repos.settings.show', [$this->repository, 'accounts'])));
    SavedPage::matches('repositories/settings/danger', primedRepositoryGet(route('repos.settings.show', [$this->repository, 'danger'])));
});

it('saves the dataset section, waiting for approval and without a dataset', function (): void {
    SavedPage::matches('repositories/settings/dataset-none', primedRepositoryGet(route('repos.settings.show', [$this->repository, 'dataset'])));

    DatasetLogin::factory()->create(['name' => 'STORE_USERNAME']);
    fakeYakFiles(['config.yml' => "version: 1\ndata:\n  name: Test database\n  mount_path: /data/database\n  command: .yak/data.sh\n  secrets: [STORE_USERNAME, STORE_PASSWORD]\n  size_gb: 900\n"]);

    SavedPage::matches('repositories/settings/dataset', primedRepositoryGet(route('repos.settings.show', [$this->repository, 'dataset'])));
});

it('saves General with the settings that .yak files supply', function (): void {
    $this->repository->update(['description' => 'From the database', 'agent_instructions' => 'Database rules', 'public_site_url' => 'https://db.example.test']);
    fakeYakFiles([
        'config.yml' => "version: 1\ndescription: From the file\nwalkthrough:\n  public_site_url: https://file.example.test\n",
        'AGENTS.md' => "# File rules\n",
    ]);

    SavedPage::matches('repositories/settings/general-from-files', primedRepositoryGet(route('repos.edit', $this->repository)));
});

it('saves the PR review pages', function (): void {
    $api = seedReviewRun(['status' => TaskStatus::Success, 'created_at' => now()->subDay()], 7, 'acme/api');
    $review = PrReview::factory()->create(['yak_task_id' => $api->id, 'repo' => 'acme/api', 'pr_number' => 7, 'review_scope' => 'full']);
    $site = seedReviewRun(['status' => TaskStatus::Success, 'created_at' => now()], 9, 'acme/site');
    $siteReview = PrReview::factory()->create(['yak_task_id' => $site->id, 'repo' => 'acme/site', 'pr_number' => 9, 'review_scope' => 'incremental']);
    $comments = [
        PrReviewComment::factory()->create(['pr_review_id' => $review->id, 'severity' => 'must_fix', 'category' => 'Tests', 'file_path' => 'app/Billing/RefundService.php', 'line_number' => 41, 'thumbs_up' => 2]),
        PrReviewComment::factory()->create(['pr_review_id' => $review->id, 'severity' => 'should_fix', 'category' => 'Performance', 'file_path' => 'app/Billing/RefundService.php', 'line_number' => 88, 'thumbs_down' => 1]),
        PrReviewComment::factory()->create(['pr_review_id' => $siteReview->id, 'severity' => 'consider', 'category' => 'Simplicity', 'file_path' => 'resources/js/components/very/deeply/nested/folders/for/a/component/with/a/long/name/BillingSummaryTable.tsx', 'line_number' => 12]),
    ];
    PrReviewCommentReaction::factory()->create(['pr_review_comment_id' => $comments[0]->id, 'github_user_login' => 'sam-lee', 'content' => '+1']);
    PrReviewCommentReaction::factory()->create(['pr_review_comment_id' => $comments[0]->id, 'github_user_login' => 'priya-shah', 'content' => '+1']);
    PrReviewCommentReaction::factory()->create(['pr_review_comment_id' => $comments[1]->id, 'github_user_login' => 'sam-lee', 'content' => '-1']);
    seedReviewRun(['status' => TaskStatus::Running, 'started_at' => now()], 11, 'acme/api');

    SavedPage::matches('pr-reviews/index', $this->get(route('pr-reviews')));
    SavedPage::matches('pr-reviews/by-reviewer', $this->get(route('pr-reviews', ['tab' => 'by_reviewer'])));
});

it('saves a pull request with a failed run, findings and a finished deep review', function (): void {
    $oldest = seedReviewRun(['public_id' => 'rvwa0001', 'status' => TaskStatus::Success, 'created_at' => now()->subDays(3), 'started_at' => now()->subDays(3), 'num_turns' => 21, 'cost_usd' => 0.57, 'duration_ms' => 120000], 482, 'acme/widgets');
    PrReview::factory()->create(['yak_task_id' => $oldest->id, 'repo' => 'acme/widgets', 'pr_number' => 482, 'summary' => 'An older pass.']);
    $middle = seedReviewRun(['public_id' => 'rvwb0002', 'status' => TaskStatus::Success, 'created_at' => now()->subDays(2), 'started_at' => now()->subDays(2), 'num_turns' => 24, 'cost_usd' => 0.64, 'duration_ms' => 125000], 482, 'acme/widgets');
    $review = PrReview::factory()->create(['yak_task_id' => $middle->id, 'repo' => 'acme/widgets', 'pr_number' => 482, 'summary' => 'The move is consistent.']);
    PrReviewComment::factory()->create(['pr_review_id' => $review->id, 'severity' => 'should_fix', 'category' => 'Tests', 'file_path' => 'app/Models/Subscription.php', 'line_number' => 189, 'body' => 'No test covers a negotiated price. The case this change exists for is missing.']);
    PrReviewComment::factory()->create(['pr_review_id' => $review->id, 'severity' => 'consider', 'category' => 'Simplicity', 'file_path' => 'resources/js/components/very/deeply/nested/folders/for/a/component/with/a/long/name/BillingSummaryTable.tsx', 'line_number' => 12, 'body' => 'This table repeats the header of the invoice list.']);
    $failed = seedReviewRun(['public_id' => 'rvwc0003', 'status' => TaskStatus::Failed, 'created_at' => now()->subDay(), 'started_at' => now()->subDay(), 'error_log' => 'GitHub returned 404 for the pull request diff.', 'num_turns' => 3, 'cost_usd' => 0.02, 'duration_ms' => 20000], 482, 'acme/widgets');
    TaskLog::create(['yak_task_id' => $failed->id, 'level' => 'info', 'message' => 'Reading the diff']);
    TaskLog::create(['yak_task_id' => $middle->id, 'level' => 'info', 'message' => 'Reading the middle diff']);
    seedPipelineRun('finished', ['body' => 'This sorts bills by due date.'], 'rvwd0004');

    SavedPage::matches('pr-reviews/for-pr', $this->get('/pr-reviews/for/acme/widgets/482'), array_map(fn (string $id): string => "/pr-reviews/for/acme/widgets/482/runs/{$id}/log", ['rvwa0001', 'rvwb0002', 'rvwc0003', 'rvwd0004']));
});

it('saves a pull request with a first review only and one with specialists at work', function (): void {
    seedPipelineRun('first-only');
    SavedPage::matches('pr-reviews/for-pr-first-only', $this->get('/pr-reviews/for/acme/widgets/482'));

    PrReview::query()->delete();
    YakTask::query()->delete();
    seedPipelineRun('specialists');
    SavedPage::matches('pr-reviews/for-pr-specialists', $this->get('/pr-reviews/for/acme/widgets/482'));
});

it('saves a pull request that has no run', function (): void {
    SavedPage::matches('pr-reviews/for-pr-empty', $this->get('/pr-reviews/for/acme/widgets/483'));
});

it('saves the prompt editor', function (): void {
    SavedPage::matches('prompts/index', $this->get(route('prompts.show', 'tasks-risk-profile')));
});

/**
 * @return array<string, mixed>
 */
function pipelineGraphAgent(string $name, int $run, string $state, int $steps = 24): array
{
    return [
        'id' => "tool-{$name}-{$run}", 'name' => $name, 'run' => $run, 'state' => $state, 'steps' => $steps, 'step_limit' => 50, 'tool_uses' => 3,
        'started_at' => now()->subMinutes(10)->toIso8601String(),
        'finished_at' => $state === 'running' ? null : now()->subMinutes(5)->subSeconds($steps)->toIso8601String(),
    ];
}

/**
 * @param  list<?string>  $outcomes
 * @return list<array<string, mixed>>
 */
function pipelineGraphRows(array $outcomes): array
{
    $claims = ['A webhook retry refunds the order twice.', 'Any signed-in user can download the finance export.', 'The invoice list runs one customer query per row.', 'The refund total ignores partial refunds already issued.', 'The retry loop never stops when the provider keeps timing out.'];
    $rows = [];

    foreach (array_values($outcomes) as $index => $outcome) {
        $rows[] = ['n' => $index + 1, 'severity' => $index === 0 ? 'must_fix' : 'should_fix', 'file' => 'app/Billing/RefundService.php', 'line' => 40 + $index, 'claim' => $claims[$index], 'outcome' => $outcome];
    }

    return $rows;
}

/**
 * Seeds the newest review run of acme/widgets #482 in the given state of the review pipeline.
 *
 * @param  array<string, mixed>  $context
 */
function seedPipelineRun(string $scenario, array $context = [], ?string $publicId = null): YakTask
{
    $isLive = $scenario === 'specialists';
    $task = seedReviewRun([
        ...($publicId === null ? [] : ['public_id' => $publicId]),
        'status' => $isLive ? TaskStatus::Running : TaskStatus::Success,
        'started_at' => now()->subMinutes(20),
        'context' => json_encode(['pr_number' => 482, 'head_sha' => 'abc1234def', 'author' => 'sam-lee', 'review_scope' => 'full', 'review_check_run_id' => 77, 'review_check_completed' => ! $isLive, ...$context]),
    ], 482, 'acme/widgets');

    $first = ['model' => 'opus', 'started_at' => now()->subMinutes(20)->toIso8601String(), 'finished_at' => now()->subMinutes(18)->toIso8601String(), 'steps' => 27, 'cost_usd' => 1.12];
    $attributes = ['yak_task_id' => $task->id, 'repo' => 'acme/widgets', 'pr_number' => 482, 'risk_assessment' => ['event' => 'REQUEST_CHANGES', 'mode' => 'enforce', 'reasons' => []]];

    if ($scenario === 'first-only') {
        PrReview::factory()->create([...$attributes, 'risk_assessment' => ['event' => 'APPROVE', 'mode' => 'enforce', 'reasons' => []], 'pipeline' => [
            'first' => $first,
            'decision' => ['ran' => false, 'skip' => 'no_trigger', 'reasons' => [], 'changed_lines' => 38, 'large_change_lines' => 400],
            'posted_first_at' => now()->subMinutes(18)->addSeconds(3)->toIso8601String(),
        ]]);

        return $task;
    }

    $plan = [
        'should_run' => true,
        'reasons' => [['code' => 'risk', 'text' => 'the change touches billing']],
        'is_critical' => true,
        'specialists' => [
            ['name' => 'logic', 'model' => 'fable', 'runs' => 3, 'file_orders' => []],
            ['name' => 'security', 'model' => 'fable', 'runs' => 2, 'file_orders' => []],
            ['name' => 'tests', 'model' => 'sonnet', 'runs' => 1, 'file_orders' => []],
            ['name' => 'performance', 'model' => 'opus', 'runs' => 1, 'file_orders' => []],
        ],
        'optional_specialists' => [['name' => 'compatibility', 'model' => 'opus']],
        'status' => $isLive ? 'running' : 'done',
        'failure' => null,
        'fast' => ['decision' => ['event' => 'REQUEST_CHANGES']],
        'tally' => ['blocking' => 1, 'should_fix' => 2, 'questions' => 0, 'nits' => 0],
    ];
    $deep = [
        'state' => $isLive ? 'running' : 'done',
        'started_at' => now()->subMinutes(17)->toIso8601String(), 'finished_at' => $isLive ? null : now()->subMinute()->toIso8601String(),
        'failure' => null, 'cost_usd' => $isLive ? 2.3 : 7.92,
        'lead' => ['model' => 'opus', 'steps' => $isLive ? 9 : 58, 'step_limit' => 300],
        'agents' => [
            pipelineGraphAgent('logic', 1, 'done', 38), pipelineGraphAgent('logic', 2, 'done', 41), pipelineGraphAgent('logic', 3, 'done', 46),
            pipelineGraphAgent('security', 1, 'done', 29), pipelineGraphAgent('security', 2, 'done', 44),
            pipelineGraphAgent('tests', 1, 'done', 22), pipelineGraphAgent('performance', 1, 'done', 24),
        ],
        'merge' => ['state' => 'done', 'candidates' => 5],
        'prove' => ['state' => 'running', 'total' => 5, 'current' => null, 'candidates' => []],
    ];

    if ($isLive) {
        $deep['agents'] = [
            pipelineGraphAgent('logic', 1, 'done', 38), pipelineGraphAgent('logic', 2, 'done', 41), pipelineGraphAgent('logic', 3, 'running', 33),
            pipelineGraphAgent('security', 1, 'done', 29), pipelineGraphAgent('security', 2, 'running', 40),
            pipelineGraphAgent('tests', 1, 'done', 22),
        ];
        $deep['merge'] = ['state' => 'waiting', 'candidates' => null];
        $deep['prove'] = ['state' => 'waiting', 'total' => null, 'current' => null, 'candidates' => []];
    }

    $review = PrReview::factory()->create([...$attributes, 'deep_review' => $plan, 'pipeline' => [
        'first' => $first,
        'decision' => ['ran' => true, 'skip' => '', 'reasons' => ['the first review found a problem that blocks the merge', 'the change is large (612 lines)'], 'changed_lines' => 612, 'large_change_lines' => 400],
        'posted_first_at' => now()->subMinutes(18)->addSeconds(3)->toIso8601String(),
        'deep' => $deep,
    ]]);

    if ($scenario === 'finished') {
        foreach (pipelineGraphRows(['reproduced', 'reproduced', 'traced', 'refuted', 'unproven']) as $row) {
            PrReviewCandidate::factory()->create(['pr_review_id' => $review->id, 'raised_by' => ['logic#1'], 'severity' => $row['severity'], 'file_path' => $row['file'], 'line_number' => $row['line'], 'claim' => $row['claim'], 'outcome' => $row['outcome']]);
        }
    }

    return $task;
}

it('saves the repository list and General of a public repository, with the connections that are active', function (): void {
    $public = Repository::factory()->public()->create(['slug' => 'acme/cli', 'name' => 'Cli']);
    Connection::factory()->create(['name' => 'Acme Tracker', 'is_active' => true]);
    Connection::factory()->create(['name' => 'Acme Errors', 'is_active' => true]);
    Connection::factory()->create(['name' => 'Acme Retired', 'is_active' => false]);
    ClaudeAccount::factory()->system()->default()->create(['name' => 'Yak Acme', 'validated_at' => now()]);

    $this->get(route('repos'))->assertInertia(fn ($page) => $page->where('repositories', fn ($rows) => collect($rows)->mapWithKeys(fn (array $row): array => [$row['slug'] => $row['isPublic']])->all() === ['acme/cli' => true, 'acme/site' => false]));
    SavedPage::matches('repositories/index-public', $this->get(route('repos')), ['/threads/list' => route('threads.list', ['filter' => 'review'])]);

    $general = primedRepositoryGet(route('repos.edit', $public));
    $general->assertInertia(fn ($page) => $page->where('header.isPublic', true)->where('publicLimits', ['repo' => 'acme/cli', 'activeConnections' => ['Acme Errors', 'Acme Tracker'], 'hasHiddenConnections' => false]));
    SavedPage::matches('repositories/settings/general-public', $general);
});

it('says nothing about limits on General of a private repository and flags an unknown visibility', function (): void {
    primedRepositoryGet(route('repos.edit', $this->repository))->assertInertia(fn ($page) => $page->where('header.isPublic', false)->where('publicLimits', null));

    $unknown = Repository::factory()->unknownVisibility()->create(['slug' => 'acme/new']);
    primedRepositoryGet(route('repos.edit', $unknown))->assertInertia(fn ($page) => $page->where('header.isPublic', true)->where('header.isVisibilityUnknown', true)->where('publicLimits.activeConnections', [])->where('publicLimits.hasHiddenConnections', false));
});

it('names only the connections that the viewer may use, and says so when others are off', function (): void {
    $public = Repository::factory()->public()->create(['slug' => 'acme/cli']);
    Connection::factory()->create(['name' => 'Acme Tracker', 'is_active' => true]);
    $restricted = Connection::factory()->create(['name' => 'Acme Secret', 'is_active' => true, 'access' => ConnectionAccess::Chosen]);

    primedRepositoryGet(route('repos.edit', $public))->assertInertia(fn ($page) => $page->where('publicLimits.activeConnections', ['Acme Tracker'])->where('publicLimits.hasHiddenConnections', true));

    $restricted->users()->attach($this->jane->id);
    primedRepositoryGet(route('repos.edit', $public))->assertInertia(fn ($page) => $page->where('publicLimits.activeConnections', ['Acme Secret', 'Acme Tracker'])->where('publicLimits.hasHiddenConnections', false));

    $restricted->users()->detach($this->jane->id);
    Connection::query()->where('name', 'Acme Tracker')->update(['is_active' => false]);
    primedRepositoryGet(route('repos.edit', $public))->assertInertia(fn ($page) => $page->where('publicLimits.activeConnections', [])->where('publicLimits.hasHiddenConnections', true));
});
