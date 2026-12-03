<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A former slug of a repository, kept so old links and payloads still resolve.
 *
 * @property int $repository_id
 * @property string $slug
 */
class RepositorySlugAlias extends Model
{
    protected $guarded = [];

    /** @return BelongsTo<Repository, $this> */
    public function repository(): BelongsTo
    {
        return $this->belongsTo(Repository::class);
    }
}
