<?php

namespace App\Models;

use App\DataTransferObjects\SandboxReference;
use App\Enums\SandboxWarmupState;
use Carbon\CarbonImmutable;
use Database\Factories\SandboxWarmupFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A sandbox copied and started while a person types a new thread, held by a lease the browser renews. The thread they
 * start claims it and its first turn adopts the container; an unclaimed one goes when its lease ends.
 *
 * @property int $id
 * @property int $user_id
 * @property int $repository_id
 * @property string|null $sandbox_host
 * @property string $container
 * @property SandboxWarmupState $state
 * @property string|null $template_source
 * @property bool $is_limited
 * @property array<string, int>|null $holders each open composer that holds the sandbox, with when its share of the lease ends (Unix time)
 * @property CarbonImmutable $lease_expires_at
 * @property int|null $thread_id
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
class SandboxWarmup extends Model
{
    /** @use HasFactory<SandboxWarmupFactory> */
    use HasFactory;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'state' => SandboxWarmupState::class,
            'is_limited' => 'boolean',
            'holders' => 'array',
            'lease_expires_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** The main server counts when none is stored. */
    public function sandboxServer(): string
    {
        return $this->sandbox_host ?: SandboxReference::LOCAL;
    }

    public function reference(): SandboxReference
    {
        return new SandboxReference($this->sandboxServer(), $this->container);
    }

    /** @return BelongsTo<Repository, $this> */
    public function repository(): BelongsTo
    {
        return $this->belongsTo(Repository::class);
    }
}
