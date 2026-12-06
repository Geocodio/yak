<?php

namespace App\Support;

use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The one place that decides how a stored file the agent produced is handed to a browser. The bytes are not
 * trusted, so every response carries `nosniff`, and anything a browser could run (HTML, SVG, XML, script,
 * unknown types) is sandboxed: HTML may run script only in an opaque origin (`sandbox allow-scripts`, never
 * `allow-same-origin`), and the rest is a download, never rendered inline. Only raster images, video and
 * PDF are shown inline as themselves.
 */
final class ServedFile
{
    private const array MEDIA_TYPES = [
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'mp4' => 'video/mp4',
        'webm' => 'video/webm',
        'pdf' => 'application/pdf',
    ];

    /**
     * Whether the file is safe to show inline: media and PDF as themselves, HTML inside the sandbox.
     */
    public static function isInlineSafe(string $filename): bool
    {
        $extension = self::extension($filename);

        return $extension === 'html' || isset(self::MEDIA_TYPES[$extension]);
    }

    /**
     * @param  array<string, string>  $headers  Extra headers; they win over the defaults.
     */
    public static function response(string $path, string $filename, bool $inline, array $headers = []): BinaryFileResponse
    {
        $response = response()->file($path, [...self::headers($filename), ...$headers]);
        $response->setContentDisposition(...self::disposition($filename, $inline));

        return $response;
    }

    /**
     * The same response for bytes Yak built in memory (a version with ids, a file with the notes script):
     * the headers are the ones `response()` gives, so the sandbox policy cannot differ between the two.
     *
     * @param  array<string, string>  $headers  Extra headers; they win over the defaults.
     */
    public static function streamed(string $contents, string $filename, bool $inline, array $headers = []): StreamedResponse
    {
        $response = response()->stream(function () use ($contents): void {
            echo $contents;
        }, 200, [...self::headers($filename), ...$headers, 'Content-Length' => (string) strlen($contents)]);
        $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition(...self::disposition($filename, $inline)));

        return $response;
    }

    /**
     * @return array<string, string>
     */
    private static function headers(string $filename): array
    {
        $extension = self::extension($filename);
        $isMedia = isset(self::MEDIA_TYPES[$extension]);

        $defaults = [
            'Content-Type' => self::MEDIA_TYPES[$extension] ?? match ($extension) {
                'html' => 'text/html; charset=utf-8',
                'csv' => 'text/csv',
                default => 'application/octet-stream',
            },
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-cache, private',
        ];

        if (! $isMedia) {
            $defaults['Content-Security-Policy'] = $extension === 'html' ? 'sandbox allow-scripts' : 'sandbox';
        }

        return $defaults;
    }

    /**
     * @return array{0: string, 1: string, 2: string}
     */
    private static function disposition(string $filename, bool $inline): array
    {
        return [
            $inline ? 'inline' : 'attachment',
            $filename,
            str_replace('%', '', Str::ascii($filename)),
        ];
    }

    private static function extension(string $filename): string
    {
        return strtolower(pathinfo($filename, PATHINFO_EXTENSION));
    }
}
