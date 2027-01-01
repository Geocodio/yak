<?php

namespace App\Models;

use App\Enums\BuildMacState;
use Carbon\CarbonImmutable;
use Database\Factories\BuildMacFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * A Mac that runs builds in macOS VMs. It reports to Yak and takes its orders from the answer.
 *
 * @property int $id
 * @property string $name
 * @property string $token_hash
 * @property BuildMacState $state
 * @property int $slots
 * @property string|null $version
 * @property string|null $macos
 * @property string|null $xcode
 * @property int|null $memory_bytes
 * @property int|null $free_disk_bytes
 * @property string|null $problem
 * @property list<string>|null $vms public ids of the threads whose VM it holds
 * @property CarbonImmutable|null $last_reported_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
class BuildMac extends Model
{
    /** @use HasFactory<BuildMacFactory> */
    use HasFactory;

    /** A Mac that is silent for longer than this stopped answering. */
    public const SILENT_SECONDS = 90;

    /** A Mac with less free disk starts no new VM. */
    public const MIN_FREE_DISK_BYTES = 60 * 1024 ** 3;

    protected $guarded = ['id'];

    /** @var list<string> */
    protected $hidden = ['token_hash'];

    /** @var array<string, mixed> */
    protected $attributes = [
        'state' => 'active',
        'slots' => 1,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'state' => BuildMacState::class,
            'slots' => 'integer',
            'memory_bytes' => 'integer',
            'free_disk_bytes' => 'integer',
            'vms' => 'array',
            'last_reported_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    public static function generateToken(): string
    {
        return 'yakmac_' . Str::random(40);
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    public function answers(): bool
    {
        return $this->last_reported_at?->gte(now()->subSeconds(self::SILENT_SECONDS)) ?? false;
    }

    public function takesWork(): bool
    {
        return $this->state === BuildMacState::Active
            && $this->answers()
            && $this->problem === null;
    }

    public function hasDiskForVm(): bool
    {
        return $this->free_disk_bytes >= self::MIN_FREE_DISK_BYTES;
    }

    /**
     * Whether some run can run here, now or later: in a new VM, or in one that is already there. A Mac that works on a
     * run can, whatever else it reports, because that run ends by its time limit.
     */
    public function canServe(bool $hasActiveRun): bool
    {
        if ($hasActiveRun) {
            return $this->state === BuildMacState::Active && $this->answers();
        }

        return $this->takesWork() && ($this->hasDiskForVm() || $this->vmThreadIds() !== []);
    }

    /**
     * @return list<string>
     */
    public function vmThreadIds(): array
    {
        return $this->vms ?? [];
    }
}
