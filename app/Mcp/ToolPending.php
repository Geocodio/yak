<?php

namespace App\Mcp;

use RuntimeException;

/**
 * A tool throws it when its answer comes later from a job: the thread's router turns it into a pending result.
 */
class ToolPending extends RuntimeException {}
