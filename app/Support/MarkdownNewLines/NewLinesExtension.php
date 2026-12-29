<?php

namespace App\Support\MarkdownNewLines;

use App\Support\Markdown;
use League\CommonMark\Environment\EnvironmentBuilderInterface;
use League\CommonMark\Extension\ExtensionInterface;
use League\CommonMark\Node\Inline\Newline;
use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;

/**
 * What the field shows on two lines, people read on two lines: a single Enter in a text is a new line (#1581). Markdown joins
 * such lines, and nobody who writes in a field expects it.
 *
 * Only the output changes: the parser still sees a plain line end, so the images on lines that follow each other are a gallery. A
 * code block, a table and a heading have no such line end.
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

        return Markdown::newLinesStay() ? "<br />\n" : null;
    }
}
