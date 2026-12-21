<?php

namespace App\Services\Automations\Steps;

use RuntimeException;

/**
 * A step that could not do its work, with one short line for the person. The run fails with that line.
 */
class StepFailed extends RuntimeException {}
