<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\ReviewAddressRoundFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * What one address turn did to one pull request and what follows it: the next review round (`requested`), or none
 * because every fix was Yak's own suggestion applied as written (`skipped`); `done` once the teammates who asked for
 * changes have been asked again.
 *
 * @property int $id
 * @property int $thread_id
 * @property int|null $task_run_id
 * @property string $repo
 * @property int $pr_number
 * @property string $pr_url
 * @property string|null $tier quick or careful
 * @property string $state requested, skipped or done
 * @property string|null $sha
 * @property bool|null $tests_passed
 * @property int $fixed_count
 * @property int $skipped_count
 * @property int $open_count
 * @property list<string>|null $teammates the logins to ask again
 * @property list<string>|null $pushed_shas the commits the server saw the turn push, read from GitHub
 * @property CarbonImmutable|null $rerequested_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class ReviewAddressRound extends Model
{
    /** @use HasFactory<ReviewAddressRoundFactory> */
    use HasFactory;

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tests_passed' => 'boolean',
            'teammates' => 'array',
            'pushed_shas' => 'array',
            'rerequested_at' => 'datetime',
        ];
    }
}
