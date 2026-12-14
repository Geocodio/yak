<?php

use App\Http\Middleware\EnsureNotDesktopSession;
use App\Models\Automation;
use App\Models\ClaudeAccount;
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
