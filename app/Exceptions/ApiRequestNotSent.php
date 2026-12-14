<?php

namespace App\Exceptions;

use Illuminate\Contracts\Process\ProcessResult;

/**
 * The sandbox could not take the request (its body was not written), so curl never ran and the app
 * saw nothing.
 */
class ApiRequestNotSent extends SandboxCommandFailed
{
    public static function notTaken(string $operation, ProcessResult $result): self
    {
        $failure = parent::for($operation, $result);

        return new self($failure->getMessage(), $failure->getCode());
    }
}
