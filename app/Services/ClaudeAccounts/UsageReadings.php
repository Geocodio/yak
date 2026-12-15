<?php

namespace App\Services\ClaudeAccounts;

use App\Enums\UsageWindow;
use App\Models\ClaudeAccount;
use App\Models\ClaudeAccountUsageSample;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Keeps the 5-hour and weekly readings that every turn's `rate_limit_event`
 * line carries, one row per account, window and 5-minute bucket.
 */
class UsageReadings
{
    private const BUCKET_MINUTES = 5;

    /**
     * Never throws: a reading that cannot be kept must not break the turn.
     *
     * @param  array<string, mixed>  $line
     */
    public function record(ClaudeAccount|int $account, array $line, CarbonInterface $at): void
    {
        try {
            $rows = $this->rowsFrom($account instanceof ClaudeAccount ? $account->id : $account, $line, CarbonImmutable::instance($at));

            if ($rows !== []) {
                ClaudeAccountUsageSample::query()->upsert(
                    $rows,
                    ['claude_account_id', 'window', 'bucket_at'],
                    ['utilisation', 'status', 'resets_at', 'recorded_at'],
                );
            }
        } catch (Throwable $exception) {
            Log::channel('yak')->warning('Usage reading failed', ['error' => $exception->getMessage()]);
        }
    }

    /**
     * @param  array<string, mixed>  $line
     * @return list<array<string, mixed>>
     */
    private function rowsFrom(int $accountId, array $line, CarbonImmutable $at): array
    {
        $windows = $line['rate_limit_info']['unifiedWindows'] ?? null;

        if (($line['type'] ?? null) !== 'rate_limit_event' || ! is_array($windows)) {
            return [];
        }

        $bucket = $at->utc()->setTime($at->utc()->hour, intdiv($at->utc()->minute, self::BUCKET_MINUTES) * self::BUCKET_MINUTES);
        $rows = [];

        foreach (UsageWindow::cases() as $window) {
            $reading = $windows[$window->value] ?? null;

            if (! is_array($reading) || ! is_numeric($reading['utilization'] ?? null) || ! is_numeric($reading['resetsAt'] ?? null)) {
                continue;
            }

            $rows[] = [
                'claude_account_id' => $accountId,
                'window' => $window->value,
                'utilisation' => max(0.0, (float) $reading['utilization']),
                'status' => is_string($reading['status'] ?? null) ? $reading['status'] : 'allowed',
                'resets_at' => CarbonImmutable::createFromTimestampUTC((int) $reading['resetsAt'])->toDateTimeString(),
                'bucket_at' => $bucket->toDateTimeString(),
                'recorded_at' => $at->utc()->toDateTimeString(),
            ];
        }

        return $rows;
    }
}
