<?php

namespace App\Support\MarkdownGalleries;

use App\Support\MarkdownUploads\ImageAddress;
use App\Support\MarkdownUploads\StoredImage;
use App\Support\MarkdownUploads\UploadImagesExtension;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;
use League\CommonMark\Util\HtmlElement;

/**
 * `<div class="image-gallery not-prose" data-image-count="6"><a class="image-gallery-item" href="..."><img ...></a>...</div>`
 * (#1207, ADR 0039). The grid is CSS only (styles.css), from the number of images. Each image is a link to its file,
 * so it works without JavaScript; MarkdownContent opens the viewer instead. From the fifth image on, the items are
 * hidden by the CSS, and the fourth one says how many more there are.
 *
 * An image whose address is not http, https or a path is not in the grid: its alternative text follows the grid, in a
 * paragraph (`ImageAddress`, ADR 0013). A gallery of such images only is that paragraph.
 */
final class ImageGalleryRenderer implements NodeRendererInterface
{
    /**
     * The grid shows this many images; the viewer shows them all
     */
    public const int VISIBLE_IMAGES = 4;

    public function render(Node $node, ChildNodeRendererInterface $childRenderer): string
    {
        ImageGalleryBlock::assertInstanceOf($node);

        $images = [];
        $texts = [];
        foreach ($node->iterator() as $descendant) {
            if (! $descendant instanceof Image) {
                continue;
            }
            if (ImageAddress::isShown($descendant->getUrl())) {
                $images[] = $descendant;
            } elseif (trim(ImageAddress::altText($descendant)) !== '') {
                $texts[] = ImageAddress::asText($descendant);
            }
        }

        $text = $texts === [] ? '' : (string) new HtmlElement('p', [], implode(' ', $texts));

        return $images === [] ? $text : self::grid($images).$text;
    }

    /**
     * @param  non-empty-list<Image>  $images
     */
    private static function grid(array $images): HtmlElement
    {
        $count = count($images);
        $more = $count - self::VISIBLE_IMAGES;
        $items = [];
        foreach ($images as $index => $image) {
            $attributes = [
                'src' => $image->getUrl(),
                'alt' => ImageAddress::altText($image),
                'loading' => 'lazy',
                'decoding' => 'async',
            ];
            // An upload of this instance: its size and its smaller versions (#1207, ADR 0040). The link stays the original.
            $stored = UploadImagesExtension::storedImage($image);
            if ($stored !== null) {
                $attributes += $stored->attributes($count > 1 ? StoredImage::SIZES_TILE : StoredImage::SIZES_SINGLE);
            }
            $content = [new HtmlElement('img', $attributes, '', true)];

            if ($more > 0 && $index === self::VISIBLE_IMAGES - 1) {
                $content[] = new HtmlElement('span', ['class' => 'image-gallery-more', 'aria-hidden' => 'true'], '+'.$more);
                $content[] = new HtmlElement('span', ['class' => 'image-gallery-more-label'], $more === 1 ? ', and 1 more image' : ', and '.$more.' more images');
            }

            $items[] = new HtmlElement('a', ['class' => 'image-gallery-item', 'href' => $image->getUrl()], $content);
        }

        return new HtmlElement('div', [
            // not-prose: the typography of the text does not apply to the grid
            'class' => 'image-gallery not-prose',
            'data-image-count' => (string) $count,
        ], $items);
    }
}
