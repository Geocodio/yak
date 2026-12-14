<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Reported, never thrown: a turn does not start and nothing a person can see explains why.
 */
class TurnStuck extends RuntimeException {}
