<?php

namespace App\Models;

use App\Jobs\RecheckWalkthroughRenderJob;
use App\Jobs\RecordThreadStatesJob;
use App\Models\Concerns\RecordsThreadStates;
use App\Services\Threads\ThreadList;
use Carbon\CarbonImmutable;
use Database\Factories\ArtifactFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * @property int|null $task_run_id
 * @property int|null $kept_from_version
 * @property int|null $width
 * @property int|null $height
 * @property CarbonImmutable|null $created_at
 */
class Artifact extends Model
{
    /** @use HasFactory<ArtifactFactory> */
    use HasFactory;

    use RecordsThreadStates;

    public $timestamps = false;

    protected $guarded = [];

    /**
     * Roles whose files are served by the permanent unsigned image route.
     * Everything else stays behind a signed URL or an authenticated
     * session — the route refuses any other role.
     *
     * @var list<string>
     */
    public const array PUBLIC_ROLES = ['preview', 'thumbnail', 'pr-image'];

    /**
     * Roles the permanent unsigned image route serves: the public roles plus screenshots. A screenshot only
     * has a token while its pull request is open: the description builder issues it and the recorded merge
     * or close revokes it, and a screenshot without a token is not served.
     *
     * @var list<string>
     */
    public const array SERVED_ROLES = [...self::PUBLIC_ROLES, 'screenshot'];

    /**
     * Roles that exist only as inputs to the walkthrough render: the
     * per-shot clips and the poster stills cut from them. They carry
     * `video` and `screenshot` types, so anything selecting on type alone
     * sweeps them up, but they are build artifacts rather than task media
     * a reviewer should browse.
     */
    public const array RENDER_INPUT_ROLES = ['shot', 'still'];

    /**
     * Files Claude made for the person (reports, charts, datasets). They show only in the shared-files UI and
     * never reach the pull request, the walkthrough or the render pipeline.
     */
    public const string SHARED_ROLE = 'shared';

    /**
     * The copy of the last report that a research follow-up gets to read. It is never a report of that follow-up.
     */
    public const string PREVIOUS_REPORT_FILENAME = 'previous-research.html';

    /**
     * The thread of the task, whose state waits on the walkthrough render.
     */
    protected function threadIdForStates(): ?int
    {
        $threadId = YakTask::query()->withoutGlobalScopes()->whereKey($this->yak_task_id)->value('thread_id');

        return $threadId === null ? null : (int) $threadId;
    }

    /**
     * A thread waits for its walkthrough before it asks for review, so a new recording or a finished video moves its state.
     */
    protected function changesThreadStates(): bool
    {
        return $this->wasRecentlyCreated && in_array($this->role, ['script', 'cut'], true);
    }

    /**
     * A new recording also re-checks the thread once the wait for its video has run out, for a render that dies silently.
     */
    protected function dispatchThreadStatePasses(): void
    {
        $threadId = $this->threadIdForStates();
        RecordThreadStatesJob::dispatchFor($threadId);

        if ($threadId !== null && $this->role === 'script') {
            RecheckWalkthroughRenderJob::dispatch($threadId)->delay(now()->addMinutes(ThreadList::RENDER_GRACE_MINUTES + 1));
        }
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
            'shared_at' => 'datetime',
            'render_requested_at' => 'datetime',
            'shared_with_team' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Artifact $artifact): void {
            if (in_array($artifact->role, self::PUBLIC_ROLES, strict: true) && $artifact->public_token === null) {
                $artifact->public_token = (string) Str::ulid();
            }

            if ($artifact->role === self::SHARED_ROLE && $artifact->public_id === null) {
                $artifact->public_id = (string) Str::ulid();
            }
        });
    }

    /**
     * Permanent, unguessable URL for an image a PR body embeds. Null for
     * every other role, and for rows written before the column existed.
     */
    public function publicUrl(): ?string
    {
        if ($this->public_token === null || $this->public_token === '') {
            return null;
        }

        return route('artifacts.public', ['token' => $this->public_token]);
    }

    /**
     * The token of this artifact's permanent link, created when it has none.
     */
    public function issuePublicToken(): string
    {
        if ($this->public_token === null || $this->public_token === '') {
            $this->public_token = (string) Str::ulid();
            $this->save();
        }

        return (string) $this->public_token;
    }

    /**
     * Whether the pull request of this artifact's task conversation is still open: some task of the
     * conversation has a pull request that is neither merged nor closed. A screenshot is served only then.
     */
    public function conversationHasOpenPullRequest(): bool
    {
        $task = YakTask::query()->withoutGlobalScopes()->find($this->yak_task_id);

        return $task !== null && $task->conversationHasOpenPullRequest();
    }

    /**
     * Ends the permanent link: the old URL answers 404 from now on.
     */
    public function revokePublicToken(): void
    {
        if ($this->public_token !== null) {
            $this->public_token = null;
            $this->save();
        }
    }

    /**
     * @param  Builder<Artifact>  $query
     * @return Builder<Artifact>
     */
    public function scopeShared(Builder $query): Builder
    {
        return $query->where('role', self::SHARED_ROLE);
    }

    /**
     * The research reports, without the copies of an earlier report.
     *
     * @param  Builder<Artifact>  $query
     * @return Builder<Artifact>
     */
    public function scopeResearchReports(Builder $query): Builder
    {
        return $query->where('type', 'research')->where('filename', '!=', self::PREVIOUS_REPORT_FILENAME);
    }

    /**
     * What a shared file is, from its extension: `report` (HTML, and Markdown, which Yak renders into a page), `image`,
     * `csv`, `pdf`, `text` or `file`.
     *
     * @return 'report'|'image'|'video'|'csv'|'pdf'|'text'|'file'
     */
    public function sharedKind(): string
    {
        return match (strtolower(pathinfo((string) $this->filename, PATHINFO_EXTENSION))) {
            'html', 'md' => 'report',
            'png', 'jpg', 'jpeg', 'gif', 'webp' => 'image',
            'mp4', 'webm' => 'video',
            'csv' => 'csv',
            'pdf' => 'pdf',
            'txt' => 'text',
            default => 'file',
        };
    }

    /**
     * The number of the newest saved state: 1 until a second version exists. Callers load `versions` first.
     */
    public function currentVersion(): int
    {
        return max(1, (int) $this->versions->max('version'));
    }

    /**
     * Where Yak keeps its own copy of one version of a shared file on the artifacts disk. The stored file at
     * `disk_path` stays what the sandbox had; the copy of an HTML file also carries element ids.
     */
    public function versionPath(int $version): string
    {
        return "{$this->yak_task_id}/shared-versions/{$this->public_id}/{$version}." . strtolower(pathinfo((string) $this->filename, PATHINFO_EXTENSION));
    }

    /**
     * Whether a copy of this version was kept: from `kept_from_version` up to the current version.
     */
    public function hasKeptVersion(int $version): bool
    {
        return $this->kept_from_version !== null
            && $version >= $this->kept_from_version
            && $version <= $this->currentVersion();
    }

    /**
     * @return BelongsTo<YakTask, $this>
     */
    public function task(): BelongsTo
    {
        return $this->belongsTo(YakTask::class, 'yak_task_id');
    }

    /**
     * The saved states of a shared file after its first, oldest first.
     *
     * @return HasMany<ArtifactVersion, $this>
     */
    public function versions(): HasMany
    {
        return $this->hasMany(ArtifactVersion::class)->orderBy('version');
    }

    /**
     * The owning task's public id, which artifact URLs carry in place of the primary key.
     */
    public function taskPublicId(): ?string
    {
        return YakTask::publicIdForKey($this->yak_task_id);
    }

    /**
     * The expiry is rounded up to the hour, so the URL stays the same between page reloads and a playing video keeps playing.
     */
    public function signedUrl(int $expiryDays = 7): string
    {
        return URL::temporarySignedRoute(
            'artifacts.show',
            now()->startOfHour()->addDays($expiryDays)->addHour(),
            ['task' => $this->taskPublicId(), 'filename' => $this->filename]
        );
    }

    /**
     * Derive `role` for rows written before the column existed. Director's
     * Cut artifacts are deliberately left null so they never surface in
     * the `cut()` scope — the tier is gone and its output was never used.
     */
    public static function backfillRoles(): void
    {
        static::query()->whereNull('role')->chunkById(500, function (EloquentCollection $artifacts): void {
            foreach ($artifacts as $artifact) {
                $role = self::roleFor((string) $artifact->type, (string) $artifact->filename);

                if ($role !== null) {
                    $artifact->newQuery()->whereKey($artifact->getKey())->update(['role' => $role]);
                }
            }
        });
    }

    /**
     * Map an artifact's `type` and filename onto its role, or null when the
     * row carries no role (Director's Cut output and unrecognised files).
     *
     * Phase 1 writes `cut`, `thumbnail`, `screenshot`, `raw` and
     * `manifest`; the spec's remaining role vocabulary belongs to the v3
     * shoot/render phases and is introduced with the validator that gives
     * it a purpose.
     *
     * The `director-cut` guard is anchored to the video types so a
     * screenshot whose name merely contains that substring (say
     * `director-cutover.png`) keeps its `screenshot` role.
     */
    public static function roleFor(string $type, string $filename): ?string
    {
        $isVideoType = in_array($type, ['video_cut', 'video', 'video_thumbnail'], strict: true);

        if ($isVideoType && str_contains($filename, 'director-cut')) {
            return null;
        }

        return match ($type) {
            'video_cut' => 'cut',
            'video_thumbnail' => 'thumbnail',
            'screenshot' => 'screenshot',
            'video' => 'raw',
            'file' => match ($filename) {
                'storyboard.json', 'manifest.json' => 'manifest',
                'script.json' => 'script',
                'chapters.json' => 'chapters',
                default => null,
            },
            default => null,
        };
    }

    /**
     * Artifacts are looked up by role, not filename: cuts rendered before
     * v3 are still called `reviewer-cut.mp4` on disk.
     *
     * @param  Builder<Artifact>  $query
     * @return Builder<Artifact>
     */
    public function scopeRole(Builder $query, string $role): Builder
    {
        return $query->where('role', $role);
    }

    /**
     * @param  Builder<Artifact>  $query
     * @return Builder<Artifact>
     */
    public function scopeCut(Builder $query): Builder
    {
        return $query->where('role', 'cut');
    }

    /**
     * @param  Builder<Artifact>  $query
     * @return Builder<Artifact>
     */
    public function scopeThumbnail(Builder $query): Builder
    {
        return $query->where('role', 'thumbnail');
    }

    /**
     * @param  Builder<Artifact>  $query
     * @return Builder<Artifact>
     */
    public function scopePreview(Builder $query): Builder
    {
        return $query->where('role', 'preview');
    }

    /**
     * Raw agent footage: the legacy `walkthrough.webm` and, from phase 2,
     * per-shot clips are `shot` instead.
     *
     * @param  Builder<Artifact>  $query
     * @return Builder<Artifact>
     */
    public function scopeRawFootage(Builder $query): Builder
    {
        return $query->where('role', 'raw');
    }
}
