<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * A repository that a person names in a message: `in my-cli: ...`, `in acme/geocod.io: ...`, `repo: acme/api` or a link to
 * GitHub after `repo:`.
 */
final readonly class RepositoryMention
{
    /** A name, or `owner/name`. A dot at the end belongs to the sentence. */
    public const string NAME = '[\w\-]+(?:[.\/][\w\-]+)*';

    /** `in name:`, but not `in https://...`. */
    private const string IN = '\bin\s+(' . self::NAME . '):(?!\/\/)';

    /**
     * @param  bool  $isLeading  the text or the line opens with it, so it is no part of a sentence such as "wrong in checkout: it shows 0"
     */
    private function __construct(public string $name, public bool $isLeading) {}

    /** `in name:`, first at the start of the text and then anywhere in it. */
    public static function inText(string $text): ?self
    {
        if (preg_match('/^\s*(?:research:\s*)?' . self::IN . '/i', $text, $matches) === 1) {
            return new self($matches[1], true);
        }

        return preg_match('/' . self::IN . '/i', $text, $matches) === 1 ? new self($matches[1], false) : null;
    }

    /** `repo: name`, where the name can be a link and can have Markdown around it. */
    public static function repoLine(string $text): ?self
    {
        if (preg_match('/(^[ \t>*\-]*)?\brepo:[ \t<\[(*_`]*(https?:\/\/(?:www\.)?github\.com\/)?(?!https?:)(' . self::NAME . ')/im', $text, $matches, PREG_UNMATCHED_AS_NULL) !== 1) {
            return null;
        }

        // A link can go on to a pull request or a file.
        $name = $matches[2] === null ? (string) $matches[3] : implode('/', array_slice(explode('/', (string) $matches[3]), 0, 2));

        return new self(Str::chopEnd($name, '.git'), $matches[1] !== null);
    }

    /** The text without the `in name:` that it opens with. */
    public static function strip(string $text): string
    {
        return (string) preg_replace('/^(\s*(?:research:\s*)?)' . self::IN . '\s*/i', '$1', $text);
    }
}
