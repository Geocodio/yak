<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A deep review step failed. The message is the short reason the author sees
 * on the pull request, free of internals.
 */
class DeepReviewFailed extends RuntimeException {}
