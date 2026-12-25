<?php

namespace App\Models;

use App\Enums\RepositoryPermission;
use App\Services\Repositories\RepositoryPeople;
use Database\Factories\RepositoryPersonFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One GitHub account that can open a repository on GitHub, as last read there. It is keyed by the GitHub user id, so a
 * person who connects GitHub sees their repositories at once.
 *
 * @property int $repository_id
 * @property int $github_id
 * @property RepositoryPermission $permission
 */
class RepositoryPerson extends Model
{
    /** @use HasFactory<RepositoryPersonFactory> */
    use HasFactory;

    protected $table = 'repository_people';

    protected $guarded = [];

    protected static function booted(): void
    {
        static::saved(fn () => app(RepositoryPeople::class)->forget());
        static::deleted(fn () => app(RepositoryPeople::class)->forget());
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['github_id' => 'integer', 'permission' => RepositoryPermission::class];
    }

    /** @return BelongsTo<Repository, $this> */
    public function repository(): BelongsTo
    {
        return $this->belongsTo(Repository::class);
    }
}
