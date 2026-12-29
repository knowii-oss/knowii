<?php

namespace App\Support\MarkdownNewLines;

use App\Support\Markdown;
use League\CommonMark\Environment\EnvironmentBuilderInterface;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Extension\ExtensionInterface;
use League\CommonMark\Node\Inline\Newline;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;

/**
 * What the field shows on two lines, people read on two lines: a single Enter in a text is a new line (#1581). Markdown joins
 * such lines, and nobody who writes in a field expects it.
 *
 * Only the output changes: the parser still sees a plain line end, so the images on lines that follow each other are a gallery. A
 * code block and a table have no such line end, and neither has a block that starts with a tag. An image has its own line for the
 * readers: a new line after it would be an empty one.
 */
final class NewLinesExtension implements ExtensionInterface, NodeRendererInterface
{
    public function register(EnvironmentBuilderInterface $environment): void
    {
        // Before the renderer of the library, which gets the line end when this one gives null
        $environment->addRenderer(Newline::class, $this, 10);
    }

    public function render(Node $node, ChildNodeRendererInterface $childRenderer): ?string
    {
        Newline::assertInstanceOf($node);

        // The parser cuts a space at the end of a line, and leaves an empty text there
        $before = $node->previous();
        if ($before instanceof Text && $before->getLiteral() === '') {
            $before = $before->previous();
        }

        return Markdown::newLinesStay() && ! $this->isImage($before) ? "<br />\n" : null;
    }

    /**
     * An image, also one that is a link
     */
    private function isImage(?Node $node): bool
    {
        return $node instanceof Image || ($node instanceof Link && $node->lastChild() instanceof Image);
    }
}
