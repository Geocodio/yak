<?php

namespace App\Exceptions;

use App\Models\AutomationMemoryVersion;
use RuntimeException;

/**
 * A person saved memory on top of a version that is no longer the current one.
 */
class AutomationMemoryConflict extends RuntimeException
{
    public function __construct(public readonly ?AutomationMemoryVersion $current)
    {
        parent::__construct('The memory changed while you edited it.');
    }
}
