<?php

namespace App\Services\SharedFiles;

use Dom\Element;
use Dom\HTMLDocument;
use Dom\Node;
use Dom\Text;
use Throwable;

/**
 * Gives the elements of a shared HTML file stable `data-yak-id` ids that come from the elements' content, so
 * a note pinned to an element finds it again after Claude rewrites the file without its ids.
 */
final class SharedFileIds
{
    public const int MAX_BYTES = 5_242_880;

    private const array SKIPPED_TAGS = ['script', 'style', 'noscript', 'template'];

    /**
     * The file with an id on every element in its body that has none. A file over the size cap, or one that
     * does not parse, comes back unchanged.
     */
    public static function add(string $html): string
    {
        if (strlen($html) > self::MAX_BYTES) {
            return $html;
        }

        try {
            $document = HTMLDocument::createFromString($html, LIBXML_NOERROR | \Dom\HTML_NO_DEFAULT_NS);
            $body = $document->querySelector('body');

            if ($body === null) {
                return $html;
            }

            $elements = [];
            $taken = [];

            foreach ($body->querySelectorAll('*') as $element) {
                if (self::isSkipped($element)) {
                    continue;
                }

                if ($element->hasAttribute('data-yak-id')) {
                    $taken[(string) $element->getAttribute('data-yak-id')] = true;

                    continue;
                }

                $elements[] = $element;
            }

            $seen = [];

            foreach ($elements as $element) {
                $base = self::idFor($element);
                $seen[$base] = ($seen[$base] ?? 0) + 1;
                $number = $seen[$base];
                $candidate = $number === 1 ? $base : "{$base}-{$number}";

                while (isset($taken[$candidate])) {
                    $number++;
                    $candidate = "{$base}-{$number}";
                }

                $seen[$base] = $number;
                $taken[$candidate] = true;
                $element->setAttribute('data-yak-id', $candidate);
            }

            return $document->saveHtml();
        } catch (Throwable) {
            return $html;
        }
    }

    /**
     * The id an element derives from its tag, its attributes (except `data-yak-id`, `style` and `on*`) and its text.
     */
    public static function idFor(Element $element): string
    {
        $attributes = [];

        foreach ($element->attributes as $attribute) {
            $name = strtolower($attribute->name);

            if ($name === 'data-yak-id' || $name === 'style' || str_starts_with($name, 'on')) {
                continue;
            }

            $attributes[$name] = $attribute->value;
        }

        ksort($attributes);

        $pairs = [];
        foreach ($attributes as $name => $value) {
            $pairs[] = "{$name}={$value}";
        }

        $key = strtolower($element->localName) . '|' . implode('&', $pairs) . '|' . self::textOf($element);

        return 'y' . base_convert(hash('crc32b', $key), 16, 36);
    }

    /**
     * The text of an element's descendants without script, style, noscript and template, whitespace collapsed,
     * the first 80 characters. The notes script computes the same text in the browser.
     */
    public static function textOf(Element $element): string
    {
        $text = self::collectText($element);
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        return mb_substr($text, 0, 80);
    }

    private static function collectText(Node $node): string
    {
        $text = '';

        foreach ($node->childNodes as $child) {
            if ($child instanceof Element) {
                if (! in_array(strtolower($child->localName), self::SKIPPED_TAGS, true)) {
                    $text .= self::collectText($child);
                }

                continue;
            }

            if ($child instanceof Text) {
                $text .= $child->data;
            }
        }

        return $text;
    }

    private static function isSkipped(Element $element): bool
    {
        return in_array(strtolower($element->localName), self::SKIPPED_TAGS, true)
            || $element->closest('script, style, noscript, template') !== null;
    }
}
