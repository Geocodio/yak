<?php

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;
use RuntimeException;

/**
 * The repo has no template to clone a preview from: setup is rebuilding it, or the last setup failed.
 * The preview fails with this reason, and the rebuild after setup starts it again.
 */
class TemplateUnavailable extends RuntimeException implements ShouldntReport {}
