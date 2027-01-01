<?php

namespace App\Exceptions;

use Illuminate\Contracts\Process\ProcessResult;

/**
 * A new sandbox started but did not answer in time. The template can be the reason, so this says nothing against its server.
 */
class SandboxNotReady extends SandboxCommandFailed
{
    public static function in(string $operation, ProcessResult $result): self
    {
        $failure = SandboxCommandFailed::for($operation, $result);

        return new self($failure->getMessage(), $failure->getCode());
    }
}
