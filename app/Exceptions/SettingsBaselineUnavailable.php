<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * GitHub did not give the settings file that a thread's session is judged by.
 */
final class SettingsBaselineUnavailable extends RuntimeException {}
