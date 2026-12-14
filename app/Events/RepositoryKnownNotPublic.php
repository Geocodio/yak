<?php

namespace App\Events;

use App\Models\Repository;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A repository whose visibility was unknown is known now, and it is private or internal on GitHub.
 */
class RepositoryKnownNotPublic
{
    use Dispatchable;

    public function __construct(public readonly Repository $repository) {}
}
