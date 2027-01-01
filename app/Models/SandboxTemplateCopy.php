<?php

namespace App\Models;

use App\Enums\TemplateCopyStatus;
use Carbon\CarbonImmutable;
use Database\Factories\SandboxTemplateCopyFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * One copy of a template container on a server other than the main one.
 *
 * @property int $id
 * @property string $server
 * @property int|null $repository_id null for the base image and for a deleted repository
 * @property string $source
 * @property string $version
 * @property string $container
 * @property TemplateCopyStatus $status
 * @property string|null $error
 * @property int $attempts
 * @property CarbonImmutable|null $last_attempt_at
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $ready_at
 * @property CarbonImmutable|null $replaced_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
class SandboxTemplateCopy extends Model
{
    /** @use HasFactory<SandboxTemplateCopyFactory> */
    use HasFactory;

    protected $guarded = ['id'];

    /** @var array<string, mixed> */
    protected $attributes = ['attempts' => 0];

    protected function casts(): array
    {
        return [
            'status' => TemplateCopyStatus::class,
            'attempts' => 'integer',
            'last_attempt_at' => 'immutable_datetime',
            'started_at' => 'immutable_datetime',
            'ready_at' => 'immutable_datetime',
            'replaced_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * Writes only while the stored row still has the expected status, so a slow writer cannot
     * bring a revoked row back. False when the row changed or is gone.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function updateIfStatus(TemplateCopyStatus $expected, array $attributes): bool
    {
        $isUpdated = self::query()->whereKey($this->getKey())->where('status', $expected)->update($attributes) === 1;

        if ($isUpdated) {
            $this->forceFill($attributes)->syncOriginal();
        }

        return $isUpdated;
    }
}
