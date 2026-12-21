<?php

use App\Enums\AutomationEventKind;
use App\Enums\AutomationRunReason;
use App\Enums\AutomationRunState;
use App\Enums\RepositoryMode;
use App\Jobs\Automations\TellAutomationCreatorJob;
use App\Models\Automation;
use App\Models\AutomationEvent;
use App\Models\Repository;
use App\Models\User;
use App\Services\Automations\AutomationAttention;
use App\Services\Automations\AutomationEvents;
use App\Services\Automations\AutomationNotice;
use App\Services\Automations\AutomationOwnership;
use App\Services\Automations\Events\EventOrigin;
use Illuminate\Support\Facades\Queue;

function chainListener(array $kinds = ['pull_request.merged'], array $attributes = []): Automation
{
    return Automation::factory()->active()->event()->create([
        'event_trigger' => ['kinds' => $kinds, 'batch' => 'each'],
        'repository_mode' => RepositoryMode::All,
        'created_by_user_id' => User::factory()->create()->id,
        ...$attributes,
    ]);
}

it('refuses an automation that is already in the chain of an event, and tells its owner', function () {
    Queue::fake();
    Repository::factory()->create(['slug' => 'acme/app']);
    $a = chainListener();
    $b = chainListener();
    $c = chainListener();

    $taken = app(AutomationEvents::class)->record(AutomationEventKind::PullRequestMerged, 'acme/app', ['number' => 1], 'pr-1', originAutomationId: $b->id, triggerDepth: 2, originChain: [$a->id, $b->id]);

    expect($taken)->toBe(1)
        ->and(AutomationEvent::query()->sole())->toMatchArray(['automation_id' => $c->id])
        ->and(AutomationEvent::query()->sole()->origin_chain)->toBe([$a->id, $b->id])
        ->and($a->fresh()->events_dropped)->toBe(1);
    Queue::assertPushed(TellAutomationCreatorJob::class, fn (TellAutomationCreatorJob $job): bool => $job->automationId === $a->id);
});

it('builds the chain from the run that caused the work', function () {
    $a = chainListener();
    $b = chainListener();
    $run = $b->runs()->create(['reason' => AutomationRunReason::Event, 'state' => AutomationRunState::Running, 'trigger_depth' => 1, 'origin_chain' => [$a->id]]);

    expect(app(EventOrigin::class)->forRun($run))->toBe([$b->id, 1, [$a->id, $b->id]]);
});

it('tells each admin by name when the owner leaves, without a copy of the automation', function () {
    $owner = User::factory()->create();
    $admin = User::factory()->admin()->create();
    $automation = Automation::factory()->active()->time()->create(['created_by_user_id' => $owner->id]);
    $notice = $this->mock(AutomationNotice::class);
    $notice->shouldReceive('tellUser')->once()->withArgs(fn (User $told, Automation $about, string $sentence): bool => $told->is($admin) && $about->is($automation) && str_contains($sentence, 'left'));

    app(AutomationOwnership::class)->ownerLeaves($owner);

    expect($automation->fresh()->is_active)->toBeFalse();
});

it('starts the attention clock in a migration and never pauses on the night it starts', function () {
    $old = Automation::factory()->active()->time()->create(['last_attended_at' => null]);
    $seen = Automation::factory()->active()->time()->create(['last_attended_at' => now()->subDays(2)]);
    $seenAt = $seen->last_attended_at;
    $this->travelTo(now()->addDays(30));

    $migration = require base_path('database/migrations/2027_01_08_000002_start_attention_clock_of_existing_automations.php');
    $migration->up();

    expect($old->fresh()->last_attended_at)->not->toBeNull()
        ->and($seen->fresh()->last_attended_at->equalTo($seenAt))->toBeTrue();

    $never = Automation::factory()->active()->time()->create(['last_attended_at' => null]);
    $this->mock(AutomationNotice::class)->shouldIgnoreMissing();

    app(AutomationAttention::class)->pauseUnattended();

    expect($never->fresh()->is_active)->toBeTrue()->and($never->fresh()->last_attended_at)->not->toBeNull();
});

it('never pauses a built-in for nobody looking, as its threads do not count as a look', function () {
    $builtIn = Automation::factory()->active()->time()->create(['built_in' => 'flaky-test', 'created_by_user_id' => null, 'last_attended_at' => now()->subDays(60)]);
    $mine = Automation::factory()->active()->time()->create(['last_attended_at' => now()->subDays(60)]);
    $this->mock(AutomationNotice::class)->shouldIgnoreMissing();

    $paused = app(AutomationAttention::class)->pauseUnattended();

    expect($paused)->toBe(1)->and($builtIn->fresh()->is_active)->toBeTrue()->and($mine->fresh()->is_active)->toBeFalse();
});
