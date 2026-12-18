<?php

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;
use RuntimeException;

/**
 * A repository's own preview command (cold_start, checkout_refresh or
 * .yak/preview.sh) exited non-zero. The person sees it through the preview
 * failure report and the deployment log, so it is not a Yak error to report.
 */
class PreviewCommandFailed extends RuntimeException implements ShouldntReport {}
