<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A skill or MCP server change that cannot run, with a sentence written for the person who asked. The job shows only this message; a failure of the `claude` command line tool is reported and shown as a fixed sentence.
 */
final class SkillActionRefused extends RuntimeException {}
