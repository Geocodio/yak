<?php

use App\Enums\AutomationRunReason;
use App\Enums\AutomationRunState;
use App\Http\Middleware\EnsureNotDesktopSession;
use App\Models\Automation;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Models\UserRepositorySetting;
use App\Services\Automations\AutomationRunner;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../Access/Scenarios.php';

beforeEach(function () {
    Queue::fake();
    $this->jane = User::factory()->create();
    $this->admin = User::factory()->admin()->create();
    $this->shared = ClaudeAccount::factory()->system()->create(['is_default' => true]);
    $this->automation = fn (array $more = []): Automation => Automation::factory()->active()->time()->create(['created_by_user_id' => $this->jane->id, ...$more]);
    $this->personal = fn (User $owner): ClaudeAccount => ClaudeAccount::factory()->create(['owner_user_id' => $owner->id, 'is_default' => true]);
    $this->toggle = fn (User $person, Automation $automation, bool $on = true, array $data = []) => $this->actingAs($person)
        ->post(route('automations.toggle', $automation), ['on' => $on, 'revision' => $automation->refresh()->revision(), ...$data]);
    $this->save = fn (User $person, Automation $automation, array $data) => $this->actingAs($person)->patch(route('automations.update', $automation), $data);
});

it('runs only what the person who turned it on agreed to, on an account they may use', function () {
    accessAreaScenarios([
        'allows only the writes that were sent when a person turned it on' => function (): void {
            $automation = ($this->automation)(['is_active' => false, 'allowed_writes' => ['analytics.delete_report']]);

            ($this->toggle)($this->jane, $automation)->assertRedirect();
            expect($automation->refresh()->allowed_writes)->toBe([])->and($automation->is_active)->toBeTrue();

            ($this->toggle)($this->jane, $automation, false);
            expect($automation->refresh())->is_active->toBeFalse()->next_run_at->toBeNull();

            ($this->toggle)($this->jane, $automation, true, ['allowedWrites' => ['analytics.delete_report']]);
            expect($automation->refresh()->allowed_writes)->toBe(['analytics.delete_report']);
        },
        'switches off when somebody else changes what it does, and then acts for who turns it on' => function (): void {
            $automation = ($this->automation)();

            ($this->save)($this->admin, $automation, ['prompt' => 'Delete everything'])->assertRedirect();
            expect($automation->refresh())->is_active->toBeFalse()->next_run_at->toBeNull()->prompt->toBe('Delete everything');

            // Nobody agreed to the new instructions yet, so nobody can run them.
            $this->actingAs($this->admin)->post(route('automations.run-now', $automation), ['revision' => $automation->revision()])
                ->assertSessionHasErrors(['automation' => 'Only the person it acts for can run it while it is off. Turn it on yourself first.']);
            expect($automation->runs()->count())->toBe(0);

            ($this->toggle)($this->admin, $automation);
            expect($automation->refresh())->created_by_user_id->toBe($this->admin->id)->is_active->toBeTrue();
        },
        'stays on when somebody else changes only the name or the people told' => function (): void {
            $automation = ($this->automation)();

            ($this->save)($this->admin, $automation, ['name' => 'New name', 'tellUserIds' => [$this->admin->id]])->assertSessionHasNoErrors();

            expect($automation->refresh())->is_active->toBeTrue()->name->toBe('New name');
        },
        'turns on what a Mac session may turn on, and hands out a call address only outside it' => function (): void {
            [$device] = macWithHeaders(['user_id' => $this->jane->id]);
            $call = Automation::factory()->call()->create(['created_by_user_id' => $this->jane->id, 'is_draft' => false, 'call_token_hash' => null]);
            $time = ($this->automation)(['is_active' => false]);
            $inMacSession = function (Automation $automation, bool $on) use ($device) {
                $this->withSession(['desktop_session' => ['device_id' => $device->id]]);

                return ($this->toggle)($this->jane, $automation, $on);
            };

            $inMacSession($call, true)->assertForbidden()->assertSee(EnsureNotDesktopSession::MESSAGE);
            expect($call->refresh())->is_active->toBeFalse()->call_token_hash->toBeNull();

            $inMacSession($time, true)->assertRedirect();
            expect($time->refresh()->is_active)->toBeTrue();

            $call->update(['is_active' => true]);
            $inMacSession($call, false)->assertRedirect();
            expect($call->refresh()->is_active)->toBeFalse();

            $this->flushSession();
            ($this->toggle)($this->jane, $call)->assertRedirect()->assertSessionHas('callUrl');
            expect($call->refresh()->call_token_hash)->not->toBeNull();
        },
        'gives an admin who may not change a private call automation the access refusal, not the Mac one' => function (): void {
            [$device] = macWithHeaders(['user_id' => $this->admin->id]);
            $automation = Automation::factory()->call()->create(['created_by_user_id' => $this->jane->id, 'is_private' => true, 'claude_account_id' => ($this->personal)($this->jane)->id, 'is_draft' => false]);

            $this->withSession(['desktop_session' => ['device_id' => $device->id]]);

            ($this->toggle)($this->admin, $automation)->assertForbidden()->assertDontSee(EnsureNotDesktopSession::MESSAGE);
            expect($automation->refresh()->is_active)->toBeFalse();
        },
        'does not bring an old call address back after the trigger went away and came back' => function (): void {
            $automation = Automation::factory()->active()->call()->create(['created_by_user_id' => $this->jane->id, 'call_token_hash' => hash('sha256', 'old-address')]);

            ($this->save)($this->jane, $automation, ['trigger' => 'time', 'schedule' => ['every' => 'day', 'at' => '08:00'], 'timezone' => 'UTC']);
            ($this->toggle)($this->jane, $automation, false);
            ($this->toggle)($this->jane, $automation);
            ($this->save)($this->jane, $automation, ['trigger' => 'call']);

            expect($automation->refresh()->call_token_hash)->toBeNull();
            $this->postJson('/webhooks/automations/old-address', [])->assertNotFound();
        },
        'opens a private automation to the team only when its person says so, and moves it to a shared account' => function (): void {
            $priya = User::factory()->create();
            $personal = ($this->personal)($this->jane);
            $automation = ($this->automation)(['is_private' => true, 'claude_account_id' => $personal->id, 'prompt' => 'My private prompt']);
            $rowsOfPriya = fn (): array => $this->actingAs($priya)->get(route('automations.index'))->inertiaProps('automations');

            ($this->save)($this->jane, $automation, ['claudeAccountId' => $this->shared->id])->assertSessionHasNoErrors();
            expect($rowsOfPriya())->toBe([]);

            $automation->refresh()->update(['claude_account_id' => $personal->id]);
            ($this->save)($this->jane, $automation, ['isPrivate' => false])->assertSessionHasNoErrors();

            expect($automation->refresh())->is_private->toBeFalse()->claude_account_id->toBeNull()
                ->and($rowsOfPriya()[0])->toMatchArray(['prompt' => 'My private prompt', 'isPrivate' => false, 'isMine' => false])
                ->and($rowsOfPriya()[0]['runsOn']['account']['name'])->toBe($this->shared->name);
        },
        ...accessAreaRows('keeps an automation for the team off the accounts of a person', ['no shared account is the default', 'her default account', 'her account for the repository'], function (string $change): void {
            $personal = ($this->personal)($this->jane);
            Repository::factory()->create(['slug' => 'acme/app']);
            $automation = ($this->automation)(['is_private' => false, 'repository' => 'acme/app']);

            ($this->save)($this->jane, $automation, ['claudeAccountId' => $personal->id])->assertSessionHasErrors('claudeAccountId');

            match ($change) {
                'no shared account is the default' => $this->shared->update(['is_default' => false]),
                'her default account' => $personal->markDefaultFor($this->jane),
                'her account for the repository' => UserRepositorySetting::query()->create(['user_id' => $this->jane->id, 'repo' => 'acme/app', 'claude_account_id' => $personal->id]),
            };
            $run = app(AutomationRunner::class)->start($automation->refresh(), AutomationRunReason::Time);

            expect($automation->refresh())->is_private->toBeFalse()->claude_account_id->toBeNull()
                ->and($run->thread)->claude_account_id->toBe($this->shared->id)->isPrivate()->toBeFalse();
        }),
        'does not run for the team without a shared account' => function (): void {
            $automation = ($this->automation)(['is_private' => false]);
            $this->shared->delete();

            $run = app(AutomationRunner::class)->start($automation->refresh(), AutomationRunReason::Time);
            expect($run->state)->toBe(AutomationRunState::Failed)->and(Thread::query()->withoutGlobalScopes()->count())->toBe(0);

            $automation->forceFill(['is_active' => false])->save();
            ($this->toggle)($this->jane, $automation)->assertSessionHasErrors('claude_account_id');
            $this->get(route('automations.index'))->assertOk();
        },
        'lets only the person who set it up take it away from the team' => function (): void {
            $priya = User::factory()->create();
            $automation = ($this->automation)(['is_private' => false, 'tell_user_ids' => [$this->jane->id, $priya->id]]);

            ($this->save)($this->admin, $automation, ['isPrivate' => true])->assertSessionHasErrors('isPrivate');
            expect($automation->refresh())->is_private->toBeFalse()->tell_user_ids->toBe([$this->jane->id, $priya->id]);

            ($this->save)($this->jane, $automation, ['isPrivate' => true, 'tellUserIds' => [$priya->id]])->assertSessionHasNoErrors();

            // Only its person is told while it is private.
            expect($automation->refresh())->is_private->toBeTrue()->tell_user_ids->toBe([$this->jane->id])
                ->and($this->actingAs($priya)->get(route('automations.index'))->inertiaProps('automations'))->toBe([]);
        },
        'turns on a proposed draft for whom the card says, in the time zone of the person' => function (): void {
            $thread = Thread::factory()->create(['owner_user_id' => $this->jane->id]);
            $draft = Automation::factory()->create(['thread_id' => $thread->id, 'is_private' => true, 'timezone' => null]);

            ($this->toggle)($this->jane, $draft, true, ['isPrivate' => false, 'timezone' => 'America/New_York'])->assertSessionHasNoErrors();

            expect($draft->refresh())->is_active->toBeTrue()->is_private->toBeFalse()->timezone->toBe('America/New_York');
        },
    ], [$this->jane, $this->admin, $this->shared]);
});
