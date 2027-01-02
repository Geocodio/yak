<?php

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;
use RuntimeException;

/**
 * GitHub does not show Yak the repository: it was deleted, or the GitHub App may not open it. No code can fix that, so
 * it is not reported.
 */
class RepositoryNotOnGitHub extends RuntimeException implements ShouldntReport {}
