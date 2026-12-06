<?php

namespace App\Services\SharedFiles;

use Dom\Element;
use Dom\HTMLDocument;
use Dom\Node;
use Dom\Text;
use SplObjectStorage;
use Throwable;

/**
 * Gives the elements of a shared HTML file stable `data-yak-id` ids that come from the elements' content, so
 * a note pinned to an element finds it again after Claude rewrites the file without its ids.
 *
 * The file comes from Claude's sandbox and is not trusted, and the pass runs inside collections that other threads
 * wait on, so its work is bounded: a file over the byte cap, with more `<` than the tag cap, or whose parsed tree is
 * deeper or larger than the element caps is left as it is. The tag cap bounds the parser's time and memory (the worst
 * file measured at the caps peaks near 55 MB with a 128 MB limit and parses in under a second), and the walk computes
 * every element's text in one bottom-up pass with an explicit stack.
 */
final class SharedFileIds
{
    public const int MAX_BYTES = 5_242_880;

    /** The most `<` characters a file may hold; every element the parser makes costs at least one. */
    public const int MAX_TAGS = 40_000;

    /** The most elements the parsed tree may hold. */
    public const int MAX_ELEMENTS = 20_000;

    /** The deepest nesting the parsed tree may have. */
    public const int MAX_DEPTH = 256;

    /** How many characters of collapsed text the pass keeps per element; more than the 80 an id reads. */
    private const int TEXT_PREFIX = 100;

    private const array SKIPPED_TAGS = ['script', 'style', 'noscript', 'template'];

    /**
     * The file with an id on every element in its body that has none. A file over a cap, or one that does not
     * parse, comes back unchanged.
     */
    public static function add(string $html): string
    {
        $parsed = self::parse($html);

        if ($parsed === null) {
            return $html;
        }

        try {
            $taken = [];

            foreach ($parsed->elements as $element) {
                if ($element->hasAttribute('data-yak-id')) {
                    $taken[(string) $element->getAttribute('data-yak-id')] = true;
                }
            }

            $seen = [];

            foreach ($parsed->elements as $element) {
                if ($element->hasAttribute('data-yak-id')) {
                    continue;
                }

                $base = self::idWithText($element, $parsed->textOf($element));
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

            return $parsed->document->saveHtml();
        } catch (Throwable) {
            return $html;
        }
    }

    /**
     * The file parsed in the HTML namespace with its body's elements and every element's text, or null when the file
     * is over a cap, does not parse or has no body.
     */
    public static function parse(string $html): ?ParsedSharedFile
    {
        if (strlen($html) > self::MAX_BYTES || substr_count($html, '<') > self::MAX_TAGS) {
            return null;
        }

        try {
            $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        } catch (Throwable) {
            return null;
        }

        $root = $document->documentElement;
        $body = $document->body;

        if ($root === null || $body === null) {
            return null;
        }

        /** @var list<array{0: Element, 1: bool}> $walked each element in document order, and whether it may carry an id */
        $walked = [];
        /** @var list<array{0: Element, 1: int, 2: bool, 3: bool}> $stack element, depth, inside body, inside a skipped tag */
        $stack = [[$root, 0, false, false]];

        while ($stack !== []) {
            [$element, $depth, $isInBody, $isSkipped] = array_pop($stack);

            if ($depth > self::MAX_DEPTH || count($walked) >= self::MAX_ELEMENTS) {
                return null;
            }

            $isSkipped = $isSkipped || in_array(strtolower($element->localName), self::SKIPPED_TAGS, true);
            $walked[] = [$element, $isInBody && ! $isSkipped];
            $isChildInBody = $isInBody || $element === $body;

            for ($child = $element->lastElementChild; $child !== null; $child = $child->previousElementSibling) {
                $stack[] = [$child, $depth + 1, $isChildInBody, $isSkipped];
            }
        }

        /** @var SplObjectStorage<Element, string> $prefixes */
        $prefixes = new SplObjectStorage;
        /** @var SplObjectStorage<Element, string> $texts */
        $texts = new SplObjectStorage;

        for ($index = count($walked) - 1; $index >= 0; $index--) {
            $element = $walked[$index][0];
            [$prefix, $isComplete] = self::prefixOfChildren($element, $prefixes);
            $prefixes[$element] = $prefix;
            $texts[$element] = self::finish($prefix, $isComplete);
        }

        $elements = [];

        foreach ($walked as [$element, $mayCarryId]) {
            if ($mayCarryId) {
                $elements[] = $element;
            }
        }

        return new ParsedSharedFile($document, $elements, $texts);
    }

    /**
     * The id an element derives from its tag, its attributes (except `data-yak-id`, `style` and `on*`) and its text.
     */
    public static function idFor(Element $element): string
    {
        return self::idWithText($element, self::textOf($element));
    }

    /**
     * The text of an element's descendants without script, style, noscript and template, whitespace collapsed,
     * the first 80 characters. The notes script computes the same text in the browser. The walk stops once it has
     * enough text, so it costs at most the elements it passes on the way.
     */
    public static function textOf(Element $element): string
    {
        $prefix = '';
        /** @var list<Node> $stack */
        $stack = [];

        for ($child = $element->lastChild; $child !== null; $child = $child->previousSibling) {
            $stack[] = $child;
        }

        while ($stack !== []) {
            $node = array_pop($stack);

            if ($node instanceof Text) {
                $prefix = self::append($prefix, self::collapse($node->data));

                if (mb_strlen($prefix) >= self::TEXT_PREFIX) {
                    return self::finish($prefix, false);
                }

                continue;
            }

            if ($node instanceof Element && ! in_array(strtolower($node->localName), self::SKIPPED_TAGS, true)) {
                for ($child = $node->lastChild; $child !== null; $child = $child->previousSibling) {
                    $stack[] = $child;
                }
            }
        }

        return self::finish($prefix, true);
    }

    /**
     * The element's place as a path of `nth-of-type` steps from `body`, the way the notes script writes it. It finds
     * the element in Claude's own file too, because Yak's copy differs from it only by attributes.
     */
    public static function pathOf(Element $element): string
    {
        $name = strtolower($element->localName);

        if ($name === 'html' || $name === 'body') {
            return $name;
        }

        $steps = [];

        for ($node = $element; $node !== null && strtolower($node->localName) !== 'body'; $node = $node->parentElement) {
            $position = 1;

            for ($sibling = $node->previousElementSibling; $sibling !== null; $sibling = $sibling->previousElementSibling) {
                if ($sibling->localName === $node->localName) {
                    $position++;
                }
            }

            array_unshift($steps, strtolower($node->localName) . ":nth-of-type({$position})");
        }

        return 'body > ' . implode(' > ', $steps);
    }

    /**
     * Whether the file as Claude wrote it gives some element this `data-yak-id`.
     */
    public static function hasId(string $html, string $id): bool
    {
        return preg_match('/\sdata-yak-id\s*=\s*(["\']?)' . preg_quote($id, '/') . '\1(?=[\s\/>])/i', $html) === 1;
    }

    private static function idWithText(Element $element, string $text): string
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

        $key = strtolower($element->localName) . '|' . implode('&', $pairs) . '|' . $text;

        return 'y' . base_convert(hash('crc32b', $key), 16, 36);
    }

    /**
     * The collapsed text of an element's children, from the prefixes already computed for its child elements, cut once
     * it is long enough, and whether it is the whole text.
     *
     * @param  SplObjectStorage<Element, string>  $prefixes
     * @return array{0: string, 1: bool}
     */
    private static function prefixOfChildren(Element $element, SplObjectStorage $prefixes): array
    {
        $prefix = '';

        foreach ($element->childNodes as $child) {
            if ($child instanceof Element) {
                if (in_array(strtolower($child->localName), self::SKIPPED_TAGS, true) || ! $prefixes->offsetExists($child)) {
                    continue;
                }

                $prefix = self::append($prefix, $prefixes[$child]);
            } elseif ($child instanceof Text) {
                $prefix = self::append($prefix, self::collapse($child->data));
            } else {
                continue;
            }

            if (mb_strlen($prefix) >= self::TEXT_PREFIX) {
                return [mb_substr($prefix, 0, self::TEXT_PREFIX), false];
            }
        }

        return [$prefix, true];
    }

    /** Joins two collapsed texts so a space at the seam stays one space. */
    private static function append(string $prefix, string $piece): string
    {
        if (str_ends_with($prefix, ' ') && str_starts_with($piece, ' ')) {
            $piece = substr($piece, 1);
        }

        return $prefix . $piece;
    }

    private static function collapse(string $text): string
    {
        return (string) preg_replace('/\s+/u', ' ', $text);
    }

    /**
     * The first 80 characters of a collapsed text. A cut text keeps its end as it is, because the whole text goes on.
     */
    private static function finish(string $prefix, bool $isComplete): string
    {
        return mb_substr($isComplete ? trim($prefix) : ltrim($prefix), 0, 80);
    }
}
