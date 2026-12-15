<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A request for the API client broke a rule. The message is a sentence for a
 * person and names the field and the limit.
 */
class ApiRequestRefused extends RuntimeException {}
