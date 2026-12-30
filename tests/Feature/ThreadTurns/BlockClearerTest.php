<?php

use App\Enums\ClaudeAccountStatus;
use App\Enums\ThreadBlockReason;
use App\Models\ClaudeAccount;
use App\Models\Thread;
use App\Services\Threads\ThreadBlockClearer;

function threadTurnsBlockedThread(ClaudeAccount $account, ThreadBlockReason $reason): Thread
{
    return Thread::factory()->create(['claude_account_id' => $account->id, 'blocked_reason' => $reason, 'blocked_at' => now()]);
}

it('keeps each block until its cause is gone', function (): void {
    $limited = ClaudeAccount::factory()->usageLimited(now()->addHour()->toImmutable())->create();
    $invalid = ClaudeAccount::factory()->invalid()->create();
    $usage = threadTurnsBlockedThread($limited, ThreadBlockReason::UsageLimit);
    $account = threadTurnsBlockedThread($invalid, ThreadBlockReason::AccountInvalid);
    $sandbox = threadTurnsBlockedThread(ClaudeAccount::factory()->create(), ThreadBlockReason::WaitingForSandbox);
    $clearer = app(ThreadBlockClearer::class);

    expect($clearer->clearResolved())->toBe(0)
        ->and($usage->refresh()->blocked_reason)->toBe(ThreadBlockReason::UsageLimit)
        ->and($account->refresh()->blocked_reason)->toBe(ThreadBlockReason::AccountInvalid);

    $this->travel(61)->minutes();

    expect($clearer->clearResolved())->toBe(1)
        ->and($usage->refresh()->blocked_reason)->toBeNull()
        ->and($usage->blocked_at)->toBeNull()
        ->and($limited->refresh()->usage_limit_resets_at)->toBeNull()
        ->and($account->refresh()->blocked_reason)->toBe(ThreadBlockReason::AccountInvalid);

    $invalid->forceFill(['status' => ClaudeAccountStatus::Active])->save();

    expect($clearer->clearResolved())->toBe(1)
        ->and($account->refresh()->blocked_reason)->toBeNull()
        ->and($sandbox->refresh()->blocked_reason)->toBe(ThreadBlockReason::WaitingForSandbox);
});

it('clears the account blocks of a rotated account but not a usage limit', function (): void {
    $account = ClaudeAccount::factory()->create();
    $invalid = threadTurnsBlockedThread($account, ThreadBlockReason::AccountInvalid);
    $expired = threadTurnsBlockedThread($account, ThreadBlockReason::AccountExpired);
    $limited = ClaudeAccount::factory()->usageLimited()->create();
    $usage = threadTurnsBlockedThread($limited, ThreadBlockReason::UsageLimit);
    $clearer = app(ThreadBlockClearer::class);

    expect($clearer->clearForAccount($account))->toBe(2)
        ->and($invalid->refresh()->blocked_reason)->toBeNull()
        ->and($expired->refresh()->blocked_reason)->toBeNull()
        ->and($clearer->clearForAccount($limited))->toBe(0)
        ->and($usage->refresh()->blocked_reason)->toBe(ThreadBlockReason::UsageLimit);
});
