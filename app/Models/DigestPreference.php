<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\DigestPreferenceFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * When and where a person gets the daily digest of their automations.
 *
 * @property int $id
 * @property int $user_id
 * @property bool $is_enabled
 * @property string $send_at Local time as HH:MM.
 * @property string|null $timezone
 * @property string $channel yak, slack or email
 * @property CarbonImmutable|null $last_sent_on
 * @property User $user
 */
class DigestPreference extends Model
{
    /** @use HasFactory<DigestPreferenceFactory> */
    use HasFactory;

    protected $guarded = [];

    /** @var array<string, mixed> */
    protected $attributes = ['is_enabled' => true, 'send_at' => '08:00', 'channel' => 'yak'];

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
