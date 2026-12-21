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
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/**
 * A tool server that people in a thread may use. The OAuth client is encrypted and hidden. A removed one keeps its row,
 * without any secret, so the threads that read it keep its rules.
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
 * @property CarbonImmutable|null $deleted_at
 */
class Connection extends Model
{
    /** @use HasFactory<ConnectionFactory> */
    use HasFactory, HasPublicId, SoftDeletes;

    protected $guarded = [];

    /** @var list<string> */
    protected $hidden = ['oauth_client'];

    /**
     * Whether it limits who reads what. A server of the host file with its name would go around that limit.
     */
    public function hasRules(): bool
    {
        return $this->is_sensitive || $this->access !== ConnectionAccess::Everyone || $this->account_mode === ConnectionAccountMode::Personal || $this->allowed_tools !== null;
    }

    /**
     * Whether a turn that no person asked for, such as a Sentry alert, can use it.
     */
    public function worksWithoutPerson(): bool
    {
        return $this->account_mode === ConnectionAccountMode::Shared && $this->access === ConnectionAccess::Everyone;
    }

    /**
     * Whether it reads Sentry: by its address, or by its name for a Sentry on a host of its own.
     */
    public function isSentry(): bool
    {
        return Str::is(['*.sentry.dev', '*.sentry.io'], Str::lower((string) parse_url((string) $this->url, PHP_URL_HOST))) || Str::slug($this->name) === 'sentry';
    }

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
            'deleted_at' => 'immutable_datetime',
        ];
    }
}
