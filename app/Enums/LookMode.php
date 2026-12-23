<?php

namespace App\Enums;

/**
 * Light or dark. It counts for the Yak theme only: every other theme has one side.
 */
enum LookMode: string
{
    case System = 'system';
    case Light = 'light';
    case Dark = 'dark';
}
