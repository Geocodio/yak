<?php

namespace App\Models;

use App\Enums\AskSandboxState;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One person's sandbox of one repository for their conversation with Yak. It has no network once the code is in it.
 *
 * @property int $id
 * @property int $user_id
 * @property int $repository_id
 * @property string $container
 * @property int $pull_request_number 0 for the default branch.
 * @property string|null $head_sha The commit of the pull request that the sandbox holds.
 * @property AskSandboxState $state
 * @property CarbonImmutable $last_used_at
 * @property CarbonImmutable $created_at
 */
class AskSandbox extends Model
{
    protected $table = 'ask_sandboxes';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'state' => AskSandboxState::class,
            'last_used_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Repository, $this> */
    public function repository(): BelongsTo
    {
        return $this->belongsTo(Repository::class);
    }
}
