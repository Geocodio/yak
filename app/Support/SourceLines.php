<?php

namespace App\Support;

use League\CommonMark\Environment\EnvironmentBuilderInterface;
use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Extension\CommonMark\Node\Block\FencedCode;
use League\CommonMark\Extension\CommonMark\Node\Block\Heading;
use League\CommonMark\Extension\CommonMark\Node\Block\IndentedCode;
use League\CommonMark\Extension\CommonMark\Node\Block\ListItem;
use League\CommonMark\Extension\ExtensionInterface;
use League\CommonMark\Extension\Table\Table;
use League\CommonMark\Node\Block\Paragraph;

/**
 * Writes the source line of each block a person can comment on into its HTML, as `data-line`. A paragraph inside a list
 * item is left out: the item stands for it.
 */
final class SourceLines implements ExtensionInterface
{
    public function register(EnvironmentBuilderInterface $environment): void
    {
        $environment->addEventListener(DocumentParsedEvent::class, function (DocumentParsedEvent $event): void {
            foreach ($event->getDocument()->iterator() as $node) {
                $isCommentable = ($node instanceof Paragraph && ! $node->parent() instanceof ListItem)
                    || $node instanceof Heading || $node instanceof ListItem || $node instanceof FencedCode || $node instanceof IndentedCode || $node instanceof Table;

                if ($isCommentable && $node->getStartLine() !== null) {
                    $node->data->set('attributes/data-line', (string) $node->getStartLine());
                }
            }
        });
    }
}
