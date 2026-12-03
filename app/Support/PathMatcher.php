<?php

namespace App\Support;

/**
 * Matches a file path against a list of fnmatch-style glob patterns.
 *
 * Rules:
 * - Patterns use `*`, `**`, and `?` as in gitignore-style globs.
 * - Matching is anchored to the full path for patterns containing `/`.
 * - Patterns without `/` (e.g. `*.min.js`) match any segment of the path.
 * - Returns true if any pattern matches. Empty pattern list → false.
 * - Throws when a pattern cannot be evaluated, so callers fail closed.
 */
class PathMatcher
{
    /**
     * @param  array<int, string>  $patterns
     */
    public static function matches(string $path, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            $result = self::compile($pattern)($path);

            if ($result === null) {
                throw new \RuntimeException("Could not evaluate glob {$pattern} against {$path}");
            }

            if ($result) {
                return true;
            }
        }

        return false;
    }

    /**
     * Compiles one glob into a matcher that reuses its regex. The matcher
     * returns null when PCRE fails on a path (for example the backtrack
     * limit), so callers can tell "could not check" from "no match".
     *
     * @return \Closure(string): ?bool
     */
    public static function compile(string $pattern): \Closure
    {
        $regex = self::globToRegex($pattern);
        $isAnchored = str_contains($pattern, '/');

        return static function (string $path) use ($regex, $isAnchored): ?bool {
            $result = preg_match($regex, $path);

            if ($result === false) {
                return null;
            }

            if ($result === 1 || $isAnchored) {
                return $result === 1;
            }

            $basenameResult = preg_match($regex, basename($path));

            return $basenameResult === false ? null : $basenameResult === 1;
        };
    }

    /**
     * Pathspecs that exclude the same files as `matches()` does for one pattern, for a diff limited with `-- . <pathspecs>`.
     * A slash-free pattern matches at the root and at any depth, so it gives two. Returns an empty list for a pattern
     * that can match no file path (a leading or trailing slash), and null for one the glob magic cannot express exactly
     * (`**` inside a name, bracket classes, escapes, pathspec magic, empty or dot components); the caller leaves such a pattern out.
     * The files the pathspecs exclude are always a subset of the files `matches()` matches.
     *
     * @return list<string>|null
     */
    public static function gitPathspecs(string $pattern): ?array
    {
        if ($pattern === '' || str_starts_with($pattern, '/') || str_ends_with($pattern, '/')) {
            return [];
        }

        if (preg_match('#\A[A-Za-z0-9_./*?\- ]+\z#', $pattern) !== 1 || str_contains($pattern, '***')) {
            return null;
        }

        $components = explode('/', $pattern);
        $doubleStars = 0;
        foreach ($components as $component) {
            // Git normalises empty and dot components, so such a pathspec could exclude more than the pattern does.
            if (in_array($component, ['', '.', '..'], true)) {
                return null;
            }
            if (str_contains($component, '**') && $component !== '**') {
                return null;
            }
            $doubleStars += $component === '**' ? 1 : 0;
        }
        if ($doubleStars > 1) {
            return null;
        }

        $magic = ':(exclude,glob)';
        if (! str_contains($pattern, '/')) {
            return $pattern === '**' ? [$magic . '**'] : [$magic . $pattern, $magic . '**/' . $pattern];
        }

        // Here `**` stands for `.*` between slashes: one or more directories. The glob magic's own `**`
        // also allows none, so a `**` that is not last becomes `*/**`.
        $last = count($components) - 1;
        foreach ($components as $index => $component) {
            if ($component === '**' && $index !== $last) {
                $components[$index] = '*/**';
            }
        }

        return [$magic . implode('/', $components)];
    }

    private static function globToRegex(string $pattern): string
    {
        $regex = '';
        $length = strlen($pattern);

        for ($i = 0; $i < $length; $i++) {
            $c = $pattern[$i];

            if ($c === '*' && ($pattern[$i + 1] ?? '') === '*') {
                $regex .= '.*';
                $i++;
            } elseif ($c === '*') {
                $regex .= '[^/]*';
            } elseif ($c === '?') {
                $regex .= '[^/]';
            } else {
                $regex .= preg_quote($c, '#');
            }
        }

        return '#^' . $regex . '$#';
    }
}
