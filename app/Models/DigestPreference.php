<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\DigestPreferenceFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * When and where a person gets the daily digest of their automations. Nobody gets one until they choose Slack or email.
 *
 * @property int $id
 * @property int $user_id
 * @property bool $is_enabled
 * @property string $send_at Local time as HH:MM.
 * @property string|null $timezone
 * @property string $channel slack or email; the default yak means that the person chose neither
 * @property CarbonImmutable|null $last_sent_on
 * @property User $user
 */
class DigestPreference extends Model
{
    /** @use HasFactory<DigestPreferenceFactory> */
    use HasFactory;

    public const array CHANNELS = ['slack', 'email'];

    protected $guarded = [];

    /** @var array<string, mixed> */
    protected $attributes = ['is_enabled' => true, 'send_at' => '08:00', 'channel' => 'yak'];

    /** Whether a digest goes out at all. */
    public function isSent(): bool
    {
        return $this->is_enabled && in_array($this->channel, self::CHANNELS, true);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['is_enabled' => 'boolean', 'last_sent_on' => 'immutable_date'];
    }
}
