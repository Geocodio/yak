<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Reported, never thrown: a turn does not start or does not go on, and nothing a person can see explains why.
 */
class TurnStuck extends RuntimeException {}
