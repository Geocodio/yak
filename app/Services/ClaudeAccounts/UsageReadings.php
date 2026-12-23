<?php

namespace App\Services\ClaudeAccounts;

use App\Enums\UsageWindow;
use App\Jobs\WarnWeeklyUsageJob;
use App\Models\ClaudeAccount;
use App\Models\ClaudeAccountUsageSample;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Keeps the 5-hour, weekly and Fable readings that every turn's `rate_limit_event`
 * line carries, one row per account, window and 5-minute bucket.
 *
 * The Fable limit comes in `usageScopes` under an id that says nothing of the model: a run on Fable names it as
 * the scope it claimed, and the account keeps that id, so a run on any model then reads it among the others.
 */
class UsageReadings
{
    private const BUCKET_MINUTES = 5;

    private const float WARN_AT = 0.9;

    /**
     * Never throws: a reading that cannot be kept must not break the turn.
     *
     * @param  array<string, mixed>  $line
     * @param  ?string  $model  the model of the run the line came from, as an alias or an id
     */
    public function record(ClaudeAccount|int $account, array $line, CarbonInterface $at, ?string $model = null): void
    {
        try {
            $accountId = $account instanceof ClaudeAccount ? $account->id : $account;
            $rows = $this->rowsFrom($accountId, $line, CarbonImmutable::instance($at));
            $fable = $this->fableRow($accountId, $line, CarbonImmutable::instance($at), $model);

            if ($fable !== null) {
                $rows[] = $fable;
            }

            // The readings come out of a sandbox, so a reset later than the window is long is never believed.
            $latest = [UsageWindow::FiveHour->value => CarbonImmutable::now('UTC')->addHours(6)->toDateTimeString()];
            $longest = ClaudeAccount::latestReset()->utc()->toDateTimeString();
            $rows = array_values(array_filter($rows, fn (array $row): bool => $row['resets_at'] <= ($latest[$row['window']] ?? $longest)));

            if ($rows !== []) {
                ClaudeAccountUsageSample::query()->upsert(
                    $rows,
                    ['claude_account_id', 'window', 'bucket_at'],
                    ['utilisation', 'status', 'resets_at', 'recorded_at'],
                );
                $this->warnWhenWeekRunsOut($accountId, $rows);
            }
        } catch (Throwable $exception) {
            Log::channel('yak')->warning('Usage reading failed', ['error' => $exception->getMessage()]);
        }
    }

    /**
     * Queues one warning for each week in which the account passes the share to warn at. At the limit itself the limit
     * notice tells.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    private function warnWhenWeekRunsOut(int $accountId, array $rows): void
    {
        foreach ($rows as $row) {
            if ($row['window'] !== UsageWindow::SevenDay->value || $row['utilisation'] < self::WARN_AT || $row['utilisation'] >= 1.0) {
                continue;
            }

            $resetsAt = CarbonImmutable::parse((string) $row['resets_at'], 'UTC');

            // Readings of one window can differ by seconds in their reset time.
            if ($resetsAt->isFuture() && Cache::add("weekly-usage-warning:{$accountId}:" . (int) round($resetsAt->getTimestamp() / 3600), true, $resetsAt->addHour())) {
                WarnWeeklyUsageJob::dispatch($accountId, $resetsAt->getTimestamp());
            }
        }
    }

    /**
     * When the limit the account is at resets, by its latest readings, or null when they show no limit reached.
     */
    public function limitResetsAt(ClaudeAccount $account, ?CarbonImmutable $now = null): ?CarbonImmutable
    {
        $now ??= CarbonImmutable::now();
        $resets = [];

        foreach ([UsageWindow::FiveHour, UsageWindow::SevenDay] as $window) {
            $latest = ClaudeAccountUsageSample::query()
                ->where('claude_account_id', $account->id)
                ->where('window', $window)
                ->latest('recorded_at')
                ->first();

            if ($latest !== null && $latest->resets_at->gt($now) && ($latest->utilisation >= 1.0 || $latest->status === 'rejected')) {
                $resets[] = $latest->resets_at;
            }
        }

        return $resets === [] ? null : max($resets);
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

        $rows = [];

        foreach ([UsageWindow::FiveHour, UsageWindow::SevenDay] as $window) {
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
                'bucket_at' => $this->bucket($at)->toDateTimeString(),
                'recorded_at' => $at->utc()->toDateTimeString(),
            ];
        }

        return $rows;
    }

    /**
     * The Fable reading of the line, learning the account's Fable scope from a run on Fable.
     *
     * @param  array<string, mixed>  $line
     * @return array<string, mixed>|null
     */
    private function fableRow(int $accountId, array $line, CarbonImmutable $at, ?string $model): ?array
    {
        $scopes = $line['rate_limit_info']['usageScopes'] ?? null;

        if (($line['type'] ?? null) !== 'rate_limit_event' || ! is_array($scopes)) {
            return null;
        }

        $claimed = is_array($scopes['claimed'] ?? null) ? $scopes['claimed'] : null;
        $claimedId = is_string($claimed['usage_scope'] ?? null) ? $claimed['usage_scope'] : null;
        $scopeId = ClaudeAccount::query()->whereKey($accountId)->value('fable_usage_scope');

        if ($claimedId !== null && $claimedId !== $scopeId && $model !== null && str_contains(strtolower($model), 'fable')) {
            ClaudeAccount::query()->whereKey($accountId)->update(['fable_usage_scope' => $claimedId]);
            $scopeId = $claimedId;
        }

        if (! is_string($scopeId)) {
            return null;
        }

        $others = is_array($scopes['others'] ?? null) ? $scopes['others'] : [];
        $reading = $claimedId === $scopeId ? $claimed : ($others[$scopeId] ?? null);

        if (! is_array($reading) || ! is_numeric($reading['utilization'] ?? null) || ! is_numeric($reading['resets_at'] ?? null)) {
            return null;
        }

        return [
            'claude_account_id' => $accountId,
            'window' => UsageWindow::Fable->value,
            'utilisation' => max(0.0, (float) $reading['utilization']),
            'status' => ($reading['at_limit'] ?? false) === true ? 'rejected' : 'allowed',
            'resets_at' => CarbonImmutable::createFromTimestampUTC((int) $reading['resets_at'])->toDateTimeString(),
            'bucket_at' => $this->bucket($at)->toDateTimeString(),
            'recorded_at' => $at->utc()->toDateTimeString(),
        ];
    }

    private function bucket(CarbonImmutable $at): CarbonImmutable
    {
        return $at->utc()->setTime($at->utc()->hour, intdiv($at->utc()->minute, self::BUCKET_MINUTES) * self::BUCKET_MINUTES);
    }
}
