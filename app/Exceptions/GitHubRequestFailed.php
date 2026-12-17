<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * GitHub did not answer a read as the person (a timeout, a rate limit, SAML single sign-on); the message is GitHub's own.
 */
final class GitHubRequestFailed extends RuntimeException {}
