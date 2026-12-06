<?php

namespace App\Services\Threads;

use RuntimeException;

/**
 * A start found its request gone: it was withdrawn, or another start took it, after the caller chose it.
 */
class NothingToStart extends RuntimeException {}
