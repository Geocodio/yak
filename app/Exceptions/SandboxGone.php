<?php

namespace App\Exceptions;

use Illuminate\Contracts\Process\ProcessResult;

/**
 * Incus has no container with this name. A sandbox is deleted before its thread row says so, so work that started on a
 * running sandbox can find it gone; callers may treat that as a deleted sandbox rather than as a fault.
 */
class SandboxGone extends SandboxCommandFailed
{
    public static function in(string $operation, ProcessResult $result): self
    {
        $failure = SandboxCommandFailed::for($operation, $result);

        return new self($failure->getMessage(), $failure->getCode());
    }
}
