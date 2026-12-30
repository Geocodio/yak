<?php

use App\DataTransferObjects\YakToolCall;
use App\Enums\AutomationRunState;
use App\Enums\RepositoryMode;
use App\Enums\RepositoryPermission;
use App\Enums\ThreadKind;
use App\Enums\ThreadSandboxState;
use App\Enums\ToolSource;
use App\Exceptions\StackRuleViolation;
use App\Jobs\Repositories\RerunPullRequestReviewJob;
use App\Mcp\ToolCaller;
use App\Mcp\Tools\AutomationRuns;
use App\Mcp\Tools\CreateThread;
use App\Mcp\Tools\ListAutomations;
use App\Mcp\Tools\RequestAccess;
use App\Mcp\Tools\RequestReview;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadAccessRequest;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Remote\RemoteAudience;
use App\Services\Stacks\StackRules;
use App\Services\Threads\Repos\RepositoryAccess;
use App\Services\Threads\YakToolRouter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Mcp\Request;

require_once __DIR__ . '/../../../Support/PlanHelpers.php';

beforeEach(function (): void {
    Http::preventStrayRequests();
    Queue::fake();
    askGitHubWhoOpensRepositories();
    $this->jane = User::factory()->withGitHub(101, 'jane')->create();
    $this->priya = User::factory()->withGitHub(102, 'priya')->create();
    $this->appRepository = Repository::factory()->create(['slug' => 'acme/app', 'github_full_name' => 'acme/app']);
    $this->secret = Repository::factory()->create(['slug' => 'acme/secret', 'github_full_name' => 'acme/secret']);
    letOpen($this->appRepository, RepositoryPermission::Write, $this->jane, $this->priya);
    letOpen($this->secret, RepositoryPermission::Write, $this->jane);
    $this->threadAskedBy = function (User ...$people): Thread {
        $thread = Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Running, 'repo' => 'acme/app', 'branch' => 'yak/thread-branch']);
        ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/app']);

        foreach ($people as $person) {
            YakTask::factory()->create(['thread_id' => $thread->id, 'author_user_id' => $person->id, 'started_by_user_id' => $person->id]);
        }

        return $thread;
    };
});

it('does not bring a repository into a thread that somebody who asked there cannot open', function () {
    $thread = ($this->threadAskedBy)($this->jane, $this->priya);

    $result = app(YakToolRouter::class)->handle($thread, new YakToolCall('call-1', 'add_repository', ['repo' => 'acme/secret', 'reason' => 'Needs it']));

    expect($result->isError)->toBeTrue()
        ->and($result->content)->toBe('Not everyone who asked in this thread can open acme/secret on GitHub, so Yak cannot bring it in. Say so to the person and do not try another way.')
        ->and($thread->repositories()->where('repo', 'acme/secret')->exists())->toBeFalse()
        ->and(DB::table('thread_events')->where('thread_id', $thread->id)->where('type', 'repository')->exists())->toBeFalse();
    Http::assertNothingSent();
});

it('says that a person must connect GitHub, or that Yak could not check yet', function () {
    $unlinked = User::factory()->create();
    $unread = Repository::factory()->create(['slug' => 'acme/unread', 'github_full_name' => 'acme/unread']);
    $thread = ($this->threadAskedBy)($this->jane, $unlinked);
    $call = fn (string $repo): string => app(YakToolRouter::class)->handle($thread, new YakToolCall('call-1', 'add_repository', ['repo' => $repo, 'reason' => 'x']))->content;

    expect($call('acme/secret'))->toContain('connect GitHub first');

    $onlyJane = ($this->threadAskedBy)($this->jane);

    expect(app(YakToolRouter::class)->handle($onlyJane, new YakToolCall('call-1', 'add_repository', ['repo' => 'acme/unread', 'reason' => 'x']))->content)
        ->toBe('Yak could not check yet who can open acme/unread on GitHub. Say so to the person, and try again in a few minutes. Do not try another way.');
});

it('lets work that nobody asked for bring in what everyone who sees the thread can open', function () {
    $thread = ($this->threadAskedBy)();

    $offered = fn (): array => app(RepositoryAccess::class)->openToEveryoneIn($thread, Repository::query()->get())->pluck('slug')->all();

    expect(app(RepositoryAccess::class)->refusalForThread($thread, 'acme/secret'))->toContain('Not everyone')
        ->and($offered())->toBe(['acme/app']);

    letOpen($this->secret, RepositoryPermission::Read, $this->priya);

    app()->forgetScopedInstances();

    expect(app(RepositoryAccess::class)->refusalForThread($thread, 'acme/secret'))->toBeNull()
        ->and($offered())->toBe(['acme/app', 'acme/secret']);
});

it('offers a plan only the repositories that everyone in the thread can open', function () {
    $thread = planParent();
    $thread->tasks()->delete();

    foreach ([$this->jane, $this->priya] as $person) {
        YakTask::factory()->create(['thread_id' => $thread->id, 'author_user_id' => $person->id, 'started_by_user_id' => $person->id]);
    }

    $plan = fn (string $repo) => proposePlan($thread, [planPart('api', ['repo' => $repo])]);

    expect($plan('acme/secret')->content)->toContain('Not everyone who asked in this thread can open acme/secret on GitHub')
        ->and(app(RepositoryAccess::class)->openToEveryoneIn($thread, Repository::query()->get())->pluck('slug')->all())->toBe(['workspace', 'acme/app']);
});

it('lets a person start a thread by tool only in a repository they can open, and offers only theirs', function () {
    $start = fn (User $person, string $repo) => app(CreateThread::class)->handle(new Request(['repo' => $repo, 'description' => 'Fix the login bug']), new ToolCaller($person, null, ToolSource::Device));

    $refused = $start($this->priya, 'acme/secret');

    expect($refused->isError())->toBeTrue()
        ->and((string) $refused->content())->toBe('No active repository by that name. Pick one of: acme/app.')
        ->and((string) $start($this->priya, 'acme/nothing')->content())->toBe((string) $refused->content());
});

it('answers a repository that the person cannot open like one that Yak does not know', function () {
    $known = fn (string $repo): string => str_replace($repo, 'the repository', (string) json_encode($this->actingAs($this->priya)->getJson(route('threads.repository-access', ['repo' => $repo]))->json(), JSON_UNESCAPED_SLASHES));

    expect($known('acme/secret'))->toBe($known('acme/nothing'));

    // Also without a signed-in request, where no visibility scope hides the row.
    auth()->forgetUser();
    expect(app(RepositoryAccess::class)->lookup('acme/secret', RemoteAudience::forUser($this->priya))['result']->reason)
        ->toBe('Install the Yak GitHub app on acme/secret, or ask an admin.');
});

it('does not start a sub-thread in a repository that somebody who asked cannot open', function () {
    $thread = ($this->threadAskedBy)($this->jane, $this->priya);

    expect(fn () => app(StackRules::class)->resolveChildRepo($thread, ThreadKind::Implement, 'acme/secret'))
        ->toThrow(StackRuleViolation::class, 'Not everyone who asked in this thread can open acme/secret on GitHub');
    expect(DB::table('thread_events')->where('thread_id', $thread->id)->where('type', 'repository')->exists())->toBeFalse();
});

describe('the tools that a person uses from outside a thread', function () {
    beforeEach(function (): void {
        $this->call = fn (string $tool, array $arguments, User $person): string => (string) app($tool)->handle(new Request($arguments), new ToolCaller($person, null, ToolSource::Device))->content();
    });

    it('starts no review in a repository that the person cannot open, and answers as if it were unknown', function () {
        $answer = fn (string $repo, User $person): string => ($this->call)(RequestReview::class, ['repo' => $repo, 'pr' => 42], $person);

        expect($answer('acme/secret', $this->priya))->toBe(str_replace('acme/nothing', 'acme/secret', $answer('acme/nothing', $this->priya)));
        Queue::assertNotPushed(RerunPullRequestReviewJob::class);

        expect($answer('acme/secret', $this->jane))->toStartWith('Queued.');
    });

    it('sends no request for access that the owner cannot grant', function () {
        $hidden = fn (string $repo): Thread => Thread::factory()->private($this->jane)->create(['repo' => $repo]);
        $secret = $hidden('acme/secret');
        $open = $hidden('acme/app');

        expect(($this->call)(RequestAccess::class, ['thread' => $secret->public_id], $this->priya))
            ->toBe(($this->call)(RequestAccess::class, ['thread' => $open->public_id], $this->priya))
            ->and(ThreadAccessRequest::query()->pluck('thread_id')->all())->toBe([$open->id]);
    });

    it('lists automations and their runs without the repositories that the person cannot open', function () {
        $automation = fn (string $name, array $more): Automation => Automation::factory()->active()->create(['name' => $name, 'created_by_user_id' => $this->jane->id, ...$more]);
        $closed = $automation('Watch payroll', ['repository_mode' => RepositoryMode::List, 'repositories' => ['acme/secret']]);
        $all = $automation('Weekly report', ['repository_mode' => RepositoryMode::All]);
        $ran = fn (string $repo, string $headline) => AutomationRun::factory()->create(['automation_id' => $all->id, 'repository' => $repo, 'state' => AutomationRunState::Failed, 'headline' => $headline]);
        $ran('acme/app', 'Open run');
        $ran('acme/secret', 'Closed run');

        expect(($this->call)(ListAutomations::class, [], $this->priya))->toContain('Weekly report')->toContain('Open run')->not->toContain('Watch payroll')->not->toContain('Closed run')
            ->and(($this->call)(ListAutomations::class, [], $this->jane))->toContain('Watch payroll')->toContain('Closed run')
            ->and(($this->call)(AutomationRuns::class, ['automation' => $all->public_id], $this->priya))->toContain('Open run')->not->toContain('Closed run')
            ->and(($this->call)(AutomationRuns::class, ['automation' => $closed->public_id], $this->priya))->toContain('No automation with that id')
            ->and(($this->call)(AutomationRuns::class, ['automation' => $all->public_id], $this->jane))->toContain('Closed run');
    });
});
