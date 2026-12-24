<?php

namespace App\Support;

/**
 * Where the single-use code of a Mac or a phone may send the web view: a page of this Yak, never another site, a sign-in page or the hand-off itself.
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

        $raw = self::withoutQuery($path);
        $decoded = rawurldecode($raw);

        if (str_contains($raw, '\\') || str_contains($decoded, '\\')) {
            return false;
        }

        // A browser resolves dot segments before it asks, so `/x/../login` is `/login`.
        if (in_array('.', explode('/', $decoded), true) || in_array('..', explode('/', $decoded), true)) {
            return false;
        }

        $location = strtolower(rtrim($decoded, '/'));

        return ! in_array($location, ['/login', '/logout', '/desktop'], true) && ! str_starts_with($location, '/desktop/');
    }

    /**
     * The path without its query string and fragment, which can carry a code or a token and never reach a log.
     */
    public static function withoutQuery(string $path): string
    {
        return (string) strtok($path, '?#');
    }
}
