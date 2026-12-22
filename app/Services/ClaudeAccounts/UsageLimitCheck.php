<?php

namespace App\Services\ClaudeAccounts;

use App\Enums\ThreadBlockReason;
use App\Models\ClaudeAccount;
use App\Models\Thread;
use App\Services\Threads\ThreadBlockClearer;
use Illuminate\Support\Str;
use Throwable;

/**
 * Asks Claude whether an account is still at its usage limit, because a limit can reset before the time Claude reported.
 */
class UsageLimitCheck
{
    public function __construct(
        private readonly HostClaudeTurn $hostTurn,
        private readonly AccountFailureClassifier $classifier,
        private readonly UsageReadings $readings,
        private readonly ThreadBlockClearer $blockClearer,
        private readonly UsageLimitNotice $notice,
    ) {}

    /**
     * Lifts the limit when Claude answers, and takes an earlier reset time when it refuses.
     *
     * @return ?bool whether the account is still at its limit, or null when Claude gave no clear answer and nothing changed
     */
    public function isStillAtLimit(ClaudeAccount $account): ?bool
    {
        $model = $this->modelFor($account);

        try {
            $result = $this->hostTurn->run($account, 'validation-limit-' . Str::lower(Str::random(12)), $model, ['--verbose', '--output-format', 'stream-json']);
        } catch (Throwable) {
            return null;
        }

        $resetsAt = null;
        $isStillAtLimit = null;

        foreach (explode("\n", $result->output()) as $output) {
            $line = json_decode($output, true);

            if (! is_array($line)) {
                continue;
            }

            $this->readings->record($account, $line, now(), $model);
            $resetsAt = AccountFailureClassifier::rateLimitFrom($line)['resetsAt'] ?? $resetsAt;

            if ($this->classifier->classify($line)?->kind === AccountFailureKind::UsageLimit) {
                $isStillAtLimit = true;
            } elseif (($line['type'] ?? null) === 'result' && ($line['is_error'] ?? true) === false) {
                $isStillAtLimit ??= false;
            }
        }

        if ($isStillAtLimit === true) {
            $known = $account->refresh()->usage_limit_resets_at;

            // A later reset can belong to Fable alone, and must not hold back threads on other models.
            if ($resetsAt !== null && ($known === null || $resetsAt->lt($known))) {
                $account->recordUsageLimit($resetsAt);
            }
        } elseif ($isStillAtLimit === false) {
            $this->notice->forget($account);
            // A cover lasts until the reset, which is now.
            $account->forceFill(['covered_by_account_id' => null, 'covered_until' => null])->save();
            $this->blockClearer->clearUsageLimit($account);
        }

        return $isStillAtLimit;
    }

    /**
     * Fable has a limit of its own, so it decides when a thread or a run hit the limit on it: another model could pass and block again.
     */
    private function modelFor(ClaudeAccount $account): string
    {
        $models = Thread::query()
            ->where('claude_account_id', $account->id)
            ->where('blocked_reason', ThreadBlockReason::UsageLimit)
            ->whereNotNull('model')
            ->latest('blocked_at')
            ->pluck('model')
            ->push($account->usage_limit_model)
            ->filter();

        return $models->first(fn (string $model): bool => str_contains($model, 'fable')) ?? $models->first() ?? $account->default_model ?? 'haiku';
    }
}
