<?php

namespace App\Events;

use App\Models\Repository;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A repository that was private or internal on GitHub is public now.
 */
class RepositoryBecamePublic
{
    use Dispatchable;

    public function __construct(public readonly Repository $repository) {}
}
