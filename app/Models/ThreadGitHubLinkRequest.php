<?php

namespace App\Models;

use Database\Factories\ThreadGitHubLinkRequestFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A card in a thread: Yak needs a person's GitHub account for something it wants to do there, and the person has not
 * linked one. One open card exists per thread and person.
 *
 * @property int $id
 * @property int $thread_id
 * @property int $user_id
 * @property int|null $task_run_id the turn that last asked for the card
 * @property string $reason
 * @property 'open'|'done' $state
 */
class ThreadGitHubLinkRequest extends Model
{
    /** @use HasFactory<ThreadGitHubLinkRequestFactory> */
    use HasFactory;

    protected $table = 'thread_git_hub_link_requests';

    protected $guarded = [];

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
