<?php

namespace App\Models;

use Database\Factories\UserRepositorySettingFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A person's default Claude account and model for one repository.
 *
 * @property int $user_id
 * @property string $repo
 * @property int|null $claude_account_id
 * @property string|null $model
 * @property string|null $effort
 */
class UserRepositorySetting extends Model
{
    /** @use HasFactory<UserRepositorySettingFactory> */
    use HasFactory;

    protected $guarded = [];

    protected static function booted(): void
    {
        static::saved(fn (self $setting) => Automation::closeThoseOnPersonalAccounts($setting->user_id));
        static::deleted(fn (self $setting) => Automation::closeThoseOnPersonalAccounts($setting->user_id));
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<ClaudeAccount, $this>
     */
    public function claudeAccount(): BelongsTo
    {
        return $this->belongsTo(ClaudeAccount::class);
    }
}
