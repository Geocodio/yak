<?php

namespace App\Models;

use App\Enums\SandboxServerState;
use Carbon\CarbonImmutable;
use Database\Factories\SandboxServerFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A server that runs sandboxes. The main server is named `local`.
 *
 * @property int $id
 * @property string $name
 * @property SandboxServerState $state
 * @property int|null $awake_cap
 * @property int|null $review_cap
 * @property bool $accepts_threads
 * @property bool $accepts_reviews
 * @property CarbonImmutable|null $unreachable_since
 * @property CarbonImmutable|null $draining_since
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
class SandboxServer extends Model
{
    /** @use HasFactory<SandboxServerFactory> */
    use HasFactory;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'state' => SandboxServerState::class,
            'accepts_threads' => 'boolean',
            'accepts_reviews' => 'boolean',
            'unreachable_since' => 'immutable_datetime',
            'draining_since' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    public static function isDraining(string $name): bool
    {
        return self::query()->where('name', $name)->where('state', SandboxServerState::Draining)->exists();
    }
}
