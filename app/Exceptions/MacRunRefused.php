<?php

namespace App\Exceptions;

use RuntimeException;

/** A thread may not queue a Mac run now. The message is a sentence for the agent. */
final class MacRunRefused extends RuntimeException {}
