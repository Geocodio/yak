<?php

namespace App\Services\SharedFiles;

use Closure;
use Dom\Element;
use Dom\HTMLDocument;
use Dom\Node;
use Dom\Text;
use SplObjectStorage;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Gives the elements of a shared HTML file stable `data-yak-id` ids that come from the elements' content, so
 * a note pinned to an element finds it again after Claude rewrites the file without its ids.
 *
 * The file comes from Claude's sandbox and is not trusted, and the pass runs inside collections that other threads
 * wait on. The caps on the text (bytes and `<`) and on the parsed tree (elements and depth) do not bound the parser's
 * memory: formatting tags left open are rebuilt inside every following block, and every attribute costs memory. So
 * `add` runs the pass in a child PHP process with its own memory limit and timeout, and a file the child cannot
 * finish is left as it is. The child parses the copy it writes before it returns it, so a kept copy with ids is one
 * whose parse the child finished within its limit, and `parse` may read that copy in this process; a copy the child
 * refused is the file's own bytes and is not parsed here.
 */
final class SharedFileIds
{
    public const int MAX_BYTES = 33_554_432;

    /** The most `<` characters a file may hold. It does not bound the elements the parser builds; the child's memory limit does. */
    public const int MAX_TAGS = 40_000;

    /** The most elements the parsed tree may hold. */
    public const int MAX_ELEMENTS = 20_000;

    /** The deepest nesting the parsed tree may have. */
    public const int MAX_DEPTH = 256;

    /** How many characters of collapsed text the pass keeps per element; more than the 80 an id reads. */
    private const int TEXT_PREFIX = 100;

    /**
     * The child's memory limit. The child holds the file's tree and the tree of its own output at once. A 31 MB file
     * whose bulk is paragraphs peaks near 160 MB. A file whose bulk is one inline `<script>` needs far more, and from
     * about 24 MB the child runs out of this limit: that file is kept without ids.
     */
    public const string PASS_MEMORY_LIMIT = '512M';

    /**
     * The memory limit `withParseMemory` gives this process while it parses and uses a file. A copy the child returns
     * parses within about half of the child's limit, and a 31 MB report parses within about 115 MB: both more than a
     * booted app has left under the default 128 MB.
     */
    public const string PARSE_MEMORY_LIMIT = '512M';

    public const int PASS_TIMEOUT_SECONDS = 30;

    private const array SKIPPED_TAGS = ['script', 'style', 'noscript', 'template'];

    /**
     * The file with an id on every element in its body that has none, computed in a child PHP process. A file over a
     * cap, one that does not parse, and one the child cannot finish within its memory limit and timeout come back
     * unchanged.
     */
    public static function add(string $html): string
    {
        if (strlen($html) > self::MAX_BYTES || substr_count($html, '<') > self::MAX_TAGS) {
            return $html;
        }

        $php = (new PhpExecutableFinder)->find(false);

        if ($php === false) {
            return $html;
        }

        $script = 'require ' . var_export(__DIR__ . '/ParsedSharedFile.php', true) . ';'
            . 'require ' . var_export(__FILE__, true) . ';'
            . 'echo ' . self::class . '::addInThisProcess(stream_get_contents(STDIN));';
        $process = new Process([$php, '-d', 'memory_limit=' . self::PASS_MEMORY_LIMIT, '-d', 'display_errors=stderr', '-r', $script], null, null, $html, self::PASS_TIMEOUT_SECONDS);

        try {
            $process->run();
        } catch (Throwable) {
            return $html;
        }

        $output = $process->getOutput();

        return $process->isSuccessful() && $output !== '' ? $output : $html;
    }

    /**
     * Writes the file at `$sourcePath` to `$targetPath` with an id on every element in its body that has none, and
     * returns whether ids were added. The child process reads the source and writes the target, so this process never
     * holds the bytes. A file over a cap, one that does not parse, and one the child cannot finish within its memory
     * limit and timeout is copied to the target as it is.
     */
    public static function addToFile(string $sourcePath, string $targetPath): bool
    {
        $php = (new PhpExecutableFinder)->find(false);
        $size = @filesize($sourcePath);

        if ($php !== false && $size !== false && $size <= self::MAX_BYTES) {
            $script = 'require ' . var_export(__DIR__ . '/ParsedSharedFile.php', true) . ';'
                . 'require ' . var_export(__FILE__, true) . ';'
                . 'exit(' . self::class . '::addFileInThisProcess($argv[1], $argv[2]) ? 0 : 3);';
            $process = new Process([$php, '-d', 'memory_limit=' . self::PASS_MEMORY_LIMIT, '-d', 'display_errors=stderr', '-r', $script, '--', $sourcePath, $targetPath], null, null, null, self::PASS_TIMEOUT_SECONDS);

            try {
                $process->run();

                if ($process->isSuccessful()) {
                    return true;
                }
            } catch (Throwable) {
            }
        }

        copy($sourcePath, $targetPath);

        return false;
    }

    /**
     * The pass of `addToFile` in this process, without its memory bound. Only the child process of `addToFile` calls
     * it. It writes the target and returns true only when it added ids.
     */
    public static function addFileInThisProcess(string $sourcePath, string $targetPath): bool
    {
        $html = file_get_contents($sourcePath);

        if ($html === false) {
            return false;
        }

        $result = self::addInThisProcess($html);

        return $result !== $html && file_put_contents($targetPath, $result) !== false;
    }

    /**
     * The pass of `add` in this process, without its memory bound. Only the child process of `add` calls it. It parses
     * its own output again while the first tree is still held, because a written file does not always parse into the
     * tree it was written from, and returns the file unchanged when that parse fails.
     */
    public static function addInThisProcess(string $html): string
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

            $written = $parsed->document->saveHtml();

            return self::parse($written) === null ? $html : $written;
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

    /**
     * Runs the work with this process's memory limit raised to `PARSE_MEMORY_LIMIT`, and puts the earlier limit back
     * when the work returns. Every `parse` in this process, and every use of the tree it returns, belongs inside the
     * work: the tree is freed by then, so the earlier limit can be set again. An unlimited or higher limit stays.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public static function withParseMemory(Closure $work): mixed
    {
        $previousLimit = (string) ini_get('memory_limit');
        self::raiseMemoryLimitTo(self::PARSE_MEMORY_LIMIT);

        try {
            return $work();
        } finally {
            // PHP refuses a limit below the current usage with a warning, which must not replace the result.
            @ini_set('memory_limit', $previousLimit);
        }
    }

    /**
     * Raises this process's memory limit to the given one, and never lowers it: an unlimited or higher limit stays.
     */
    private static function raiseMemoryLimitTo(string $limit): void
    {
        $current = ini_parse_quantity((string) ini_get('memory_limit'));

        if ($current !== -1 && $current < ini_parse_quantity($limit)) {
            ini_set('memory_limit', $limit);
        }
    }
}
