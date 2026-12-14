<?php

namespace App\Support;

use App\Models\BranchDeployment;
use App\Models\Thread;

/**
 * A preview host split into the stored hostname and the app it addresses.
 * The manifest is not consulted: whether the app is declared is the caller's
 * question.
 */
final readonly class PreviewHost
{
    private const APP_SEPARATOR = '--';

    public function __construct(
        public string $baseHostname,
        public ?string $app,
    ) {}

    public static function resolve(string $host): ?self
    {
        $host = strtolower($host);
        $host = preg_replace('/:\d+$/', '', $host) ?? $host;

        if (self::isStored($host)) {
            return new self($host, null);
        }

        [$label, $rest] = array_pad(explode('.', $host, 2), 2, '');
        $position = strrpos($label, self::APP_SEPARATOR);
        if ($rest === '' || $position === false) {
            return null;
        }

        $app = substr($label, $position + 2);
        $base = substr($label, 0, $position) . '.' . $rest;

        return $app !== '' && self::isStored($base) ? new self($base, $app) : null;
    }

    public static function appHostname(string $baseHostname, ?string $app): string
    {
        if ($app === null) {
            return $baseHostname;
        }

        [$label, $rest] = explode('.', $baseHostname, 2) + [1 => ''];

        return $label . self::APP_SEPARATOR . $app . ($rest === '' ? '' : '.' . $rest);
    }

    /** Whether the app's hostname keeps its first label within the 63 characters DNS allows. */
    public static function appHostnameFits(string $baseHostname, ?string $app): bool
    {
        return strlen(explode('.', self::appHostname($baseHostname, $app))[0]) <= 63;
    }

    private static function isStored(string $host): bool
    {
        return Thread::withoutGlobalScopes()->where('preview_hostname', $host)->exists()
            || BranchDeployment::withoutGlobalScopes()->where('hostname', $host)->exists();
    }
}
