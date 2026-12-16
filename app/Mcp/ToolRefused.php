<?php

namespace App\Mcp;

use RuntimeException;

/**
 * A tool refuses with a sentence that says what to do next; the message is what Claude sees.
 */
final class ToolRefused extends RuntimeException {}
