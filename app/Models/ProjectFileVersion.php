<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One saved state of a project file, with its own copy on the artifacts disk.
 *
 * @property int $project_file_id
 * @property int $version
 * @property string $path
 * @property string $hash
 * @property int $bytes
 * @property int|null $thread_id the main thread of the family that wrote it
 * @property int|null $maker_thread_id the thread itself, which can be a sub-thread
 * @property int|null $user_id
 * @property list<string> $repositories the repositories of the threads that wrote this version and the ones before it
 * @property list<int> $connection_ids the connections whose data these threads had
 * @property CarbonImmutable $created_at
 */
class ProjectFileVersion extends Model
{
    protected $guarded = [];

    protected $attributes = ['repositories' => '[]', 'connection_ids' => '[]'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['repositories' => 'array', 'connection_ids' => 'array', 'created_at' => 'immutable_datetime'];
    }

    /**
     * @return BelongsTo<Thread, $this>
     */
    public function thread(): BelongsTo
    {
        return $this->belongsTo(Thread::class)->withoutGlobalScopes();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
