<?php

namespace App\Support\MarkdownUploads;

use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\CommonMark\Renderer\Inline\ImageRenderer;
use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;
use League\CommonMark\Util\HtmlElement;
use League\Config\ConfigurationAwareInterface;
use League\Config\ConfigurationInterface;

/**
 * An image inside a sentence (#1207, ADR 0040): the image renderer of CommonMark, and the size and the `srcset` of the
 * upload when the image is one. An image whose address is not http, https or a path is its alternative text
 * (`ImageAddress`, ADR 0013).
 */
final class InlineImageRenderer implements ConfigurationAwareInterface, NodeRendererInterface
{
    private readonly ImageRenderer $core;

    public function __construct()
    {
        $this->core = new ImageRenderer;
    }

    public function setConfiguration(ConfigurationInterface $configuration): void
    {
        $this->core->setConfiguration($configuration);
    }

    public function render(Node $node, ChildNodeRendererInterface $childRenderer): \Stringable|string
    {
        if (! $node instanceof Image) {
            throw new \InvalidArgumentException('Incompatible node type: expected an image');
        }

        if (! ImageAddress::isShown($node->getUrl())) {
            return ImageAddress::asText($node);
        }

        $element = $this->core->render($node, $childRenderer);
        $stored = UploadImagesExtension::storedImage($node);

        if ($stored !== null && $element instanceof HtmlElement) {
            foreach ($stored->attributes(StoredImage::SIZES_SINGLE) as $name => $value) {
                $element->setAttribute($name, $value);
            }
        }

        return $element;
    }
}
