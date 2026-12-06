<?php

namespace App\Services\SharedFiles;

use Dom\Element;
use Dom\HTMLDocument;
use SplObjectStorage;

/**
 * A shared HTML file parsed once, with the elements that get ids and the text of every element computed in one pass.
 */
final class ParsedSharedFile
{
    /**
     * @param  list<Element>  $elements  The elements inside `<body>` that may carry an id, in document order.
     * @param  SplObjectStorage<Element, string>  $texts  Each walked element's text, by the rule of `SharedFileIds::textOf`.
     */
    public function __construct(
        public readonly HTMLDocument $document,
        public readonly array $elements,
        private readonly SplObjectStorage $texts,
    ) {}

    /**
     * The element's text as `SharedFileIds::textOf` computes it, read from the pass when the element was walked.
     */
    public function textOf(Element $element): string
    {
        return $this->texts->offsetExists($element) ? $this->texts[$element] : SharedFileIds::textOf($element);
    }
}
