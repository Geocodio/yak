<?php

namespace App\Exceptions;

use Illuminate\Contracts\Process\ProcessResult;

/**
 * Incus refused a command because the container is paused (frozen). A pause can land while work that started on a
 * running sandbox is still going, so callers may treat it as the sandbox being asleep rather than as a fault.
 */
class SandboxFrozen extends SandboxCommandFailed
{
    public static function in(string $operation, ProcessResult $result): self
    {
        $failure = SandboxCommandFailed::for($operation, $result);

        return new self($failure->getMessage(), $failure->getCode());
    }
}
