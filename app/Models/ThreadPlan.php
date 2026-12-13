<?php

namespace App\Models;

use App\Enums\JointTestState;
use Carbon\CarbonImmutable;
use Database\Factories\ThreadPlanFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The plan a main thread proposed: its parts, the checklist and the joint test.
 *
 * @property int $id
 * @property int $thread_id
 * @property Thread $thread
 * @property string $headline
 * @property bool $waits_for_approval
 * @property bool $needs_joint_test
 * @property CarbonImmutable|null $started_at
 * @property int|null $requested_by_user_id The person who asked for the plan: every part and the joint test work for them.
 * @property int|null $started_by_user_id The person who pressed Start; null for a plan that started by itself.
 * @property JointTestState|null $joint_test_state
 * @property string|null $joint_test_summary
 * @property int $joint_test_tries Test turns in a row that ended without a report.
 * @property list<array{text: string, target: string, repo: ?string, doneAt: ?string, doneByUserId: ?int}>|null $checklist
 */
class ThreadPlan extends Model
{
    /** @use HasFactory<ThreadPlanFactory> */
    use HasFactory;

    protected $guarded = [];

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
    public function startedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'started_by_user_id');
    }

    /**
     * Who the parts and the joint test work for: the person who asked for the plan, whoever pressed Start. A plan
     * that nobody with an account asked for works for the person who pressed Start.
     */
    public function worksFor(): ?User
    {
        $userId = $this->requested_by_user_id ?? $this->started_by_user_id;

        return $userId === null ? null : User::query()->find($userId);
    }

    /**
     * @return HasMany<ThreadPlanPart, $this>
     */
    public function parts(): HasMany
    {
        return $this->hasMany(ThreadPlanPart::class)->orderBy('position');
    }

    /**
     * The parts that count, in merge order: not left out, and not given up by closing their sub-thread before it had a
     * pull request.
     *
     * @return Collection<int, ThreadPlanPart>
     */
    public function currentParts(): Collection
    {
        return $this->parts()->whereNull('left_out_at')->with('childThread.primaryRepository')->get()
            ->reject(fn (ThreadPlanPart $part): bool => $part->childThread?->isOpen() === false && $part->childThread->primaryRepository?->pull_request_url === null)
            ->values();
    }

    public function isStarted(): bool
    {
        return $this->started_at !== null;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'waits_for_approval' => 'boolean',
            'needs_joint_test' => 'boolean',
            'started_at' => 'immutable_datetime',
            'joint_test_state' => JointTestState::class,
            'checklist' => 'array',
        ];
    }
}
