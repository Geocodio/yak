<?php

namespace App\Exceptions;

use Illuminate\Validation\ValidationException;

/**
 * GitHub did not answer while Yak checked a pull request or branch. The web form shows it as a field error (422); the
 * app API answers 503, because the same request can succeed a moment later.
 */
class ExistingWorkUnavailable extends ValidationException
{
    public const MESSAGE = 'GitHub did not answer. Try again in a moment.';
}
