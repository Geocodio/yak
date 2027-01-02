<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * GitHub read a pull request review and refused its content (status 422), for example a comment on a line outside the
 * diff. Sending the same review again does not help; any other failure to post one is not this exception.
 */
final class PullRequestReviewRejected extends RuntimeException {}
