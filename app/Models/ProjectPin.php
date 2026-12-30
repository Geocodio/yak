<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A project a person keeps in their sidebar. Pins are personal: nobody else sees them.
 *
 * @property int $user_id
 * @property int $project_id
 */
class ProjectPin extends Model
{
    protected $guarded = [];
}
