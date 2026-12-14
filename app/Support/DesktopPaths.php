<?php

namespace App\Support;

/**
 * Where a Mac's single-use code may send the web view: a page of this Yak, never another site, a sign-in page or the hand-off itself.
 */
final class DesktopPaths
{
    public const MAX_LENGTH = 2048;

    public static function isAllowed(string $path): bool
    {
        if ($path === '' || strlen($path) > self::MAX_LENGTH || $path[0] !== '/') {
            return false;
        }

        // A second slash or a backslash after the first reads as another host to a browser.
        if (isset($path[1]) && ($path[1] === '/' || $path[1] === '\\')) {
            return false;
        }

        if (preg_match('/[\x00-\x1f\x7f]/', $path) === 1) {
            return false;
        }

        $location = strtolower(rtrim(rawurldecode((string) strtok($path, '?#')), '/'));

        return ! in_array($location, ['/login', '/logout', '/desktop'], true) && ! str_starts_with($location, '/desktop/');
    }
}
