<?php

use App\Actions\RecordPullRequestOutcome;
use App\Enums\AutomationDraftState;
use App\Enums\AutomationEffectKind;
use App\Enums\BuiltInAutomation;
use App\Enums\GitHubVisibility;
use App\Enums\StartMode;
use App\Enums\TaskMode;
use App\Enums\ThreadStatus;
use App\Models\Automation;
use App\Models\AutomationDraft;
use App\Models\AutomationMemoryVersion;
use App\Models\AutomationRun;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\ThreadView;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Automations\AutomationAttention;
use App\Services\Automations\AutomationMergeRate;
use App\Services\Automations\AutomationOwnership;
use App\Services\Automations\AutomationPrBudget;
use App\Services\Automations\BuiltInAutomations;
use App\Services\Threads\ThreadFactory;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    Mail::fake();
    $this->person = User::factory()->create();
    Repository::factory()->create(['slug' => 'acme/app']);
    $this->shared = ClaudeAccount::factory()->system()->create();
    $this->automation = Automation::factory()->active()->time()->create([
        'created_by_user_id' => $this->person->id, 'repository' => 'acme/app', 'claude_account_id' => $this->shared->id, 'start_mode' => StartMode::Draft,
    ]);
    $this->run = AutomationRun::factory()->create(['automation_id' => $this->automation->id, 'repository' => 'acme/app', 'acts_for_user_id' => $this->person->id, 'thread_id' => Thread::factory()->create(['repo' => 'acme/app'])->id]);
    $this->draft = AutomationDraft::factory()->create(['automation_id' => $this->automation->id, 'automation_run_id' => $this->run->id, 'key' => 'flaky-1', 'title' => 'Fix the flaky test', 'payload' => ['what' => 'Make it stable.', 'repo' => 'acme/app']]);
});

it('starts a draft: a thread for the person it acts for, the draft marked, the effect written', function () {
    $this->actingAs($this->person)->post(route('automations.drafts.start', [$this->automation, $this->draft]))->assertRedirect();

    $thread = Thread::query()->where('automation_key', 'flaky-1')->sole();
    $draft = $this->draft->fresh();
    expect($draft->state)->toBe(AutomationDraftState::Started)
        ->and($draft->thread_id)->toBe($thread->id)
        ->and($draft->decided_by_user_id)->toBe($this->person->id)
        ->and($thread->started_by_run_id)->toBe($this->run->id)
        ->and($this->run->effects()->where('kind', AutomationEffectKind::ThreadStarted)->count())->toBe(1)
        ->and($this->automation->fresh()->last_attended_at)->not->toBeNull();
});

it('does not start a draft twice or after it expired', function () {
    $this->actingAs($this->person)->post(route('automations.drafts.start', [$this->automation, $this->draft]))->assertRedirect();
    $this->actingAs($this->person)->post(route('automations.drafts.start', [$this->automation, $this->draft]))->assertSessionHasErrors('draft');

    $late = AutomationDraft::factory()->create(['automation_id' => $this->automation->id, 'expires_at' => now()->subMinute()]);
    $this->actingAs($this->person)->post(route('automations.drafts.start', [$this->automation, $late]))->assertSessionHasErrors('draft');

    expect(Thread::query()->where('automation_key', 'flaky-1')->count())->toBe(1);
});

it('keeps the draft waiting when the thread cannot start', function () {
    $this->person->delete();

    $this->actingAs(User::factory()->admin()->create())->post(route('automations.drafts.start', [$this->automation, $this->draft]))->assertSessionHasErrors('draft');

    expect($this->draft->fresh()->state)->toBe(AutomationDraftState::Waiting);
});

it('skips a draft and writes the reason into the memory of the repository', function () {
    AutomationMemoryVersion::factory()->create(['automation_id' => $this->automation->id, 'repository' => 'acme/app', 'number' => 3, 'content' => 'Tests are flaky on Mondays.']);

    $this->actingAs($this->person)->post(route('automations.drafts.skip', [$this->automation, $this->draft]), ['reason' => 'Already known'])->assertRedirect();

    $draft = $this->draft->fresh();
    $memory = AutomationMemoryVersion::query()->where('automation_id', $this->automation->id)->orderByDesc('number')->first();
    expect($draft->state)->toBe(AutomationDraftState::Skipped)
        ->and($draft->skip_reason)->toBe('Already known')
        ->and($memory->number)->toBe(4)
        ->and($memory->content)->toStartWith('Tests are flaky on Mondays.')
        ->and($memory->content)->toContain('Fix the flaky test')->toContain('Reason: Already known')
        ->and($memory->sha256)->toBe(hash('sha256', $memory->content));
});

it('skips without a reason and starts the memory when it is empty', function () {
    $this->actingAs($this->person)->post(route('automations.drafts.skip', [$this->automation, $this->draft]))->assertRedirect();

    expect(AutomationMemoryVersion::query()->where('automation_id', $this->automation->id)->sole()->number)->toBe(1);
});

it('notes a skipped draft of a private run without its title, key or reason, since the team reads memory', function () {
    $this->run->forceFill(['thread_id' => Thread::factory()->private($this->person)->create(['repo' => 'acme/app'])->id])->save();

    $this->actingAs($this->person)->post(route('automations.drafts.skip', [$this->automation, $this->draft]), ['reason' => 'Customer asked'])->assertRedirect();

    expect(AutomationMemoryVersion::query()->where('automation_id', $this->automation->id)->sole()->content)
        ->toBe('- A person saw a draft from a private thread and it was skipped');
});

it('notes a skipped draft whose thread is gone without its details, since it may have been private', function () {
    $this->run->forceFill(['thread_id' => null])->save();

    $this->actingAs($this->person)->post(route('automations.drafts.skip', [$this->automation, $this->draft]), ['reason' => 'Customer asked'])->assertRedirect();

    expect(AutomationMemoryVersion::query()->where('automation_id', $this->automation->id)->sole()->content)->not->toContain('Fix the flaky test')->not->toContain('Customer asked');
});

it('leaves drafts of other automations and people who may not change it alone', function () {
    $stranger = User::factory()->create();
    $foreign = AutomationDraft::factory()->create();

    $this->actingAs($this->person)->post(route('automations.drafts.skip', [$this->automation, $foreign]))->assertNotFound();
    $this->actingAs($stranger)->post(route('automations.drafts.skip', [$this->automation, $this->draft]))->assertStatus(403);
});

it('expires drafts after 7 days and notes it in memory', function () {
    $old = AutomationDraft::factory()->create(['automation_id' => $this->automation->id, 'automation_run_id' => $this->run->id, 'title' => 'Old one', 'expires_at' => now()->subHour()]);

    $this->artisan('automations:expire-drafts')->assertSuccessful();

    expect($old->fresh()->state)->toBe(AutomationDraftState::Expired)
        ->and($this->draft->fresh()->state)->toBe(AutomationDraftState::Waiting)
        ->and(AutomationMemoryVersion::query()->where('automation_id', $this->automation->id)->sole()->content)->toContain('Old one')->toContain('expired after 7 days');
});

it('pauses an automation when 3 of its last 5 ended pull requests were closed without a merge', function () {
    $endings = ['merged', 'closed', 'closed', 'merged', 'closed'];

    foreach ($endings as $index => $ending) {
        $thread = Thread::factory()->create(['repo' => 'acme/app', 'started_by_run_id' => $this->run->id]);
        $url = "https://github.com/acme/app/pull/{$index}";
        ThreadRepository::query()->where('thread_id', $thread->id)->delete();
        ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/app', 'pull_request_url' => $url, 'pull_request_state' => 'open']);
        YakTask::factory()->create(['thread_id' => $thread->id, 'pr_url' => $url]);

        app(RecordPullRequestOutcome::class)->record($url, $ending === 'merged', closedAt: now()->subDays(10 - $index));

        $paused = $this->automation->fresh();
        expect($paused->is_active)->toBe($index < 4);
    }

    expect($this->automation->fresh()->paused_reason)->toBe('3 of its last 5 pull requests were closed without a merge.');
});

it('counts only the pull requests that ended after a person turned it back on', function () {
    foreach (['closed', 'closed', 'closed'] as $index => $ending) {
        $thread = Thread::factory()->create(['repo' => 'acme/app', 'started_by_run_id' => $this->run->id]);
        ThreadRepository::query()->where('thread_id', $thread->id)->delete();
        ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/app', 'pull_request_url' => "https://github.com/acme/app/pull/{$index}", 'pull_request_state' => 'closed', 'pull_request_closed_at' => now()->subDays(5)]);
    }
    $this->automation->forceFill(['resumed_at' => now()->subDay()])->save();

    app(AutomationMergeRate::class)->check($this->automation->fresh());

    expect($this->automation->fresh()->is_active)->toBeTrue();
});

it('does not pause for pull requests of another automation or of people', function () {
    $other = AutomationRun::factory()->create();

    foreach (range(1, 3) as $index) {
        $thread = Thread::factory()->create(['repo' => 'acme/app', 'started_by_run_id' => $other->id]);
        $url = "https://github.com/acme/app/pull/{$index}";
        ThreadRepository::query()->where('thread_id', $thread->id)->delete();
        ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/app', 'pull_request_url' => $url, 'pull_request_state' => 'open']);
        app(RecordPullRequestOutcome::class)->record($url, false);
    }

    expect($this->automation->fresh()->is_active)->toBeTrue();
});

it('lets an admin set the pull request budget of a repository and nobody else', function () {
    $repository = Repository::query()->where('slug', 'acme/app')->sole();

    $this->actingAs($this->person)->put(route('repos.automation-budget.update', $repository), ['automation_pr_budget' => 2])->assertForbidden();
    $this->actingAs(User::factory()->admin()->create())->put(route('repos.automation-budget.update', $repository), ['automation_pr_budget' => 0])->assertRedirect();

    expect($repository->fresh()->automation_pr_budget)->toBe(0);
});

it('counts a logged-in view, a reply and a card edit of a run thread as attention', function () {
    $thread = Thread::factory()->create();
    $this->run->forceFill(['thread_id' => $thread->id])->save();
    $thread->forceFill(['automation_run_id' => $this->run->id])->save();
    $started = Thread::factory()->create(['started_by_run_id' => $this->run->id]);

    ThreadView::markSeen($this->person, $thread);
    expect($this->automation->fresh()->last_attended_at)->not->toBeNull();

    $this->automation->forceFill(['last_attended_at' => now()->subDays(5)])->save();
    app(AutomationAttention::class)->attendedThread($this->person, $started);
    expect($this->automation->fresh()->last_attended_at->isToday())->toBeTrue();

    ThreadView::markSeen($this->person, Thread::factory()->create());
});

it('pauses an automation that nobody looked at, and starts the clock for one that was never looked at', function () {
    $stale = Automation::factory()->active()->time()->create(['created_by_user_id' => $this->person->id, 'last_attended_at' => now()->subDays(15)]);
    $fresh = Automation::factory()->active()->time()->create(['created_by_user_id' => $this->person->id, 'last_attended_at' => now()->subDays(13)]);
    $never = Automation::factory()->active()->time()->create(['created_by_user_id' => $this->person->id, 'last_attended_at' => null]);

    $this->artisan('automations:pause-unattended')->assertSuccessful();

    expect($stale->fresh()->is_active)->toBeFalse()
        ->and($stale->fresh()->paused_reason)->toBe('Nobody looked at its work for 14 days.')
        ->and($fresh->fresh()->is_active)->toBeTrue()
        ->and($never->fresh()->is_active)->toBeTrue()
        ->and($never->fresh()->last_attended_at)->not->toBeNull();
});

it('honors the attention days of the automation guardrails', function () {
    $short = Automation::factory()->active()->time()->create(['created_by_user_id' => $this->person->id, 'last_attended_at' => now()->subDays(4), 'guardrails' => ['attention_days' => 3]]);

    $this->artisan('automations:pause-unattended')->assertSuccessful();

    expect($short->fresh()->is_active)->toBeFalse();
});

it('pauses what the person ran when they delete their account and tells admins, silently for a private one', function () {
    $admin = User::factory()->admin()->create();
    $private = Automation::factory()->active()->time()->create(['created_by_user_id' => $this->person->id, 'is_private' => true]);
    $other = Automation::factory()->active()->time()->create(['created_by_user_id' => $admin->id]);

    app(AutomationOwnership::class)->ownerLeaves($this->person);

    expect($this->automation->fresh()->is_active)->toBeFalse()
        ->and($this->automation->fresh()->paused_reason)->toContain('left')
        ->and($private->fresh()->is_active)->toBeFalse()
        ->and($other->fresh()->is_active)->toBeTrue();
});

it('lets an admin adopt an automation whose person left, in one click, in their name', function () {
    $admin = User::factory()->admin()->create();
    $this->automation->forceFill(['is_active' => false, 'is_draft' => false, 'created_by_user_id' => null, 'paused_reason' => 'left'])->save();

    $this->actingAs(User::factory()->create())->post(route('automations.adopt', $this->automation))->assertStatus(403);
    $this->actingAs($admin)->post(route('automations.adopt', $this->automation))->assertRedirect();

    $automation = $this->automation->fresh();
    expect($automation->is_active)->toBeTrue()
        ->and($automation->created_by_user_id)->toBe($admin->id)
        ->and($automation->paused_reason)->toBeNull();
});

it('gives a Call automation a new address when an admin adopts it, and shows it to the admin once', function () {
    $admin = User::factory()->admin()->create();
    $this->automation->forceFill(['trigger' => 'call', 'schedule' => null, 'is_active' => false, 'is_draft' => false, 'created_by_user_id' => null, 'paused_reason' => 'left', 'call_token_hash' => hash('sha256', 'the-caller-token')])->save();

    $response = $this->actingAs($admin)->post(route('automations.adopt', $this->automation))->assertRedirect()->assertSessionHas('callUrl');
    $token = basename((string) $response->getSession()->get('callUrl'));

    expect($this->automation->fresh()->is_active)->toBeTrue()
        ->and($this->automation->fresh()->call_token_hash)->not->toBe(hash('sha256', 'the-caller-token'))->toBe(hash('sha256', $token));
});

it('does not adopt an automation that still has its person', function () {
    $this->actingAs(User::factory()->admin()->create())->post(route('automations.adopt', $this->automation))->assertSessionHasErrors('automation');
});

it('does not adopt a built-in that is switched off', function () {
    $builtIn = app(BuiltInAutomations::class)->row(BuiltInAutomation::CiFailures);
    app(BuiltInAutomations::class)->switch(BuiltInAutomation::CiFailures, false);

    $this->actingAs(User::factory()->admin()->create())->post(route('automations.adopt', $builtIn))->assertSessionHasErrors('automation');

    expect($builtIn->fresh())->is_active->toBeFalse()->created_by_user_id->toBeNull();
});

it('keeps the run and the key of a started thread when the conversation goes on in a new one', function () {
    $thread = Thread::factory()->create(['started_by_run_id' => $this->run->id, 'automation_key' => 'flaky-1']);
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => $thread->repo]);

    $next = app(ThreadFactory::class)->continuing($thread, $task);

    expect($next->started_by_run_id)->toBe($this->run->id)->and($next->automation_key)->toBe('flaky-1');
});

it('refuses to start a draft in a repository the card left, or one that turned public since', function () {
    Repository::factory()->create(['slug' => 'acme/api']);
    $this->automation->update(['repository_mode' => 'list', 'repositories' => ['acme/app']]);
    $elsewhere = AutomationDraft::factory()->create(['automation_id' => $this->automation->id, 'automation_run_id' => $this->run->id, 'key' => 'api-1', 'title' => 'Fix the api', 'payload' => ['what' => 'Fix it.', 'repo' => 'acme/api']]);

    $this->actingAs($this->person)->post(route('automations.drafts.start', [$this->automation, $elsewhere]))->assertSessionHasErrors(['draft' => 'acme/api is no longer one of the repositories of this automation.']);

    $this->automation->update(['repositories' => ['acme/app', 'acme/api']]);
    Repository::query()->where('slug', 'acme/api')->update(['github_visibility' => GitHubVisibility::Public]);

    $this->actingAs($this->person)->post(route('automations.drafts.start', [$this->automation, $elsewhere]))->assertSessionHasErrors('draft');

    expect($elsewhere->fresh()->state)->toBe(AutomationDraftState::Waiting)->and(Thread::query()->where('automation_key', 'api-1')->exists())->toBeFalse();
});

it('counts the private fix threads of other people against the budget, whoever is signed in', function () {
    $owner = User::factory()->create();
    $private = Thread::factory()->private($owner)->create(['repo' => 'acme/app', 'started_by_run_id' => $this->run->id, 'status' => ThreadStatus::Open]);
    YakTask::factory()->create(['thread_id' => $private->id, 'mode' => TaskMode::Fix]);
    ThreadRepository::query()->where('thread_id', $private->id)->update(['pull_request_url' => null]);

    $this->actingAs($this->person);

    expect(app(AutomationPrBudget::class)->used('acme/app'))->toBe(1);
});
