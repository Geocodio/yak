<?php

namespace App\Services\Connections;

use Illuminate\Support\Arr;

/**
 * Reads the one number a check looks at out of the text a connection tool answered. The text is JSON and the path
 * is a dotted path into it (`rows.0.total`); an empty path reads the whole text as a number.
 */
class ConnectionCheckReader
{
    public function number(string $text, string $path): ?float
    {
        $value = trim($path) === '' ? trim($text) : Arr::get(json_decode($text, true) ?? [], trim($path));

        if (is_string($value)) {
            $value = str_replace([',', ' '], '', $value);
        }

        return is_numeric($value) && is_finite((float) $value) ? (float) $value : null;
    }
}
