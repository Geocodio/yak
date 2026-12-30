<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\DatasetLoginFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One login that a dataset's download command can ask for by name. The value is encrypted and never leaves the server
 * again, except into the data sandbox of an approved dataset.
 *
 * @property int $id
 * @property string $name
 * @property string $value
 * @property int|null $updated_by_user_id
 * @property CarbonImmutable|null $updated_at
 * @property-read User|null $updatedBy
 */
class DatasetLogin extends Model
{
    /** @use HasFactory<DatasetLoginFactory> */
    use HasFactory;

    protected $guarded = [];

    protected $hidden = ['value'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['value' => 'encrypted', 'updated_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by_user_id');
    }
}
