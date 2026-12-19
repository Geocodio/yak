<?php

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;
use RuntimeException;

/**
 * A command from the repository's own preview recipe (cold_start, checkout
 * refresh, .yak/preview.sh) exited non-zero. That is a fault of the repo,
 * not of Yak: the person hears about it through the preview repair flow,
 * so it stays out of the error tracker.
 */
class PreviewCommandFailed extends RuntimeException implements ShouldntReport {}
