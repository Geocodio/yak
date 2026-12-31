<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Something outside the review ended its deep run: a deploy, or a kill of the agent process.
 * The plan stays pending, so the next try of the job runs only the deep review.
 */
class DeepReviewInterrupted extends RuntimeException {}
