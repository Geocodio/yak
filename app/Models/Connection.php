<?php

namespace App\Models;

use App\Enums\ConnectionAccess;
use App\Enums\ConnectionAccountMode;
use App\Enums\ConnectionAuth;
use App\Enums\ConnectionKind;
use App\Models\Concerns\HasPublicId;
use Carbon\CarbonImmutable;
use Database\Factories\ConnectionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A tool server that people in a thread may use. The OAuth client is encrypted and hidden.
 *
 * @property int $id
 * @property string $public_id
 * @property string $name
 * @property string $slug
 * @property string|null $description
 * @property ConnectionKind $kind
 * @property string|null $url
 * @property ConnectionAuth $auth
 * @property ConnectionAccountMode $account_mode
 * @property ConnectionAccess $access
 * @property bool $is_sensitive
 * @property list<string>|null $allowed_tools
 * @property list<array{name: string, description: string, inputSchema: array<string, mixed>, isReadOnly?: bool}>|null $tools
 * @property CarbonImmutable|null $tools_checked_at
 * @property string|null $last_error
 * @property array<string, mixed>|null $oauth_client
 * @property bool $is_active
 * @property int|null $created_by_user_id
 */
class Connection extends Model
{
    /** @use HasFactory<ConnectionFactory> */
    use HasFactory, HasPublicId;

    protected $guarded = [];

    /** @var list<string> */
    protected $hidden = ['oauth_client'];

    /**
     * @return BelongsToMany<User, $this>
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'connection_users');
    }

    /**
     * @return HasMany<ConnectionCredential, $this>
     */
    public function credentials(): HasMany
    {
        return $this->hasMany(ConnectionCredential::class);
    }

    /**
     * @return HasMany<ConnectionCall, $this>
     */
    public function calls(): HasMany
    {
        return $this->hasMany(ConnectionCall::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => ConnectionKind::class,
            'auth' => ConnectionAuth::class,
            'account_mode' => ConnectionAccountMode::class,
            'access' => ConnectionAccess::class,
            'is_sensitive' => 'boolean',
            'is_active' => 'boolean',
            'allowed_tools' => 'array',
            'tools' => 'array',
            'tools_checked_at' => 'immutable_datetime',
            'oauth_client' => 'encrypted:array',
        ];
    }
}
