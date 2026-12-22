<?php

namespace App\Models;

use App\Enums\UsageWindow;
use Carbon\CarbonImmutable;
use Database\Factories\ClaudeAccountUsageSampleFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One reading of an account's 5-hour or weekly usage window, kept per
 * 5-minute bucket.
 *
 * @property int $claude_account_id
 * @property UsageWindow $window
 * @property float $utilisation
 * @property string $status
 * @property CarbonImmutable $resets_at
 * @property CarbonImmutable $bucket_at
 * @property CarbonImmutable $recorded_at
 */
class ClaudeAccountUsageSample extends Model
{
    /** @use HasFactory<ClaudeAccountUsageSampleFactory> */
    use HasFactory, MassPrunable;

    public const RETENTION_DAYS = 365;

    public $timestamps = false;

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'window' => UsageWindow::class,
            'utilisation' => 'float',
            'resets_at' => 'immutable_datetime',
            'bucket_at' => 'immutable_datetime',
            'recorded_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<ClaudeAccount, $this>
     */
    public function claudeAccount(): BelongsTo
    {
        return $this->belongsTo(ClaudeAccount::class);
    }

    /**
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return static::query()->where('recorded_at', '<', now()->subDays(self::RETENTION_DAYS));
    }
}
