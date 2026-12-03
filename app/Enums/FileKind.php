<?php

namespace App\Enums;

/** The kind of file a pull request changes; the first matching rule in case order wins. */
enum FileKind
{
    case Tests;
    case Docs;
    case Migrations;
    case Config;
    case Frontend;
    case Backend;
    case Other;

    public static function forPath(string $path): self
    {
        $directories = '/' . $path;
        $name = basename($path);
        $isRoot = ! str_contains($path, '/');

        return match (true) {
            str_contains($directories, '/tests/') || str_contains($directories, '/__tests__/')
                || preg_match('/\.(test|spec)\./', $name) === 1 || str_ends_with($name, 'Test.php') => self::Tests,
            str_starts_with($path, 'docs/') || str_ends_with($path, '.md') => self::Docs,
            str_contains($directories, '/migrations/') => self::Migrations,
            preg_match('~^(config|\.github|\.yak)/~', $path) === 1
                || ($isRoot && (str_starts_with($name, '.') || preg_match('/\.(json|ya?ml|toml|lock)$/', $name) === 1)) => self::Config,
            preg_match('~^resources/(js|css|views)/~', $path) === 1
                || preg_match('/\.(tsx?|jsx?|vue|s?css)$/', $name) === 1 => self::Frontend,
            preg_match('/\.(php|py|rb|go|rs|java|kt|cs)$/', $name) === 1 => self::Backend,
            default => self::Other,
        };
    }

    public function label(): string
    {
        return $this->name;
    }
}
