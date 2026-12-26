<?php

namespace App\Support\MarkdownHeadings;

use App\Support\Markdown;
use League\CommonMark\Environment\EnvironmentBuilderInterface;
use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Extension\CommonMark\Node\Block\Heading;
use League\CommonMark\Extension\ExtensionInterface;

/**
 * The page has one main title, its own (#1889). A text with a heading of level 1 gets all its headings one level down, so
 * their order stays: the lowest level is 6. A text that starts at level 2 stays as it is.
 */
final class LowerHeadingsExtension implements ExtensionInterface
{
    private const int LOWEST_LEVEL = 6;

    public function register(EnvironmentBuilderInterface $environment): void
    {
        $environment->addEventListener(DocumentParsedEvent::class, [$this, 'onDocumentParsed']);
    }

    public function onDocumentParsed(DocumentParsedEvent $event): void
    {
        if (! Markdown::lowersHeadings()) {
            return;
        }

        $headings = [];
        $hasMainTitle = false;
        foreach ($event->getDocument()->iterator() as $node) {
            if ($node instanceof Heading) {
                $headings[] = $node;
                $hasMainTitle = $hasMainTitle || $node->getLevel() === 1;
            }
        }

        if (! $hasMainTitle) {
            return;
        }
        foreach ($headings as $heading) {
            $heading->setLevel(min(self::LOWEST_LEVEL, $heading->getLevel() + 1));
        }
    }
}
