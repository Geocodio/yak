<?php

use App\Enums\BuiltInAutomation;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadView;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Automations\AutomationAttention;
use App\Services\Automations\AutomationNotice;
use App\Services\Automations\AutomationOwnership;
use App\Services\Automations\BuiltInAutomations;
use App\Services\Threads\ThreadFactory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    $this->setUpScenario = function (): void {
        Queue::fake();
        Mail::fake();
        $this->person = User::factory()->create(['name' => 'Ada']);
    };
    ($this->setUpScenario)();

    // Each scenario of a test starts from the same empty state, without the cost of another app start.
    $this->nextScenario = function (): void {
        DB::rollBack();
        DB::beginTransaction();
        Cache::flush();
        auth()->forgetGuards();
        session()->flush();
        foreach ([AutomationNotice::class] as $class) {
            app()->forgetInstance($class);
        }
        freezeTestClock();
        ($this->setUpScenario)();
    };
});

function handoffAreaAutomation(array $attributes = []): Automation
{
    return Automation::factory()->active()->time()->create(['created_by_user_id' => test()->person->id, ...$attributes]);
}

function handoffAreaOrphan(array $attributes = []): Automation
{
    Repository::factory()->create(['slug' => 'acme/app']);

    return handoffAreaAutomation([
        'repository' => 'acme/app', 'claude_account_id' => ClaudeAccount::factory()->system()->create()->id,
        'is_active' => false, 'created_by_user_id' => null, 'paused_reason' => 'left', ...$attributes,
    ]);
}

it('counts looks at run threads as attention and pauses what nobody looked at', function (): void {
    (function (): void {
        $automation = handoffAreaAutomation();
        $run = AutomationRun::factory()->create(['automation_id' => $automation->id]);
        $own = Thread::factory()->create(['automation_run_id' => $run->id]);
        $started = Thread::factory()->create(['started_by_run_id' => $run->id]);

        ThreadView::markSeen($this->person, Thread::factory()->create());
        expect($automation->fresh()->last_attended_at)->toBeNull();

        ThreadView::markSeen($this->person, $own);
        expect($automation->fresh()->last_attended_at->equalTo(now()->startOfSecond()))->toBeTrue();

        $automation->forceFill(['last_attended_at' => now()->subDays(5)])->save();
        app(AutomationAttention::class)->attendedThread($this->person, $started);
        expect($automation->fresh()->last_attended_at->equalTo(now()->startOfSecond()))->toBeTrue();
    })->call($this);

    ($this->nextScenario)();
    (function (): void {
        $this->mock(AutomationNotice::class)->shouldIgnoreMissing();
        $stale = handoffAreaAutomation(['last_attended_at' => now()->subDays(14)->subMinute()]);
        $fresh = handoffAreaAutomation(['last_attended_at' => now()->subDays(14)->addMinute()]);
        $never = handoffAreaAutomation(['last_attended_at' => null]);
        $short = handoffAreaAutomation(['last_attended_at' => now()->subDays(4), 'guardrails' => ['attention_days' => 3]]);
        $builtIn = handoffAreaAutomation(['built_in' => 'flaky-test', 'created_by_user_id' => null, 'last_attended_at' => now()->subDays(60)]);

        $this->artisan('automations:pause-unattended')->expectsOutput('Paused 2 automations.')->assertSuccessful();

        expect($stale->fresh())->is_active->toBeFalse()->paused_reason->toBe('Nobody looked at its work for 14 days.')
            ->and($short->fresh())->is_active->toBeFalse()->paused_reason->toBe('Nobody looked at its work for 3 days.')
            ->and($fresh->fresh()->is_active)->toBeTrue()
            ->and($never->fresh())->is_active->toBeTrue()->last_attended_at->not->toBeNull()
            ->and($builtIn->fresh()->is_active)->toBeTrue();
    })->call($this);

    ($this->nextScenario)();
    (function (): void {
        $old = handoffAreaAutomation(['last_attended_at' => null]);
        $seen = handoffAreaAutomation(['last_attended_at' => now()->subDays(2)]);
        $seenAt = $seen->fresh()->last_attended_at;
        $this->travel(30)->days();

        (require base_path('database/migrations/2027_01_08_000002_start_attention_clock_of_existing_automations.php'))->up();

        expect($old->fresh()->last_attended_at)->not->toBeNull()
            ->and($seen->fresh()->last_attended_at->equalTo($seenAt))->toBeTrue();
    })->call($this);

    ($this->nextScenario)();
    (function (): void {
        $run = AutomationRun::factory()->create();
        $thread = Thread::factory()->create(['started_by_run_id' => $run->id, 'automation_key' => 'flaky-1']);

        $next = app(ThreadFactory::class)->continuing($thread, YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => $thread->repo]));

        expect($next)->started_by_run_id->toBe($run->id)->automation_key->toBe('flaky-1');
    })->call($this);
});

it('pauses what a person ran when they leave, and lets only an admin adopt what has nobody', function (): void {
    (function (): void {
        $admin = User::factory()->admin()->create();
        $team = handoffAreaAutomation();
        $private = handoffAreaAutomation(['is_private' => true]);
        $other = handoffAreaAutomation(['created_by_user_id' => $admin->id]);
        $this->mock(AutomationNotice::class)->shouldReceive('tellUser')->once()->withArgs(fn (User $told, Automation $about, string $sentence): bool => $told->is($admin) && $about->is($team) && $sentence === 'paused. Ada left, and it acts in their name. An admin can adopt it.');

        app(AutomationOwnership::class)->ownerLeaves($this->person);

        expect($team->fresh())->is_active->toBeFalse()->paused_reason->toBe('Ada left, and it acts in their name. An admin can adopt it.')->next_run_at->toBeNull()
            ->and($private->fresh()->is_active)->toBeFalse()
            ->and($other->fresh()->is_active)->toBeTrue();
    })->call($this);

    ($this->nextScenario)();
    (function (): void {
        $automation = handoffAreaOrphan(['name' => 'Watch']);
        $admin = User::factory()->admin()->create();

        $this->actingAs(User::factory()->create())->post(route('automations.adopt', $automation))->assertForbidden();
        $this->actingAs($admin)->post(route('automations.adopt', $automation))->assertRedirect()->assertSessionHas('success', 'You adopted Watch. It runs in your name now.')->assertSessionMissing('callUrl');

        $automation->refresh();
        expect($automation)->is_active->toBeTrue()->created_by_user_id->toBe($admin->id)->paused_reason->toBeNull()
            ->last_attended_at->not->toBeNull()->consented_version_id->not->toBeNull()->toBe($automation->current_version_id);
    })->call($this);

    ($this->nextScenario)();
    (function (): void {
        $automation = handoffAreaOrphan(['trigger' => 'call', 'schedule' => null, 'call_token_hash' => hash('sha256', 'the-caller-token')]);

        $response = $this->actingAs(User::factory()->admin()->create())->post(route('automations.adopt', $automation))->assertRedirect()->assertSessionHas('callUrl');

        expect($automation->fresh()->call_token_hash)->not->toBe(hash('sha256', 'the-caller-token'))
            ->toBe(hash('sha256', basename((string) $response->getSession()->get('callUrl'))));
    })->call($this);

    foreach (['has its person' => false, 'is on' => true] as $row) {
        ($this->nextScenario)();
        (function (bool $isActive): void {
            $automation = handoffAreaAutomation(['is_active' => $isActive, ...($isActive ? ['created_by_user_id' => null] : [])]);

            $this->actingAs(User::factory()->admin()->create())->post(route('automations.adopt', $automation))->assertSessionHasErrors('automation');
        })->call($this, ...array_values(is_array($row) ? $row : [$row]));
    }

    ($this->nextScenario)();
    (function (): void {
        $builtIn = app(BuiltInAutomations::class)->row(BuiltInAutomation::CiFailures);
        app(BuiltInAutomations::class)->switch(BuiltInAutomation::CiFailures, false);

        $this->actingAs(User::factory()->admin()->create())->post(route('automations.adopt', $builtIn))->assertSessionHasErrors('automation');

        expect($builtIn->fresh())->is_active->toBeFalse()->created_by_user_id->toBeNull();
    })->call($this);
});
