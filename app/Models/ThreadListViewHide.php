<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A shared thread list view that one person hid for themselves.
 *
 * @property int $user_id
 * @property int $thread_list_view_id
 */
class ThreadListViewHide extends Model
{
    protected $guarded = [];
}
