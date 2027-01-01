<?php

namespace App\Models;

use App\Enums\MacRunState;
use Carbon\CarbonImmutable;
use Database\Factories\MacRunFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/**
 * One command that a thread runs on a build Mac: the files it sends, and the log and results that come back.
 *
 * @property int $id
 * @property int|null $thread_id
 * @property int $family_thread_id the root thread; a family shares at most one VM
 * @property int|null $task_run_id
 * @property int|null $user_id
 * @property int|null $build_mac_id
 * @property string $command
 * @property string|null $setup
 * @property list<string> $paths
 * @property int $minutes
 * @property MacRunState $state
 * @property int $files_bytes
 * @property string $files_sha256
 * @property int $log_bytes
 * @property int $results_bytes
 * @property int|null $exit_code
 * @property string|null $error
 * @property CarbonImmutable|null $claimed_at
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $stop_requested_at
 * @property CarbonImmutable|null $finished_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
class MacRun extends Model
{
    /** @use HasFactory<MacRunFactory> */
    use HasFactory, Prunable;

    /** A finished run and its files are kept this long. */
    public const KEEP_DAYS = 30;

    protected $guarded = ['id'];

    /** @var array<string, mixed> */
    protected $attributes = [
        'state' => 'waiting',
        'log_bytes' => 0,
        'results_bytes' => 0,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'paths' => 'array',
            'minutes' => 'integer',
            'state' => MacRunState::class,
            'files_bytes' => 'integer',
            'log_bytes' => 'integer',
            'results_bytes' => 'integer',
            'exit_code' => 'integer',
            'claimed_at' => 'immutable_datetime',
            'started_at' => 'immutable_datetime',
            'stop_requested_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<Thread, $this>
     */
    public function thread(): BelongsTo
    {
        return $this->belongsTo(Thread::class)->withoutGlobalScopes();
    }

    /**
     * @return BelongsTo<TaskRun, $this>
     */
    public function taskRun(): BelongsTo
    {
        return $this->belongsTo(TaskRun::class)->withoutGlobalScopes();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<BuildMac, $this>
     */
    public function mac(): BelongsTo
    {
        return $this->belongsTo(BuildMac::class, 'build_mac_id');
    }

    /** The folder of the run on the `artifacts` disk. */
    public function folder(): string
    {
        return "mac-runs/{$this->id}";
    }

    /**
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return static::query()
            ->whereNotNull('finished_at')
            ->where(fn (Builder $query) => $query->where('finished_at', '<', now()->subDays(self::KEEP_DAYS))->orWhereNull('thread_id'));
    }

    protected function pruning(): void
    {
        Storage::disk('artifacts')->deleteDirectory($this->folder());
    }
}
