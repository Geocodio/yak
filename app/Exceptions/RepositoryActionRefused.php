<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A repository action that cannot finish, with a sentence written for the person who started it. A repository
 * action job shows only this message; any other exception is reported and shown as a fixed sentence.
 */
final class RepositoryActionRefused extends RuntimeException {}
