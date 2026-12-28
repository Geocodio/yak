<?php

namespace App\Exceptions;

use RuntimeException;

/** The base image on the main server is older than the version that the settings name. */
class BaseImageOutdated extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The base image on the main server is not the version in the settings. Run the full playbook.');
    }
}
