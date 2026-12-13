<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\ConnectionCredentialFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The secret one person (or everybody, when user_id is null) signs in to a connection with. Encrypted and hidden.
 *
 * @property int $id
 * @property int $connection_id
 * @property int|null $user_id
 * @property array<string, mixed> $secret
 * @property CarbonImmutable|null $expires_at
 * @property CarbonImmutable|null $broken_at
 */
class ConnectionCredential extends Model
{
    /** @use HasFactory<ConnectionCredentialFactory> */
    use HasFactory;

    protected $guarded = [];

    /** @var list<string> */
    protected $hidden = ['secret'];

    /**
     * @return BelongsTo<Connection, $this>
     */
    public function connection(): BelongsTo
    {
        return $this->belongsTo(Connection::class);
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
        return ['secret' => 'encrypted:array', 'expires_at' => 'immutable_datetime', 'broken_at' => 'immutable_datetime'];
    }
}
