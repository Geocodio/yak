<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What one thread family has to do with a project file: which version it gave, which one lies in its sandbox and which
 * one Claude read. The row hangs on the main thread.
 *
 * @property int $id
 * @property int $project_file_id
 * @property int $thread_id
 * @property int|null $artifact_id the shared file of the thread that feeds the project file
 * @property int|null $given_version
 * @property int|null $delivered_version
 * @property int|null $read_version
 * @property CarbonImmutable|null $failed_at the file could not be put into the sandbox
 */
class ProjectFileUse extends Model
{
    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['failed_at' => 'immutable_datetime'];
    }

    /**
     * @return BelongsTo<ProjectFile, $this>
     */
    public function file(): BelongsTo
    {
        return $this->belongsTo(ProjectFile::class, 'project_file_id');
    }

    /**
     * @return BelongsTo<Artifact, $this>
     */
    public function artifact(): BelongsTo
    {
        return $this->belongsTo(Artifact::class);
    }

    /**
     * @return BelongsTo<Thread, $this>
     */
    public function thread(): BelongsTo
    {
        return $this->belongsTo(Thread::class)->withoutGlobalScopes();
    }
}
