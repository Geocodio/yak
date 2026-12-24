<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What the sandbox of a thread holds of its keys: the container and address the stand-ins are bound to, and a
 * fingerprint of the content. The row goes when the sandbox starts again, because the keys live in its memory.
 *
 * @property int $id
 * @property int $thread_id
 * @property string $container
 * @property string $container_ip
 * @property string $fingerprint
 */
class ThreadSecretSandbox extends Model
{
    protected $guarded = [];

    /**
     * @return BelongsTo<Thread, $this>
     */
    public function thread(): BelongsTo
    {
        return $this->belongsTo(Thread::class);
    }
}
