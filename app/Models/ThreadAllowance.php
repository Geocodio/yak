<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\ThreadAllowanceFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A kind of step a person allowed for the rest of a thread, in their own words, until someone removes it.
 *
 * @property int $id
 * @property string $public_id
 * @property int $thread_id
 * @property string $scope
 * @property int $user_id
 * @property int|null $step_hold_id
 * @property CarbonImmutable|null $removed_at
 * @property int|null $removed_by_user_id
 * @property CarbonImmutable|null $ended_at
 * @property int|null $thread_session_id
 */
class ThreadAllowance extends Model
{
    /** @use HasFactory<ThreadAllowanceFactory> */
    use HasFactory;

    use HasUlids;

    protected $guarded = [];

    /**
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['public_id'];
    }

    public function getRouteKeyName(): string
    {
        return 'public_id';
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['removed_at' => 'datetime', 'ended_at' => 'datetime'];
    }

    /**
     * An allowance counts until someone removes it or its Claude session ends.
     *
     * @param  Builder<ThreadAllowance>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->whereNull('removed_at')->whereNull('ended_at');
    }

    /**
     * The scope as it reads after "you may": first letter lower-cased, one closing period dropped.
     */
    public static function phrase(string $scope): string
    {
        $scope = trim($scope);

        if (str_ends_with($scope, '.')) {
            $scope = substr($scope, 0, -1);
        }

        return mb_strtolower(mb_substr($scope, 0, 1)) . mb_substr($scope, 1);
    }
}
