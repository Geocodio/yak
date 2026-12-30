<?php

use App\Enums\RunnerState;
use App\Enums\StackThreadMessageKind;
use App\Enums\TaskMode;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadSandboxState;
use App\Enums\TurnState;
use App\Models\BranchDeployment;
use App\Models\ClaudeAccount;
use App\Models\PrReview;
use App\Models\Repository;
use App\Models\StackThreadMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadDiff;
use App\Models\ThreadRepository;
use App\Models\ThreadShare;
use App\Models\User;
use App\Models\YakTask;
use App\Services\DocsSearch;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeSandboxManager;
use Illuminate\Support\Facades\Process;
use Tests\Support\SavedPage;

/*
 * The pages around the app shell that the page tests in tests/Pages/shell open: home, the thread list, the thread log, and
 * one page of each area that registers actions in the command palette. UPDATE_PAGE_FIXTURES=1 saves them again.
 */
beforeEach(function (): void {
    SavedPage::start();
    $this->jane = User::factory()->create(['name' => 'Jane Cooper', 'email' => 'jane@example.com']);
});

/** A repository and a usable account: the person can start threads. */
function readyToStart(User $user): Repository
{
    $repository = Repository::factory()->create(['slug' => 'acme/app', 'name' => 'app', 'is_default' => true]);
    ClaudeAccount::factory()->default()->create(['owner_user_id' => $user->id, 'validated_at' => now()]);

    return $repository;
}

it('saves home with the setup checklist', function (): void {
    $this->actingAs($this->jane);

    SavedPage::matches('home/checklist', $this->get('/'));
});

it('saves home for somebody new who has not connected GitHub', function (): void {
    config(['services.github.client_id' => 'client']);
    askGitHubWhoOpensRepositories();
    readyToStart($this->jane);
    $this->actingAs($this->jane);

    SavedPage::matches('home/connect', $this->get('/'));
});

it('saves home with the start screen', function (): void {
    readyToStart($this->jane);
    $this->actingAs($this->jane);

    SavedPage::matches('home/start', $this->get('/'));
});

it('saves the new thread page without an account', function (): void {
    Repository::factory()->create(['slug' => 'acme/app', 'name' => 'app', 'is_default' => true]);
    $this->actingAs($this->jane);

    SavedPage::matches('threads/new-not-ready', $this->get(route('threads.new')));
});

it('saves the new thread page next to a full thread list', function (): void {
    readyToStart($this->jane);
    $priya = User::factory()->create(['name' => 'Priya Shah', 'email' => 'priya@example.com', 'avatar_url' => 'data:image/gif;base64,R0lGODlhAQABAAAAACH5BAEKAAEALAAAAAABAAEAAAICTAEAOw==']);
    $sam = User::factory()->create(['name' => 'Sam Lee', 'email' => 'sam@example.com']);

    $unread = Thread::factory()->create(['public_id' => 'unread01', 'created_by_user_id' => $this->jane->id, 'title' => 'Fix the cache', 'repo' => 'acme/app', 'last_activity_at' => now()->subHour()]);
    TaskRun::factory()->create(['yak_task_id' => YakTask::factory()->create(['thread_id' => $unread->id])->id, 'thread_id' => $unread->id, 'turn_state' => TurnState::Completed, 'finished_at' => now()->subHour()]);

    $alone = Thread::factory()->private($this->jane)->create(['public_id' => 'alone01', 'created_by_user_id' => $this->jane->id, 'title' => 'Alone thread', 'repo' => 'acme/app', 'last_activity_at' => now()->subHours(2)]);
    $shared = Thread::factory()->private($this->jane)->create(['public_id' => 'shared01', 'created_by_user_id' => $this->jane->id, 'title' => 'Shared thread', 'repo' => 'acme/app', 'last_activity_at' => now()->subHours(3)]);
    ThreadShare::factory()->create(['thread_id' => $shared->id, 'user_id' => $priya->id]);

    $parent = Thread::factory()->create(['public_id' => 'parent01', 'created_by_user_id' => $this->jane->id, 'title' => 'Parent work', 'repo' => 'acme/app', 'last_activity_at' => now()->subHours(4)]);
    Thread::factory()->child($parent)->create(['public_id' => 'child001', 'created_by_user_id' => $this->jane->id, 'title' => 'Child work', 'last_activity_at' => now()->subHours(4)]);

    Thread::factory()->create(['public_id' => 'blocked1', 'created_by_user_id' => $this->jane->id, 'title' => 'Blocked work', 'repo' => 'acme/app', 'blocked_reason' => ThreadBlockReason::AccountExpired, 'last_activity_at' => now()->subHours(5)]);
    Thread::factory()->create(['public_id' => 'slack001', 'created_by_user_id' => $this->jane->id, 'title' => 'Slack request', 'source' => 'slack', 'repo' => 'acme/app', 'last_activity_at' => now()->subHours(6)]);
    Thread::factory()->create(['public_id' => 'linear01', 'created_by_user_id' => $this->jane->id, 'title' => 'Linear ticket', 'source' => 'linear', 'repo' => 'acme/app', 'last_activity_at' => now()->subHours(7)]);

    Thread::factory()->create(['public_id' => 'team0001', 'created_by_user_id' => $priya->id, 'title' => 'Teammate work', 'repo' => 'acme/app', 'last_activity_at' => now()->subHours(8)]);
    Thread::factory()->create(['public_id' => 'team0002', 'created_by_user_id' => null, 'source' => 'slack', 'starter_name' => 'Sam Lee', 'title' => 'Started by Sam', 'repo' => 'acme/app', 'last_activity_at' => now()->subHours(9)]);
    $this->actingAs($this->jane);

    SavedPage::matches('threads/new', $this->get(route('threads.new')), [route('threads.list', ['filter' => 'everyone'])]);
});

it('saves the thread log with threads of several sources', function (): void {
    $running = Thread::factory()->create(['public_id' => 'sentry01', 'title' => 'Sentry thread', 'source' => 'sentry', 'repo' => 'acme/api', 'last_activity_at' => now()->subHour()]);
    YakTask::factory()->running()->create(['thread_id' => $running->id]);
    Thread::factory()->create(['public_id' => 'linear01', 'title' => 'Linear thread', 'source' => 'linear', 'source_reference' => 'ENG-7', 'repo' => 'acme/app', 'last_activity_at' => now()]);
    Thread::factory()->create(['public_id' => 'longname', 'title' => str_repeat('A very long thread title ', 10), 'repo' => 'acme/site', 'last_activity_at' => now()->subHours(2)]);
    Thread::factory()->private(User::factory()->create(['name' => 'Priya Shah']))->create(['title' => 'Priya private thread']);
    Thread::factory()->count(50)->create(['repo' => 'acme/site', 'last_activity_at' => now()->subDays(2)]);
    $this->actingAs($this->jane);

    SavedPage::matches('threads/log', $this->get(route('threads.log')));
});

it('saves the empty thread log', function (): void {
    $this->actingAs($this->jane);

    SavedPage::matches('threads/log-empty', $this->get(route('threads.log')));
});

it('saves a thread with a failed sub-thread, changes and a preview', function (): void {
    $thread = Thread::factory()->private($this->jane)->create([
        'public_id' => 'thread01', 'created_by_user_id' => $this->jane->id, 'title' => 'Fix the login redirect', 'repo' => 'acme/app', 'branch' => 'yak/login',
        'sandbox_state' => ThreadSandboxState::Running, 'runner_state' => RunnerState::Idle, 'preview_hostname' => 'login.yak.example.com',
    ]);
    config(['yak.deployments.hostname_suffix' => 'yak.example.com']);
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/app']);
    YakTask::factory()->create(['thread_id' => $thread->id, 'description' => 'Fix the login redirect', 'repo' => 'acme/app']);
    ThreadDiff::factory()->for($thread)->withFiles(2)->create();
    $child = Thread::factory()->child($thread)->create(['public_id' => 'builder1', 'name' => 'builder', 'title' => 'Build the client']);
    StackThreadMessage::factory()->create([
        'root_thread_id' => $thread->id, 'from_thread_id' => $child->id, 'to_thread_id' => $thread->id,
        'kind' => StackThreadMessageKind::Failure, 'text' => 'Sub-thread builder failed before finishing.', 'delivered_at' => now(),
    ]);
    $sandboxes = new FakeSandboxManager;
    app()->instance(SandboxManager::class, $sandboxes);
    $sandboxes->queueExecResult(Process::result("f\t3\talpha.txt\0f\t3\tbeta.md\0"));
    $this->actingAs($this->jane);

    SavedPage::thread('thread/shell-stack', $thread, [route('threads.files.tree', $thread) . '?' . http_build_query(['scope' => 'repo', 'path' => ''])]);
});

it('saves the repositories page with running previews', function (): void {
    $repository = Repository::factory()->create(['slug' => 'acme/app', 'name' => 'app']);
    BranchDeployment::factory()->running()->count(3)->create(['repository_id' => $repository->id]);
    $this->actingAs($this->jane);
    $this->jane->forceFill(['is_admin' => true])->save();

    SavedPage::matches('shell/repositories', $this->get(route('repos')));
});

it('saves a repository page', function (): void {
    $repository = Repository::factory()->create(['slug' => 'acme/site', 'name' => 'site', 'pr_review_enabled' => true]);
    $this->actingAs($this->jane);

    SavedPage::matches('shell/repository', primedRepositoryGet(route('repos.settings.show', [$repository, 'danger'])));
});

it('saves the sandbox settings of a repository with a failed setup run', function (): void {
    $repository = Repository::factory()->create(['slug' => 'acme/api', 'name' => 'api']);
    YakTask::factory()->failed()->create(['repo' => $repository->slug, 'mode' => TaskMode::Setup, 'external_id' => 'setup-row-link']);
    $this->actingAs(User::factory()->create(['name' => 'Priya Shah', 'is_admin' => true]));

    SavedPage::matches('shell/repository-sandbox', primedRepositoryGet(route('repos.settings.show', ['repository' => $repository, 'section' => 'sandbox'])));
});

it('saves a reviewed pull request', function (): void {
    $review = PrReview::factory()->create(['repo' => 'acme/site', 'pr_number' => 12]);
    $this->actingAs($this->jane);

    SavedPage::matches('shell/pr-review', $this->get(route('pr-reviews.for-pr', ['repoSlug' => $review->repo, 'prNumber' => $review->pr_number])));
});

it('saves a deployment', function (): void {
    $deployment = BranchDeployment::factory()->running()->create(['repository_id' => Repository::factory()->create(['slug' => 'acme/site'])->id]);
    $this->actingAs($this->jane);

    SavedPage::matches('shell/deployment', $this->get(route('deployments.show', $deployment)));
});

it('saves the SSH keys page', function (): void {
    $this->actingAs($this->jane);

    SavedPage::matches('shell/ssh-keys', $this->get('/settings/ssh-keys'));
});

it('saves the Claude accounts page', function (): void {
    $this->actingAs($this->jane);

    SavedPage::matches('shell/claude-accounts', $this->get('/settings/claude-accounts'));
});

it('saves the devices page of a person with nothing set up', function (): void {
    $this->actingAs($this->jane);

    SavedPage::matches('shell/devices', $this->get('/settings/devices'));
});

it('saves the automations page', function (): void {
    $this->actingAs($this->jane);

    SavedPage::matches('shell/automations', $this->get(route('automations.index')));
});

it('saves the answers of the command palette search', function (): void {
    // The real docs change often, and a saved page must not.
    app()->instance(DocsSearch::class, new DocsSearch(base_path('tests/Fixtures/docs')));
    $repository = readyToStart($this->jane);
    Repository::factory()->create(['slug' => 'acme/site', 'name' => 'website']);
    foreach (['Rework invoice export' => 'invoice1', 'Alpha report' => 'alpha001', 'Beta report' => 'beta0001', 'Gamma report' => 'gamma001'] as $title => $publicId) {
        Thread::factory()->private($this->jane)->create(['public_id' => $publicId, 'title' => $title, 'repo' => $repository->slug, 'created_by_user_id' => $this->jane->id]);
    }
    Thread::factory()->private($this->jane)->closed()->create(['public_id' => 'legacy01', 'title' => 'Retire the legacy exporter', 'repo' => $repository->slug, 'created_by_user_id' => $this->jane->id]);
    $importer = Thread::factory()->private($this->jane)->create(['public_id' => 'importer', 'title' => 'Speed up the importer', 'repo' => $repository->slug, 'created_by_user_id' => $this->jane->id]);
    ThreadRepository::factory()->create(['thread_id' => $importer->id, 'repo' => $repository->slug, 'pull_request_url' => 'https://github.com/acme/app/pull/12', 'pull_request_number' => 12]);
    $this->actingAs($this->jane);

    $queries = ['invoice', 'legacy', 'website', 'importer', 'alpha', 'beta', 'gamma', 'usage limit'];

    SavedPage::matches('shell/palette', $this->get('/'), array_combine(
        array_map(fn (string $query): string => "/palette/search?query={$query}", $queries),
        array_map(fn (string $query): string => route('palette.search', ['query' => $query]), $queries),
    ));
});

it('marks the rows of a thread under public repo limits in the thread list and the thread log', function (): void {
    Repository::factory()->public()->create(['slug' => 'acme/cli']);
    Thread::factory()->create(['public_id' => 'public01', 'title' => 'Public work', 'repo' => 'acme/cli', 'has_public_repo_limits' => true, 'created_by_user_id' => $this->jane->id]);
    Thread::factory()->create(['public_id' => 'privat01', 'title' => 'Private work', 'repo' => 'acme/app', 'created_by_user_id' => $this->jane->id]);
    $this->actingAs($this->jane);

    $list = collect($this->getJson(route('threads.list', ['filter' => 'everyone']))->assertOk()->json('threads'))->mapWithKeys(fn (array $row): array => [$row['id'] => $row['isPublic']]);
    expect($list->all())->toEqual(['public01' => true, 'privat01' => false]);

    $this->get(route('threads.log'))->assertInertia(fn ($page) => $page->where('rows.data', fn ($rows) => collect($rows)->mapWithKeys(fn (array $row): array => [$row['id'] => $row['isPublic']])->sortKeys()->all() === ['privat01' => false, 'public01' => true]));
});
