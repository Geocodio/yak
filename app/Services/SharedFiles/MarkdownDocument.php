<?php

namespace App\Services\SharedFiles;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * A shared Markdown file shown as a page: rendered with HTML input stripped and unsafe links dropped, laid out by the
 * `shared-files.markdown` view, and given the same content-derived `data-yak-id` ids as a shared HTML file, so notes
 * pin to its elements. Rendering is deterministic, so the same Markdown always gives the same ids; the result is cached
 * by the Markdown's hash so a page view costs no child process.
 */
final class MarkdownDocument
{
    /** Lists and quotes nested deeper than this render as text, which bounds the tree the id pass walks. */
    private const int MAX_NESTING = 32;

    public static function isMarkdown(string $filename): bool
    {
        return strtolower(pathinfo($filename, PATHINFO_EXTENSION)) === 'md';
    }

    /** Files larger than this are rendered on every view rather than held in the cache. */
    private const int MAX_CACHED_BYTES = 1_048_576;

    public static function render(string $markdown, string $title): string
    {
        if (strlen($markdown) > self::MAX_CACHED_BYTES) {
            return self::build($markdown, $title);
        }

        return Cache::remember('shared-markdown:v1:' . md5($title . "\0" . $markdown), now()->addDay(), fn (): string => self::build($markdown, $title));
    }

    private static function build(string $markdown, string $title): string
    {
        $body = Str::markdown($markdown, [
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
            'max_nesting_level' => self::MAX_NESTING,
        ]);

        return SharedFileIds::add(view('shared-files.markdown', [
            'title' => $title,
            'body' => $body,
            'hasDiagrams' => str_contains($body, 'class="language-mermaid"'),
        ])->render());
    }
}
