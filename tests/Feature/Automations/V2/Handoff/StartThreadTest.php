<?php

use App\Enums\AutomationDraftState;
use App\Enums\AutomationEffectKind;
use App\Enums\AutomationRunReason;
use App\Enums\AutomationRunState;
use App\Enums\StartMode;
use App\Enums\ThreadStatus;
use App\Enums\ThreadVisibility;
use App\Models\Automation;
use App\Models\AutomationDraft;
use App\Models\AutomationRun;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\AgentJobDispatcher;
use App\Services\Automations\AutomationHandOff;
use App\Services\Automations\AutomationRunner;
use App\Services\Automations\Prompt\HandOffSection;
use App\Services\Automations\Tools\StartThreadHandler;
use App\Services\Threads\ThreadNotificationGuard;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    Mail::fake();
    $this->person = User::factory()->create();
    $this->repository = Repository::factory()->create(['slug' => 'acme/app']);
    $this->other = Repository::factory()->create(['slug' => 'acme/api']);
    $this->shared = ClaudeAccount::factory()->system()->create();
    $this->automation = Automation::factory()->active()->time()->create([
        'created_by_user_id' => $this->person->id,
        'repository' => 'acme/app',
        'claude_account_id' => $this->shared->id,
        'start_mode' => StartMode::ByItself,
    ]);
    $this->run = fn (): AutomationRun => app(AutomationRunner::class)->start($this->automation->fresh(), AutomationRunReason::Time);
    $this->startThread = function (AutomationRun $run, array $input = []) {
        $run->forceFill(['repository' => $run->repository ?? 'acme/app'])->save();

        return app(StartThreadHandler::class)->handle(Thread::query()->findOrFail($run->thread_id), [
            'title' => 'Fix the flaky test', 'what' => 'Make it stable.', 'kind' => 'fix', 'key' => 'flaky-1', ...$input,
        ]);
    };
});

it('starts a top-level thread for the person the automation acts for and marks it as started by the run', function () {
    $run = ($this->run)();

    $result = ($this->startThread)($run);

    $thread = Thread::query()->where('automation_key', 'flaky-1')->sole();
    expect($result->isError)->toBeFalse()
        ->and($thread->started_by_run_id)->toBe($run->id)
        ->and($thread->automation_run_id)->toBeNull()
        ->and($thread->owner_user_id)->toBe($this->person->id)
        ->and($thread->claude_account_id)->toBe($this->shared->id)
        ->and($thread->visibility)->toBe(ThreadVisibility::Team)
        ->and($thread->parent_thread_id)->toBeNull()
        ->and($thread->title)->toBe('Fix the flaky test')
        ->and($run->effects()->where('kind', AutomationEffectKind::ThreadStarted)->count())->toBe(1);
});

it('links the thread to its run before the first turn starts, which gets its tokens by what set the thread off', function () {
    $run = ($this->run)();
    $linked = null;
    $this->mock(AgentJobDispatcher::class)->shouldReceive('dispatch')->once()->andReturnUsing(function (YakTask $task) use (&$linked): void {
        $linked = Thread::query()->whereKey($task->thread_id)->value('started_by_run_id');
    });

    expect(($this->startThread)($run)->isError)->toBeFalse()->and($linked)->toBe($run->id);
});

it('makes the started thread private for a private automation', function () {
    $this->automation->update(['is_private' => true, 'claude_account_id' => ClaudeAccount::factory()->create(['owner_user_id' => $this->person->id])->id]);
    $run = ($this->run)();

    ($this->startThread)($run);

    expect(Thread::query()->withoutGlobalScopes()->where('automation_key', 'flaky-1')->sole()->visibility)->toBe(ThreadVisibility::Private);
});

it('keeps the rules of a sensitive connection that the run read, also when a person starts its draft', function (StartMode $mode) {
    $this->automation->update(['start_mode' => $mode]);
    $run = ($this->run)();
    $runThread = Thread::query()->findOrFail($run->thread_id);
    $runThread->forceFill(['visibility' => ThreadVisibility::Private, 'owner_user_id' => $this->person->id])->save();
    readsSensitiveConnection($runThread);

    ($this->startThread)($run);

    if ($mode === StartMode::Draft) {
        $this->actingAs($this->person);
        app(AutomationHandOff::class)->startDraft($run->automation->drafts()->sole(), $this->person);
    }

    $thread = Thread::query()->withoutGlobalScopes()->where('automation_key', 'flaky-1')->sole();
    expect($thread->visibility)->toBe(ThreadVisibility::Private)
        ->and(app(ThreadNotificationGuard::class)->hidesContent($thread))->toBeTrue();
})->with([StartMode::ByItself, StartMode::Draft]);

it('makes a draft that expires in 7 days and tells the person, when the automation drafts', function () {
    $this->automation->update(['start_mode' => StartMode::Draft]);
    $run = ($this->run)();

    $result = ($this->startThread)($run);

    $draft = AutomationDraft::query()->sole();
    expect($result->isError)->toBeFalse()
        ->and($draft->state)->toBe(AutomationDraftState::Waiting)
        ->and($draft->key)->toBe('flaky-1')
        ->and($draft->automation_run_id)->toBe($run->id)
        ->and($draft->expires_at->isSameDay(now()->addDays(7)))->toBeTrue()
        ->and(Thread::query()->where('automation_key', 'flaky-1')->exists())->toBeFalse()
        ->and($run->effects()->where('kind', AutomationEffectKind::DraftCreated)->count())->toBe(1);
});

it('refuses when the automation never starts threads', function () {
    $this->automation->update(['start_mode' => StartMode::Never]);

    $result = ($this->startThread)(($this->run)());

    expect($result->isError)->toBeTrue()->and($result->content)->toContain('may not start threads')->and($result->content)->toContain('suggest_change');
});

it('refuses input that is not complete', function () {
    expect(($this->startThread)(($this->run)(), ['kind' => 'mockup'])->isError)->toBeTrue();
});

it('refuses past the threads per run and counts drafts', function () {
    $this->automation->update(['guardrails' => ['threads_per_run' => 2]]);
    $run = ($this->run)();

    expect(($this->startThread)($run, ['key' => 'a'])->isError)->toBeFalse();
    AutomationDraft::factory()->create(['automation_id' => $this->automation->id, 'automation_run_id' => $run->id]);
    $result = ($this->startThread)($run, ['key' => 'b']);

    expect($result->isError)->toBeTrue()->and($result->content)->toContain('a run may start 2');
});

it('refuses past the threads open at once, and drafts do not count', function () {
    $this->automation->update(['guardrails' => ['open_at_once' => 1]]);
    AutomationDraft::factory()->count(3)->create(['automation_id' => $this->automation->id]);
    $first = ($this->run)();
    expect(($this->startThread)($first, ['key' => 'a'])->isError)->toBeFalse();
    $first->forceFill(['state' => 'result'])->save();

    $second = ($this->run)();
    $result = ($this->startThread)($second, ['key' => 'b']);

    expect($result->isError)->toBeTrue()->and($result->content)->toContain('1 may be open at once');
});

it('refuses past the open threads a repository allows of its own, and other repositories go on', function () {
    $this->automation->update(['repository_mode' => 'list', 'repositories' => ['acme/app', 'acme/api'], 'guardrails' => ['open_at_once' => 5, 'repositories' => ['acme/app' => ['open_at_once' => 1]]]]);
    $first = ($this->run)();
    expect(($this->startThread)($first, ['key' => 'a'])->isError)->toBeFalse();

    $refused = ($this->startThread)($first, ['key' => 'b']);
    $elsewhere = ($this->startThread)($first, ['key' => 'c', 'repo' => 'acme/api']);

    expect($refused->isError)->toBeTrue()->and($refused->content)->toContain('in acme/app are still open, and 1 may be open there at once')
        ->and($elsewhere->isError)->toBeFalse();
});

it('refuses a fix past the pull request budget of the repository but not research', function () {
    $this->repository->update(['automation_pr_budget' => 0]);
    $run = ($this->run)();

    $fix = ($this->startThread)($run);
    $research = ($this->startThread)($run, ['kind' => 'research', 'key' => 'look']);

    expect($fix->isError)->toBeTrue()->and($fix->content)->toContain('may not open pull requests')
        ->and($research->isError)->toBeFalse();
});

it('counts the open pull requests of all automations against the budget', function () {
    $this->repository->update(['automation_pr_budget' => 1]);
    $otherRun = AutomationRun::factory()->create();
    $started = Thread::factory()->create(['repo' => 'acme/app', 'started_by_run_id' => $otherRun->id]);
    ThreadRepository::query()->where('thread_id', $started->id)->delete();
    ThreadRepository::factory()->create(['thread_id' => $started->id, 'repo' => 'acme/app', 'pull_request_url' => 'https://github.com/acme/app/pull/1', 'pull_request_state' => 'open']);

    $result = ($this->startThread)(($this->run)());

    expect($result->isError)->toBeTrue()->and($result->content)->toContain('1 pull requests open');
});

it('refuses the same key while a thread or draft is open, or after a close without a merge, and a merge frees it', function () {
    $run = ($this->run)();
    expect(($this->startThread)($run)->isError)->toBeFalse();
    $thread = Thread::query()->where('automation_key', 'flaky-1')->sole();

    $open = ($this->startThread)($run);
    expect($open->isError)->toBeTrue()->and($open->content)->toContain('still open');

    $thread->forceFill(['status' => ThreadStatus::Closed, 'closed_at' => now()])->save();
    $row = ThreadRepository::query()->where('thread_id', $thread->id)->first();
    $row->forceFill(['pull_request_url' => 'https://github.com/acme/app/pull/2', 'pull_request_state' => 'closed', 'pull_request_closed_at' => now()->subDays(3)])->save();
    $closed = ($this->startThread)($run);
    expect($closed->isError)->toBeTrue()->and($closed->content)->toContain('closed without a merge in the last 30 days');

    $row->forceFill(['pull_request_closed_at' => now()->subDays(40)])->save();
    expect(($this->startThread)($run)->isError)->toBeFalse();

    $row->forceFill(['pull_request_state' => 'merged', 'pull_request_closed_at' => now()])->save();
    Thread::query()->where('automation_key', 'flaky-1')->where('status', ThreadStatus::Open)->update(['status' => ThreadStatus::Closed]);
    expect(($this->startThread)($run)->isError)->toBeFalse();
});

it('lets a run start threads in another repository of its list but not one outside it', function () {
    $this->automation->update(['repository_mode' => 'list', 'repositories' => ['acme/app', 'acme/api']]);
    $run = ($this->run)();
    $outside = Repository::factory()->create(['slug' => 'acme/other']);

    expect(($this->startThread)($run, ['repo' => 'acme/api', 'key' => 'a'])->isError)->toBeFalse()
        ->and(($this->startThread)($run, ['repo' => 'acme/other', 'key' => 'b'])->content)->toContain('not one of the repositories');
    expect($outside)->not->toBeNull();
});

it('lets a run in a public repository start threads only in its own repository', function () {
    $this->repository->update(['github_visibility' => 'public']);
    $this->automation->update(['repository_mode' => 'list', 'repositories' => ['acme/app', 'acme/api']]);
    $run = ($this->run)();

    $elsewhere = ($this->startThread)($run, ['repo' => 'acme/api']);
    $own = ($this->startThread)($run, ['repo' => 'acme/app']);

    expect($elsewhere->isError)->toBeTrue()->and($elsewhere->content)->toContain('public repository')
        ->and($own->isError)->toBeFalse();
});

it('never lets a run in a private repository start a thread in a public one, even one on its list', function () {
    $this->other->update(['github_visibility' => 'public']);
    $this->automation->update(['repository_mode' => 'list', 'repositories' => ['acme/app', 'acme/api']]);
    $run = ($this->run)();

    $result = ($this->startThread)($run, ['repo' => 'acme/api']);

    expect($result->isError)->toBeTrue()->and($result->content)->toContain('acme/api is public')
        ->and(Thread::query()->where('repo', 'acme/api')->exists())->toBeFalse();
});

it('refuses instead of starting when another start holds the lock, so two calls cannot pass the same limit', function () {
    $run = ($this->run)();
    $lock = Mockery::mock(Lock::class);
    $lock->shouldReceive('block')->andThrow(new LockTimeoutException);
    Cache::shouldReceive('lock')->with('automation-start-thread', 60)->andReturn($lock);

    $result = ($this->startThread)($run);

    expect($result->isError)->toBeTrue()->and($result->content)->toContain('Try again')
        ->and(Thread::query()->where('started_by_run_id', $run->id)->exists())->toBeFalse();
});

it('refuses outside a run of an automation', function () {
    $result = app(StartThreadHandler::class)->handle(Thread::factory()->create(), ['title' => 't', 'what' => 'w', 'kind' => 'fix', 'key' => 'k']);

    expect($result->isError)->toBeTrue();
});

it('prints the rules with live limits and the threads earlier runs started', function () {
    $run = ($this->run)();
    ($this->startThread)($run);

    $text = app(HandOffSection::class)->render($run->fresh());

    expect($text)->toContain('Threads in this run: at most 3. This run started 1.')
        ->and($text)->toContain('open at once: at most 5. 1 are open now')
        ->and($text)->toContain('Threads earlier runs started')
        ->and($text)->toContain('key flaky-1, open, no pull request');

    $this->automation->update(['start_mode' => StartMode::Never]);
    expect(app(HandOffSection::class)->render($run->fresh()))->toContain('may not start threads');
});

it('refuses when the outcome level for threads is never, even if the start mode allows it', function () {
    $this->automation->update(['start_mode' => StartMode::ByItself, 'outcomes' => ['threads' => 'never']]);

    expect(($this->startThread)(($this->run)())->content)->toContain('may not start threads');
});

it('refuses once the run has ended', function () {
    $run = ($this->run)();
    $run->forceFill(['state' => AutomationRunState::Result])->save();

    $result = ($this->startThread)($run);

    expect($result->isError)->toBeTrue()->and($result->content)->toContain('still going');
});
