<?php

use App\Http\Middleware\EnsureNotDesktopSession;
use App\Models\Automation;
use App\Models\ClaudeAccount;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    Queue::fake();
    [$this->device] = macWithHeaders();
    $this->person = $this->device->user;
    $this->claudeAccountId = ClaudeAccount::factory()->system()->create()->id;
});

function desktopSessionAutomation(string $trigger, bool $isActive): Automation
{
    $factory = Automation::factory()->{$trigger}();

    return $factory->create([
        'created_by_user_id' => test()->person->id,
        'claude_account_id' => test()->claudeAccountId,
        'daily_limit' => 48,
        'is_active' => $isActive,
        'is_draft' => false,
        'call_token_hash' => null,
    ])->refresh();
}

function toggleAutomationInDesktopSession(Automation $automation, bool $on, bool $isDesktop): TestResponse
{
    $request = test()->actingAs(test()->person);

    if ($isDesktop) {
        $request = $request->withSession(['desktop_session' => ['device_id' => test()->device->id]]);
    }

    return $request->post(route('automations.toggle', $automation), ['on' => $on, 'revision' => $automation->revision()]);
}

it('refuses to turn on a call automation in a Mac session and keeps it as it was', function () {
    $automation = desktopSessionAutomation('call', false);

    toggleAutomationInDesktopSession($automation, true, true)->assertForbidden()->assertSee(EnsureNotDesktopSession::MESSAGE);

    $automation->refresh();
    expect($automation->is_active)->toBeFalse()->and($automation->call_token_hash)->toBeNull();
});

it('turns on a time automation in a Mac session', function () {
    $automation = desktopSessionAutomation('time', false);

    toggleAutomationInDesktopSession($automation, true, true)->assertRedirect();

    expect($automation->refresh()->is_active)->toBeTrue();
});

it('turns off a call automation in a Mac session', function () {
    $automation = desktopSessionAutomation('call', true);

    toggleAutomationInDesktopSession($automation, false, true)->assertRedirect();

    expect($automation->refresh()->is_active)->toBeFalse();
});

it('hands out the call address in a normal session', function () {
    $automation = desktopSessionAutomation('call', false);

    toggleAutomationInDesktopSession($automation, true, false)->assertRedirect()->assertSessionHas('callUrl');

    expect($automation->refresh()->call_token_hash)->not->toBeNull();
});

it('gives an admin who may not change a private call automation the refusal of the access check, not the Mac message', function () {
    $owner = User::factory()->create();
    $account = ClaudeAccount::factory()->create(['owner_user_id' => $owner->id, 'is_default' => true]);
    $automation = Automation::factory()->call()->create([
        'created_by_user_id' => $owner->id, 'is_private' => true, 'claude_account_id' => $account->id, 'daily_limit' => 48, 'is_draft' => false, 'is_active' => false, 'call_token_hash' => null,
    ]);
    $admin = test()->device->user;
    $admin->forceFill(['is_admin' => true])->save();

    $response = test()->actingAs($admin)->withSession(['desktop_session' => ['device_id' => test()->device->id]])
        ->post(route('automations.toggle', $automation), ['on' => true, 'revision' => $automation->revision()]);

    $response->assertForbidden()->assertDontSee(EnsureNotDesktopSession::MESSAGE);
    expect($automation->refresh()->is_active)->toBeFalse();
});

it('does not bring an old call address back to life after the trigger went away and came back', function () {
    $automation = desktopSessionAutomation('call', true);
    $automation->forceFill(['call_token_hash' => hash('sha256', 'old-address')])->save();
    $update = fn (array $data) => test()->actingAs(test()->person)->patch(route('automations.update', $automation), $data)->assertRedirect();

    $update(['trigger' => 'time', 'schedule' => ['every' => 'day', 'at' => '08:00'], 'timezone' => 'UTC']);
    toggleAutomationInDesktopSession($automation->refresh(), false, false);
    toggleAutomationInDesktopSession($automation->refresh(), true, false);
    $update(['trigger' => 'call']);

    expect($automation->refresh()->call_token_hash)->toBeNull();
    $this->postJson('/webhooks/automations/old-address', [])->assertNotFound();
});
