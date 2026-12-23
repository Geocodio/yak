<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Reads a list filter from the address. One value (`?repo=acme/app`) and several (`?repo[]=…`) both work, and anything
 * that is not text is dropped, so an old or cut link still opens the page.
 */
final class ListFilter
{
    /**
     * @return list<string>
     */
    public static function values(Request $request, string $key): array
    {
        return array_values(array_unique(array_filter((array) $request->input($key, []), fn (mixed $value): bool => is_string($value) && $value !== '')));
    }
}
