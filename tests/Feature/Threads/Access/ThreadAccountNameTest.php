<?php

use App\Enums\ThreadBlockReason;
use App\Http\Resources\StackData;
use App\Http\Resources\ThreadComposerData;
use App\Http\Resources\ThreadEnvironmentData;
use App\Http\Resources\ThreadNoticeData;
use App\Models\ClaudeAccount;
use App\Models\Device;
use App\Models\Thread;
use App\Models\User;
use App\Services\Teleport\TeleportPageState;
use App\Services\Teleport\ThreadApiPayload;

it('shows teammates whose account a thread runs on, and the name only to its owner', function () {
    $owner = User::factory()->create(['name' => 'Jane Cooper']);
    $account = ClaudeAccount::factory()->for($owner, 'owner')->create(['name' => 'Secret side project']);
    $thread = Thread::factory()->create(['claude_account_id' => $account->id, 'blocked_reason' => ThreadBlockReason::UsageLimit]);
    $shownTo = fn (User $viewer): string => (string) json_encode([
        ThreadComposerData::for($thread, $viewer),
        ThreadEnvironmentData::build($thread, $viewer),
        ThreadNoticeData::for($thread, $viewer),
        StackData::for($thread, $viewer),
        app(TeleportPageState::class)->for($thread, $viewer),
        app(ThreadApiPayload::class)->build($thread, Device::factory()->for($viewer)->create()),
    ]);

    $teammate = $shownTo(User::factory()->create());
    expect($teammate)->not->toContain('Secret side project')
        ->and(substr_count($teammate, "Jane's account"))->toBe(6)
        ->and(substr_count($shownTo($owner), 'Secret side project'))->toBe(6);

    $account->forceFill(['owner_user_id' => null])->save();
    $thread->unsetRelation('claudeAccount');
    expect(substr_count($shownTo(User::factory()->create()), 'Secret side project'))->toBe(6);
});
