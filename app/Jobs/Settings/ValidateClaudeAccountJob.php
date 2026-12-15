<?php

namespace App\Jobs\Settings;

use App\Enums\ClaudeAccountStatus;
use App\Jobs\Concerns\ReportsToActionRun;
use App\Models\ClaudeAccount;
use App\Services\ClaudeAccounts\ClaudeAccountValidator;
use App\Services\ClaudeAccounts\ClaudeModelCatalog;
use App\Services\Threads\ThreadBlockClearer;
use App\Services\Threads\ThreadTurns;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Proves a Claude key works with a test message (the account row is already saved) and then finishes the
 * account: a new one becomes active and may become the default; a replaced secret swaps in only when it
 * passes. The payload is encrypted because a replacement secret travels in it.
 */
class ValidateClaudeAccountJob implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable, ReportsToActionRun;

    private const CHECK_FAILED_REASON = 'Yak could not finish checking this key. Check it again by replacing the secret.';

    public int $tries = 1;

    public const TIMEOUT_SECONDS = 150;

    public int $timeout = self::TIMEOUT_SECONDS;

    public function __construct(
        public readonly int $accountId,
        public readonly int $actionRunId,
        public readonly bool $makeDefault = false,
        public readonly ?string $replacementSecret = null,
        public readonly ?string $replacementExpiresAt = null,
    ) {
        $this->onQueue('yak-interactive');
    }

    public static function runKind(ClaudeAccount $account): string
    {
        return "claude-account.validate:{$account->id}";
    }

    public function handle(ClaudeAccountValidator $validator, ClaudeModelCatalog $catalog, ThreadBlockClearer $blockClearer, ThreadTurns $turns): void
    {
        $run = $this->pendingRun();

        if ($run === null) {
            return;
        }

        $account = ClaudeAccount::query()->find($this->accountId);

        if ($account === null) {
            $run->fail('The account was removed before the check finished.');

            return;
        }

        $run->heartbeat('Checking the key…');
        $secret = $this->replacementSecret ?? $account->secret;
        $validation = $validator->validate($account->kind, $secret);

        if (! $validation->valid) {
            $reason = str_replace($secret, '[hidden]', $validation->error ?? 'Claude rejected the credential.');

            if ($this->replacementSecret === null) {
                $account->forceFill(['status' => ClaudeAccountStatus::Invalid, 'last_error' => $reason])->save();
            }

            $run->fail($reason);

            return;
        }

        $this->replacementSecret === null ? $this->finishNewAccount($account, $catalog) : $this->finishReplacement($account, $blockClearer, $turns);

        $run->succeed(['connectedAccount' => [
            'name' => $account->name,
            'kind' => $account->kind->value,
            'defaultModel' => $account->default_model,
            'defaultEffort' => $account->default_effort,
            'expiresAt' => $account->expires_at?->toIso8601String(),
        ], 'isReplacement' => $this->replacementSecret !== null]);
    }

    /**
     * A check that crashed or timed out proves nothing, so the account must not stay in Checking: it becomes
     * Invalid with a fixed reason. A replacement secret never touched the account, which keeps its status.
     */
    public function failed(?Throwable $exception): void
    {
        $account = ClaudeAccount::query()->find($this->accountId);

        if ($this->replacementSecret === null && $account?->status === ClaudeAccountStatus::Checking) {
            $account->forceFill(['status' => ClaudeAccountStatus::Invalid, 'last_error' => self::CHECK_FAILED_REASON])->save();
        }

        $this->run()?->fail(self::CHECK_FAILED_REASON);
    }

    private function finishNewAccount(ClaudeAccount $account, ClaudeModelCatalog $catalog): void
    {
        $account->forceFill(['status' => ClaudeAccountStatus::Active, 'validated_at' => now(), 'last_error' => null])->save();

        try {
            $catalog->refresh();
        } catch (Throwable $exception) {
            Log::warning('Claude model catalog refresh failed after adding an account', ['exception' => $exception::class]);
        }

        $isSystem = $account->isSystem();
        $isFirstPersonalAccount = ! $isSystem
            && ClaudeAccount::query()->where('owner_user_id', $account->owner_user_id)->whereKeyNot($account->id)->doesntExist();
        $currentSystemDefault = ClaudeAccount::globalSystemAccount();
        $isFirstUsableSystemAccount = $isSystem && ($currentSystemDefault === null || ! $currentSystemDefault->isUsable());

        if ($this->makeDefault || $isFirstPersonalAccount || $isFirstUsableSystemAccount) {
            $account->markDefaultFor($account->owner);
        }
    }

    private function finishReplacement(ClaudeAccount $account, ThreadBlockClearer $blockClearer, ThreadTurns $turns): void
    {
        $account->forceFill([
            'secret' => $this->replacementSecret,
            'status' => ClaudeAccountStatus::Active,
            'validated_at' => now(),
            'last_error' => null,
            'last_expiry_warning_at' => null,
            'expires_at' => $this->replacementExpiresAt === null ? null : CarbonImmutable::parse($this->replacementExpiresAt),
        ])->save();

        $blockClearer->clearForAccount($account);
        $turns->resumeWaiting();
    }
}
