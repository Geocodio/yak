<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\OnePasswordVaultFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The one 1Password vault a person lets Yak ask for keys from, and the service account token that reads it.
 *
 * @property int $id
 * @property int $user_id
 * @property string $token
 * @property string|null $vault_id null until the first check worked
 * @property string|null $name
 * @property int|null $items_count
 * @property CarbonImmutable|null $checked_at
 * @property CarbonImmutable|null $broken_at when 1Password refused the token
 */
class OnePasswordVault extends Model
{
    /** @use HasFactory<OnePasswordVaultFactory> */
    use HasFactory;

    protected $guarded = [];

    /** @var list<string> */
    protected $hidden = ['token'];

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isUsable(): bool
    {
        return $this->vault_id !== null && $this->broken_at === null;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['token' => 'encrypted', 'checked_at' => 'immutable_datetime', 'broken_at' => 'immutable_datetime'];
    }
}
