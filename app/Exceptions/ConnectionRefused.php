<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A connection call that cannot go on. The message is one sentence that is safe to show to the agent and the person.
 */
final class ConnectionRefused extends RuntimeException {}
