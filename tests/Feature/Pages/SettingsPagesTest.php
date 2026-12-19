<?php

use App\Enums\BuiltInAutomation;
use App\Enums\ConnectionAccess;
use App\Enums\DeviceKind;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Enums\ThreadSandboxState;
use App\Models\ApprovalPreview;
use App\Models\Automation;
use App\Models\ClaudeAccount;
use App\Models\ClaudeAccountRoute;
use App\Models\ClaudeAccountUsageSample;
use App\Models\Connection;
use App\Models\Device;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Models\UserEmailAddress;
use App\Models\YakTask;
use App\Services\Automations\BuiltInAutomations;
use App\Services\CoOwner\GitHubWriteAccess;
use App\Services\Devices\DeviceFlow;
use App\Services\LegacyMcpServers;
use App\Services\Remote\RemoteRead;
use App\Services\Settings\AgentsMd;
use App\Services\SkillsCatalog;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Tests\Support\SavedPage;

/*
 * The settings, automations, connections, device, health, channels, system and skills pages that the page tests
 * (tests/Pages/settings) open. UPDATE_PAGE_FIXTURES=1 saves them again.
 */
beforeEach(function (): void {
    SavedPage::start();
    Queue::fake();
    Process::fake([
        '*mcp list*' => Process::result(output: "Checking MCP server health…\n\nplaywright: npx @playwright/mcp@latest - ✔ Connected\n"),
        'pgrep *' => Process::result(output: '4242'),
        'incus *' => Process::result(output: "yak-base\n"),
        'df *' => Process::result(output: "Filesystem 1024-blocks Used Available Capacity Mounted on\n/dev/sda1 1000000000 400000000 600000000 40% /\n"),
        'claude *' => Process::result(output: '2.1.346 (Claude Code)'),
    ]);
    // The system page asks for its metrics; here nobody answers, as on a fresh installation.
    Http::fake(['localhost:9090/*' => Http::failedConnection()]);
    config()->set('yak.channels.email', ['webhook_password' => 'secret', 'inbound_address' => 'yak@yak.example.test']);
    $this->jane = User::factory()->admin()->create(['name' => 'Jane Cooper', 'email' => 'jane@example.com']);
    $this->priya = User::factory()->create(['name' => 'Priya Shah', 'email' => 'priya@example.com']);
    $this->actingAs($this->jane);
});

function savedConcernsYaml(): string
{
    return str_replace('Stripe writes', 'invoice writes', concernsYaml());
}

function savedApprovalsGitHub(bool $hasRequiredChecks = true): void
{
    configureFakeGitHubApp();
    Http::fake(gitHubTokenFake() + [
        'api.github.com/repos/*/rules/branches/*' => Http::response([]),
        'api.github.com/repos/*/branches/*' => Http::response(['protection' => $hasRequiredChecks ? ['enabled' => true, 'required_status_checks' => ['enforcement_level' => 'everyone', 'checks' => [['context' => 'ci']], 'contexts' => ['ci']]] : ['enabled' => false]]),
        'api.github.com/repos/*/pulls*' => Http::response([]),
    ]);
}

function savedPullRequestRow(Repository $repository, int $number, string $title, ?string $changeKind, array $overrides = []): ApprovalPreview
{
    return ApprovalPreview::factory()->done()->create($overrides + [
        'repository_id' => $repository->id, 'pr_number' => $number, 'title' => $title, 'author' => 'priya-shah', 'head_sha' => str_repeat('a', 40),
        'url' => "https://github.com/acme/app/pull/{$number}",
        'result' => ['holds' => [], 'changeKind' => $changeKind, 'hasTestChange' => false, 'waiting' => $changeKind === null, 'classification' => null],
    ]);
}

it('saves the approvals page with open pull requests', function (): void {
    $repository = Repository::factory()->create(['slug' => 'acme/app', 'name' => 'App', 'git_url' => 'https://github.com/acme/app.git']);
    $repository->setApproval(2, 'shadow', $this->jane);
    fakeYakFiles(['risk-profile.yml' => savedConcernsYaml()]);
    savedApprovalsGitHub();
    savedPullRequestRow($repository, 1, 'Rename a private helper', 'no_runtime_change');
    savedPullRequestRow($repository, 2, 'Tidy the settings page spacing', 'presentation_or_internal');
    savedPullRequestRow($repository, 3, 'Change how the invoice total is rounded in the monthly statement for every customer plan', 'behavior_change');
    savedPullRequestRow($repository, 4, 'Add a retry to the export job', null);
    $url = 'https://github.com/acme/app/pull/6';
    savedPullRequestRow($repository, 6, 'Cache the plan lookup', null, ['url' => $url, 'head_sha' => str_repeat('b', 40)]);
    YakTask::factory()->create(['mode' => TaskMode::Review, 'status' => 'running', 'external_id' => $url, 'context' => json_encode(['head_sha' => str_repeat('b', 40)])]);
    $repository->update(['approval_checked_at' => now()]);

    SavedPage::matches('settings/approvals', primedRepositoryGet(route('repos.approvals.show', $repository)));
});

it('saves the approvals page of a repository without concerns or required checks', function (): void {
    $repository = Repository::factory()->create(['slug' => 'acme/app', 'name' => 'App', 'git_url' => 'https://github.com/acme/app.git']);
    $repository->setApproval(2, 'shadow', $this->jane);
    fakeYakFiles([]);
    savedApprovalsGitHub(hasRequiredChecks: false);
    cache()->forever("approval-check-error:{$repository->id}", 'Could not list open pull requests on GitHub.');

    SavedPage::matches('settings/approvals-bare', primedRepositoryGet(route('repos.approvals.show', $repository)));
});

it('saves the review settings of a repository with an enforced gate and no fallback owner', function (): void {
    $repository = Repository::factory()->create(['slug' => 'acme/api', 'name' => 'Api', 'git_url' => 'https://github.com/acme/api.git', 'github_full_name' => 'acme/api', 'default_branch' => 'main']);
    $this->mock(GitHubWriteAccess::class, function ($mock): void {
        $mock->shouldReceive('check')->andReturn('read');
        $mock->shouldReceive('hasWriteAccess')->andReturn(false);
    });
    fakeYakFiles(['config.yml' => "version: 1\nco_owner_gate:\n  mode: enforce\n", 'risk-profile.yml' => savedConcernsYaml()]);
    fakeRiskMapGitHub([]);
    Cache::flush();

    SavedPage::matches('settings/repository-review', primedRepositoryGet(route('repos.settings.show', ['repository' => $repository, 'section' => 'review'])));
});

it('saves the review settings of a repository with a fallback owner', function (): void {
    $repository = Repository::factory()->create(['slug' => 'acme/api', 'name' => 'Api', 'git_url' => 'https://github.com/acme/api.git', 'github_full_name' => 'acme/api', 'default_branch' => 'main', 'default_responsible_user_id' => $this->priya->id]);
    $this->priya->forceFill(['github_id' => 5, 'github_login' => 'priya-shah'])->save();
    $this->mock(GitHubWriteAccess::class, function ($mock): void {
        $mock->shouldReceive('check')->andReturn('write');
        $mock->shouldReceive('hasWriteAccess')->andReturn(true);
    });
    fakeYakFiles(['config.yml' => "version: 1\nco_owner_gate:\n  mode: enforce\n", 'risk-profile.yml' => savedConcernsYaml()]);
    fakeRiskMapGitHub([]);
    Cache::flush();

    SavedPage::matches('settings/repository-review-fallback', primedRepositoryGet(route('repos.settings.show', ['repository' => $repository, 'section' => 'review'])));
});

it('saves the automations of a team', function (): void {
    ClaudeAccount::factory()->system()->default()->create(['name' => 'Yak Acme', 'is_default' => true, 'validated_at' => now()]);
    ClaudeAccount::factory()->create(['owner_user_id' => $this->jane->id, 'name' => 'My Claude account', 'is_default' => true, 'validated_at' => now()]);
    Automation::factory()->time()->create(['name' => 'Weekly report', 'prompt' => 'Read the numbers and tell me what changed.', 'is_private' => true, 'is_draft' => true, 'is_active' => false, 'created_by_user_id' => $this->jane->id, 'tell_user_ids' => [$this->jane->id]]);
    Automation::factory()->active()->time()->create(['name' => 'Monday digest', 'created_by_user_id' => $this->jane->id, 'repository' => 'acme/app']);
    Automation::factory()->active()->time()->create(['name' => 'Stuck issues', 'prompt' => 'Find my issues that had no update for 5 days.', 'is_private' => true, 'created_by_user_id' => $this->jane->id, 'schedule' => ['every' => 'week', 'at' => '08:30', 'daysOfWeek' => [1, 4]]]);
    $analytics = Connection::factory()->create(['name' => 'Analytics', 'slug' => 'analytics']);
    $watching = Automation::factory()->active()->check()->create(['name' => 'A very long name for an automation that watches a number and tells the whole team', 'created_by_user_id' => $this->jane->id]);
    $watching->update(['check' => ['connectionId' => $analytics->id] + $watching->check]);
    $personal = ClaudeAccount::factory()->create(['owner_user_id' => $this->priya->id]);
    Automation::factory()->active()->time()->create(['name' => 'My review list', 'prompt' => 'A private prompt', 'created_by_user_id' => $this->priya->id, 'claude_account_id' => $personal->id, 'is_private' => true]);
    Repository::factory()->create(['slug' => 'acme/app']);
    Repository::factory()->create(['slug' => 'acme/docs']);
    YakTask::factory()->create(['source' => 'ci-failure', 'repo' => 'acme/app', 'status' => TaskStatus::Success, 'title' => 'Fix the cache key of the lint job', 'pr_url' => null]);
    YakTask::factory()->create(['source' => 'ci-failure', 'repo' => 'acme/app', 'status' => TaskStatus::Success, 'title' => 'Pin the Node version in the build job', 'pr_url' => 'https://github.com/acme/app/pull/482']);
    app(BuiltInAutomations::class)->switch(BuiltInAutomation::PreviewRepairs, false);

    SavedPage::matches('settings/automations', $this->get(route('automations.index')));
});

it('saves the Claude accounts of a member', function (): void {
    $this->actingAs($this->priya);
    ClaudeAccount::factory()->system()->default()->create(['name' => 'Yak Acme', 'validated_at' => now()]);

    SavedPage::matches('settings/claude-accounts-member', $this->get(route('settings.claude-accounts')));
});

it('saves the Claude accounts of an admin without a Yak account', function (): void {
    SavedPage::matches('settings/claude-accounts-empty', $this->get(route('settings.claude-accounts')));
});

it('saves the Claude accounts of an admin', function (): void {
    ClaudeAccount::factory()->system()->default()->create(['name' => 'Yak Acme', 'validated_at' => now()]);
    ClaudeAccount::factory()->create(['owner_user_id' => $this->jane->id, 'name' => 'A personal account with a name that is much too long to fit next to its buttons', 'validated_at' => now()]);

    SavedPage::matches('settings/claude-accounts', $this->get(route('settings.claude-accounts')));
});

it('saves the routing of Claude accounts with a personal account at its weekly limit', function (): void {
    $shared = ClaudeAccount::factory()->system()->default()->create(['name' => 'Yak Acme', 'icon' => 'bot', 'color' => 'slate', 'validated_at' => now()]);
    $work = ClaudeAccount::factory()->default()->create(['owner_user_id' => $this->jane->id, 'name' => 'Work', 'icon' => 'briefcase', 'color' => 'blue', 'validated_at' => now()]);
    $personal = ClaudeAccount::factory()->create(['owner_user_id' => $this->jane->id, 'name' => 'Personal', 'icon' => 'user', 'color' => 'teal', 'validated_at' => now(), 'usage_limit_resets_at' => now()->addDays(5)]);
    $theirs = ClaudeAccount::factory()->create(['owner_user_id' => $this->priya->id, 'name' => 'Never shown', 'icon' => 'home', 'color' => 'plum', 'validated_at' => now()]);

    foreach ([[$shared, 'five_hour', 0.44, 3], [$shared, 'seven_day', 0.54, 100], [$work, 'five_hour', 0.91, 2], [$work, 'seven_day', 0.59, 90], [$personal, 'seven_day', 1.0, 120]] as [$account, $window, $utilisation, $hours]) {
        ClaudeAccountUsageSample::factory()->create(['claude_account_id' => $account->id, 'window' => $window, 'utilisation' => $utilisation, 'resets_at' => now()->addHours($hours), 'recorded_at' => now()]);
    }

    foreach (['acme/app', 'acme/web', 'acme/docs'] as $index => $slug) {
        Repository::factory()->create(['slug' => $slug]);

        foreach ([['review', 'github', 30], ['initial', 'sentry', 8], ['setup', 'system', 2]] as [$kind, $source, $cost]) {
            TaskRun::factory()->create(['repo' => $slug, 'kind' => $kind, 'source' => $source, 'cost_usd' => $cost * (3 - $index)]);
        }
    }

    foreach (['reviews', 'observations'] as $work) {
        ClaudeAccountRoute::factory()->create(['repo' => 'acme/app', 'work' => $work, 'claude_account_id' => $personal->id]);
    }

    ClaudeAccountRoute::factory()->create(['repo' => 'acme/docs', 'work' => 'setup', 'claude_account_id' => $theirs->id]);

    foreach ([41, 42] as $number) {
        $review = YakTask::factory()->create(['mode' => 'review', 'repo' => 'acme/app', 'external_id' => "https://github.com/acme/app/pull/{$number}", 'context' => json_encode(['pr_number' => $number])]);
        TaskRun::factory()->create(['yak_task_id' => $review->id, 'claude_account_id' => $personal->id, 'repo' => 'acme/app', 'kind' => 'review', 'error_subtype' => 'usage_limit', 'cost_usd' => 0]);
    }

    SavedPage::matches('settings/claude-accounts-routing', $this->get(route('settings.claude-accounts')));
});

it('saves the connections of an admin', function (): void {
    $tools = [
        ['name' => 'run_query', 'description' => 'Runs a read-only query.', 'isReadOnly' => true],
        ['name' => 'create_report', 'description' => 'Creates a report.', 'isReadOnly' => false],
    ];
    Connection::factory()->create(['name' => 'Analytics', 'slug' => 'analytics', 'tools' => $tools, 'allowed_tools' => ['run_query'], 'tools_checked_at' => now()]);
    Connection::factory()->create(['name' => 'A connection with a long name that goes on and on', 'slug' => 'long', 'access' => ConnectionAccess::Chosen]);

    RemoteRead::put(LegacyMcpServers::CACHE_KEY, app(LegacyMcpServers::class)->read());

    SavedPage::matches('settings/connections', $this->get(route('connections.index')));
});

it('saves the connections of a member', function (): void {
    Connection::factory()->create(['name' => 'Analytics', 'slug' => 'analytics']);
    $this->actingAs($this->priya);

    RemoteRead::put(LegacyMcpServers::CACHE_KEY, app(LegacyMcpServers::class)->read());

    SavedPage::matches('settings/connections-member', $this->get(route('connections.index')));
});

it('saves the devices of a person with computers and a phone', function (): void {
    $device = Device::factory()->forUser($this->jane)->create(['name' => 'work-mac']);
    Thread::factory()->ownedByDevice($device->id)->create(['title' => 'Fix the billing export']);
    Device::factory()->forUser($this->jane)->stale()->create(['name' => 'old-mac']);
    Device::factory()->phone()->forUser($this->jane)->stale()->create(['name' => 'A phone with a long name that someone typed in on the day it was paired']);

    SavedPage::matches('settings/devices', $this->get(route('settings.devices')));
});

it('saves the devices of a person without any', function (): void {
    SavedPage::matches('settings/devices-empty', $this->get(route('settings.devices')));
});

it('saves the page that approves a computer', function (): void {
    ['authorization' => $authorization] = app(DeviceFlow::class)->start(['name' => 'work-mac', 'os' => 'darwin', 'arch' => 'arm64', 'cli_version' => '0.4.2'], null);

    SavedPage::matches('settings/device-approve', $this->get(route('device.show', ['code' => $authorization->user_code])));
});

it('saves the page that approves a phone', function (): void {
    ['authorization' => $authorization] = app(DeviceFlow::class)->start(['name' => 'Test phone', 'os' => '27.2.1', 'kind' => DeviceKind::Phone, 'model' => 'iPhone19,4', 'app_version' => '1.0'], null);

    SavedPage::matches('settings/device-approve-phone', $this->get(route('device.show', ['code' => $authorization->user_code])));
});

it('saves the page that approves a Mac', function (): void {
    ['authorization' => $authorization] = app(DeviceFlow::class)->start(['name' => 'Test Mac', 'os' => '27.2', 'kind' => DeviceKind::Mac, 'model' => 'Mac16,1', 'app_version' => '1.0.0'], null);

    SavedPage::matches('settings/device-approve-mac', $this->get(route('device.show', ['code' => $authorization->user_code])));
});

it('saves the devices of a person with a Mac', function (): void {
    Device::factory()->mac()->forUser($this->jane)->create();

    SavedPage::matches('settings/devices-mac', $this->get(route('settings.devices')));
});

it('saves the page for a code that matches no computer', function (): void {
    SavedPage::matches('settings/device-approve-unknown', $this->get(route('device.show', ['code' => 'ZZZZ-ZZZZ'])));
});

it('saves the notification settings', function (): void {
    SavedPage::matches('settings/notifications', $this->get(route('settings.notifications')));
});

it('saves the people of an admin', function (): void {
    User::factory()->create(['name' => 'Sam Lee', 'email' => 'sam@example.com']);

    SavedPage::matches('settings/people', $this->get(route('settings.people')));
});

it('saves the profile of a person with GitHub and email addresses', function (): void {
    $this->jane->forceFill(['github_id' => 4242, 'github_login' => 'jane-cooper'])->save();
    UserEmailAddress::factory()->confirmed()->for($this->jane)->create(['email' => 'jane@home.example.com']);
    UserEmailAddress::factory()->for($this->jane)->create(['email' => 'jane.cooper@work.example.com']);

    SavedPage::matches('settings/profile', $this->get(route('profile.edit')));
});

it('saves the profile of a person without GitHub', function (): void {
    $this->actingAs($this->priya);

    SavedPage::matches('settings/profile-new', $this->get(route('profile.edit')));
});

it('saves the SSH keys page', function (): void {
    SavedPage::matches('settings/ssh-keys', $this->get(route('settings.ssh-keys')));
});

it('saves the AGENTS.md page', function (): void {
    app(AgentsMd::class)->saveTeam("# Code\n- Comments say why, not what. Leave ticket numbers out of code.\n- Follow the patterns of the code around the change.\n\n# Pull requests\n- Use plain words in pull requests and commit messages.", $this->jane);
    app(AgentsMd::class)->saveFor($this->jane, "# Replies\n- Keep replies short and start with the result.\n\n# Working\n- Ask me before you add a dependency.\n- Edit files with small changes.");

    SavedPage::matches('settings/agents-md', $this->get(route('settings.agents-md')));
});

it('saves the AGENTS.md page of a new member', function (): void {
    SavedPage::matches('settings/agents-md-new', $this->actingAs($this->priya)->get(route('settings.agents-md')));
});

it('saves the limits page', function (): void {
    SavedPage::matches('settings/limits', $this->get(route('settings.limits')));
});

it('saves the PR review settings page', function (): void {
    SavedPage::matches('settings/pr-review', $this->get(route('settings.pr-review')));
});

it('saves the Linear page', function (): void {
    SavedPage::matches('settings/linear', $this->get(route('settings.linear')));
});

it('saves the video theme page', function (): void {
    SavedPage::matches('settings/video', $this->get(route('settings.video')));
});

it('saves the page that confirms an email address', function (): void {
    $address = UserEmailAddress::factory()->for($this->jane)->create(['email' => 'jane.cooper@work.example.com']);

    SavedPage::matches('settings/confirm-email', $this->get(URL::signedRoute('email-addresses.confirm.show', $address)));
});

it('saves the channels page', function (): void {
    config()->set('mail.default', 'postmark');

    SavedPage::matches('settings/channels', $this->get(route('channels')));
});

it('saves the health page', function (): void {
    SavedPage::matches('settings/health', $this->get(route('health')));
});

it('saves the system page of an admin with awake sandboxes', function (): void {
    config(['claude-accounts.admin_user_ids' => [$this->jane->id], 'yak.threads.awake_cap' => 8, 'yak.threads.person_awake_cap' => 4]);

    foreach (range(1, 4) as $index) {
        Thread::factory()->create(['owner_user_id' => $this->priya->id, 'sandbox_state' => ThreadSandboxState::Running, 'sandbox_container' => "yak-thread-{$index}"]);
    }

    SavedPage::matches('settings/system', $this->get('/system'), ['/telemetry-ui/api/v2/bootstrap']);
});

it('saves the system page of a member', function (): void {
    $this->actingAs($this->priya);

    SavedPage::matches('settings/system-member', $this->get('/system'), ['/telemetry-ui/api/v2/bootstrap']);
});

it('saves the skills page', function (): void {
    $directory = sys_get_temp_dir() . '/yak-skills-pages-' . uniqid();
    File::makeDirectory($directory . '/marketplaces/acme-plugins/.claude-plugin', recursive: true);
    File::makeDirectory($directory . '/bundled', recursive: true);
    File::put($directory . '/known_marketplaces.json', json_encode(['acme-plugins' => ['source' => ['repo' => 'github:acme/plugins'], 'installLocation' => $directory . '/marketplaces/acme-plugins', 'lastUpdated' => '2026-04-14T00:00:00Z']]));
    $plugins = [['name' => 'demo-plugin', 'description' => 'Demonstration plugin', 'category' => 'productivity']];

    foreach (range(2, 15) as $number) {
        $plugins[] = ['name' => sprintf('productivity-plugin-%02d', $number), 'description' => 'A productivity plugin', 'category' => 'productivity'];
    }

    foreach (range(1, 15) as $number) {
        $plugins[] = ['name' => sprintf('testing-plugin-%02d', $number), 'description' => 'A testing plugin with a description that is long enough to wrap onto a second line on a phone', 'category' => 'testing'];
    }

    File::put($directory . '/marketplaces/acme-plugins/.claude-plugin/marketplace.json', json_encode(['owner' => ['name' => 'acme'], 'plugins' => $plugins]));
    config()->set('yak.plugins_dir', $directory);
    config()->set('yak.skills_dir', $directory . '/bundled');
    Process::fake(['*' => Process::result(output: 'ok', exitCode: 0)]);

    SkillsCatalog::refreshStored();

    SavedPage::matches('settings/skills', $this->get(route('skills')));
    File::deleteDirectory($directory);
});

it('saves the cost dashboard', function (): void {
    foreach ([1, 3, 10, 20, 45, 100] as $daysAgo) {
        YakTask::factory()->create(['status' => TaskStatus::Success, 'repo' => 'acme/app', 'cost_usd' => 1.25, 'created_at' => now()->subDays($daysAgo), 'updated_at' => now()->subDays($daysAgo)]);
    }

    SavedPage::matches('settings/costs', $this->get(route('costs')));
});

it('saves a thread that proposed an automation', function (): void {
    $thread = Thread::factory()->create(['public_id' => 'thread01', 'created_by_user_id' => $this->jane->id, 'owner_user_id' => $this->jane->id, 'title' => 'Report every Monday', 'repo' => 'acme/app']);
    Automation::factory()->time()->create(['name' => 'Weekly report', 'is_draft' => true, 'is_active' => false, 'thread_id' => $thread->id, 'created_by_user_id' => $this->jane->id, 'tell_user_ids' => [$this->jane->id]]);

    SavedPage::thread('thread/automation-proposed', $thread);
});
